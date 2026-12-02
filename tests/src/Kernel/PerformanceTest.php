<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Kernel;

use Drupal\captions_transcripts\CaptionCoverage;
use Drupal\captions_transcripts\CaptionFileLoader;
use Drupal\captions_transcripts\WebVtt\Timestamp;
use Drupal\captions_transcripts\WebVtt\WebVttParser;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\Database\Database;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Guards the performance budgets written down in the module's reports.
 *
 * Only what a busy test machine cannot change is asserted: output size,
 * memory, cache writes, and exact query counts, so a change that adds
 * per-item queries fails here. Times are measured by hand and recorded in
 * the reports, never asserted against a clock.
 */
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class PerformanceTest extends CaptionsKernelTestBase {

  /**
   * Builds a long caption file: one cue every 0.7 seconds.
   */
  private static function longVtt(int $cues): string {
    $vtt = "WEBVTT\n\n";
    for ($i = 0; $i < $cues; $i++) {
      $start = $i * 700;
      $vtt .= sprintf(
        "%s --> %s\n<v Speaker %d>Caption number %d, with <i>some</i> markup &amp; an entity.\n\n",
        Timestamp::format($start),
        Timestamp::format($start + 600),
        intdiv($i, 7) % 3,
        $i,
      );
    }
    return $vtt;
  }

  /**
   * A transcript of 5,000 cues renders every cue, and is cached after.
   */
  public function testTranscriptRender(): void {
    $this->setCurrentUser($this->createUser(['access content', 'view media']));
    $file = $this->createVttFile(static::longVtt(5000), 'long.vtt');
    $media = $this->createCaptionedMedia($this->videoType, [static::track($file)]);
    $renderer = \Drupal::service('renderer');

    $build = $media->get('field_captions')->view(['type' => 'captions_transcripts_transcript']);
    $html = (string) $renderer->renderInIsolation($build);
    $this->assertSame(5000, substr_count($html, 'data-captions-transcripts-start='));
    // Measured at 1.2 MB, about 240 bytes of markup for each cue.
    $this->assertLessThan(2 * 1024 * 1024, strlen($html), sprintf('The transcript is %d bytes of HTML.', strlen($html)));

    // The parsed cues are cached, so a second build neither reads nor
    // parses the file: it renders in full with the file gone from disk.
    // Comparing warm and cold timings instead would fail on a busy machine.
    \Drupal::service('file_system')->unlink((string) $file->getFileUri());
    $build = $media->get('field_captions')->view(['type' => 'captions_transcripts_transcript']);
    $html = (string) $renderer->renderInIsolation($build);
    $this->assertSame(5000, substr_count($html, 'data-captions-transcripts-start='));
  }

  /**
   * The largest file the parser takes renders in a normal memory limit.
   *
   * 127,000 one-letter cues: rendered cue by cue this was 17 MB of HTML and
   * over 300 MB of memory. Joined into paragraphs it measured 302 KB and
   * 78 MB; the budget is half the 256 MB many hosts allow.
   */
  public function testLargestFileRender(): void {
    $this->setCurrentUser($this->createUser(['access content', 'view media']));
    $file = $this->createVttFile(static::tinyCues(), 'tiny-cues.vtt');
    $media = $this->createCaptionedMedia($this->videoType, [static::track($file)]);
    $before = memory_get_usage();
    memory_reset_peak_usage();
    $build = $media->get('field_captions')->view(['type' => 'captions_transcripts_transcript']);
    $html = (string) \Drupal::service('renderer')->renderInIsolation($build);
    $used = memory_get_peak_usage() - $before;
    $this->assertStringContainsString('a a a a', $html);
    $this->assertLessThan(1024 * 1024, strlen($html));
    $this->assertLessThan(128 * 1024 * 1024, $used, sprintf('Rendering used %.0f MB.', $used / 1048576));
  }

  /**
   * Builds the parser's largest input out of the smallest cues.
   */
  private static function tinyCues(): string {
    $vtt = "WEBVTT\n\n";
    for ($ms = 0; strlen($vtt) < WebVttParser::DEFAULT_MAX_BYTES - 64; $ms++) {
      $vtt .= Timestamp::format($ms) . ' --> ' . Timestamp::format($ms + 1) . "\na\n\n";
    }
    return $vtt;
  }

  /**
   * Parse cache entries are compressed and never too large to store.
   *
   * The database cache backend throws on an entry over max_allowed_packet
   * (16 MB by default on MariaDB), which would break every page showing
   * the media, so the loader keeps its entries under one megabyte.
   */
  public function testParseCacheBounds(): void {
    $cache = new class(\Drupal::service('datetime.time')) extends MemoryBackend {

      /**
       * Bytes written, keyed by cache ID.
       *
       * @var array<string, int>
       */
      public array $writes = [];

      /**
       * Records each write's size.
       *
       * @param string $cid
       *   The cache ID.
       * @param mixed $data
       *   The data.
       * @param int $expire
       *   The expiry.
       * @param string[] $tags
       *   The cache tags.
       */
      public function set($cid, $data, $expire = Cache::PERMANENT, array $tags = []): void {
        $this->writes[$cid] = is_string($data) ? strlen($data) : -1;
        parent::set($cid, $data, $expire, $tags);
      }

    };
    $loader = new CaptionFileLoader($cache);

    $file = $this->createVttFile(static::longVtt(5000), 'long.vtt');
    $this->assertCount(5000, $loader->parse($file)->cues);
    $this->assertCount(1, $cache->writes);
    $this->assertLessThan(100 * 1024, reset($cache->writes));
    // Read back from the cache, not the file.
    \Drupal::service('file_system')->unlink((string) $file->getFileUri());
    $this->assertCount(5000, $loader->parse($file)->cues);

    // The parser's largest input, as small cues as possible: over 20 MB
    // serialized, and still over the limit compressed, so it is not stored.
    $cache->writes = [];
    $result = $loader->parse($this->createVttFile(static::tinyCues(), 'tiny-cues.vtt'));
    $this->assertSame(0, $result->errorCount);
    $this->assertGreaterThan(100000, count($result->cues));
    $this->assertSame([], $cache->writes);
  }

  /**
   * Coverage counts take three queries however many media there are.
   *
   * Each status is one COUNT query with an EXISTS test per caption field
   * table; nothing is loaded per media item.
   */
  public function testCoverageQueries(): void {
    $this->setCurrentUser($this->createUser(['view media', 'access content']));
    $reviewed = $this->createVttFile(static::captionsVtt(), 'reviewed.vtt');
    $counts_for = function (int $total) use ($reviewed): array {
      for ($i = 0; $i < $total; $i++) {
        $this->createCaptionedMedia($this->videoType, $i % 2 ? [static::track($reviewed)] : []);
      }
      // Warm the field map and table mapping caches first.
      \Drupal::service(CaptionCoverage::class)->counts();
      Database::startLog('coverage');
      $counts = \Drupal::service(CaptionCoverage::class)->counts();
      // Reading the log also stops it.
      $queries = count(Database::getLog('coverage'));
      return [$counts, $queries];
    };

    [$counts, $queries_small] = $counts_for(10);
    $this->assertSame([CaptionCoverage::COMPLETE => 5, CaptionCoverage::DRAFT => 0, CaptionCoverage::MISSING => 5], $counts);
    [$counts, $queries_large] = $counts_for(190);
    $this->assertSame([CaptionCoverage::COMPLETE => 100, CaptionCoverage::DRAFT => 0, CaptionCoverage::MISSING => 100], $counts);
    // One count query per status.
    $this->assertSame(3, $queries_small);
    $this->assertSame(3, $queries_large);
  }

}
