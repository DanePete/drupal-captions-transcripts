<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts;

use Drupal\captions_transcripts\WebVtt\Cue;
use Drupal\captions_transcripts\WebVtt\ParseResult;
use Drupal\captions_transcripts\WebVtt\Problem;
use Drupal\captions_transcripts\WebVtt\ProblemCode;
use Drupal\captions_transcripts\WebVtt\WebVttParser;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\file\FileInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Reads caption files and parses them, caching the result per file.
 *
 * Parsing is cheap but transcripts render on public pages, so the parsed cues
 * are cached against the file's size and change time and tagged with the
 * file, which drops the entry whenever the file entity changes.
 *
 * Entries are compressed and bounded. A parsed file is held as objects,
 * about five times the size of the file once serialized: a 4 MB file of
 * one-letter cues serializes to over 20 MB, more than MariaDB's default
 * max_allowed_packet, and the database cache backend throws on a write it
 * cannot make. Compressed, a 5,000-cue file's entry is under 100 KB.
 */
class CaptionFileLoader {

  /**
   * The largest entry written, in bytes after compression.
   *
   * One megabyte is the smallest max_allowed_packet MySQL accepts and
   * memcached's default item size, so an entry fits every common backend.
   * Only files of more than about 50,000 cues exceed it; those are parsed
   * again on each render cache miss.
   */
  public const MAX_CACHE_BYTES = 1048576;

  /**
   * Bumped whenever the parser's output or the entry format changes.
   */
  private const VERSION = 3;

  public function __construct(
    #[Autowire(service: 'cache.default')]
    protected CacheBackendInterface $cache,
  ) {}

  /**
   * Parses a caption file.
   */
  public function parse(FileInterface $file): ParseResult {
    $cid = NULL;
    if (!$file->isNew()) {
      $cid = implode(':', [
        'captions_transcripts',
        'parsed',
        $file->id(),
        $file->getSize(),
        $file->getChangedTime(),
        self::VERSION,
      ]);
      $cached = $this->cache->get($cid);
      $result = $cached && is_string($cached->data) ? $this->unpack($cached->data) : NULL;
      if ($result !== NULL) {
        return $result;
      }
    }

    $data = $this->read($file);
    if ($data === NULL) {
      // Not cached: a missing file may be restored, and should then parse.
      return new ParseResult([], [new Problem(ProblemCode::FileUnreadable, 0)], 1, 0);
    }
    $result = (new WebVttParser())->parse($data);
    if ($cid !== NULL) {
      // Level 1: a twelfth of the size at a quarter of level 6's time.
      $packed = gzcompress(serialize($result), 1);
      if ($packed !== FALSE && strlen($packed) <= self::MAX_CACHE_BYTES) {
        $this->cache->set($cid, $packed, CacheBackendInterface::CACHE_PERMANENT, $file->getCacheTags());
      }
    }
    return $result;
  }

  /**
   * Restores a cache entry, or NULL when it cannot be read.
   */
  protected function unpack(string $packed): ?ParseResult {
    $serialized = gzuncompress($packed);
    if ($serialized === FALSE) {
      return NULL;
    }
    $result = unserialize($serialized, ['allowed_classes' => [ParseResult::class, Cue::class, Problem::class]]);
    return $result instanceof ParseResult ? $result : NULL;
  }

  /**
   * Reads a caption file's bytes, never more than the parser accepts.
   *
   * @return string|null
   *   The contents, cut one byte past the limit so the parser can report the
   *   size, or NULL when the file cannot be read.
   */
  public function read(FileInterface $file): ?string {
    $uri = $file->getFileUri();
    if ($uri === NULL || $uri === '' || !is_file($uri) || !is_readable($uri)) {
      return NULL;
    }
    $data = file_get_contents($uri, FALSE, NULL, 0, WebVttParser::DEFAULT_MAX_BYTES + 1);
    return $data === FALSE ? NULL : $data;
  }

}
