<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Controller;

use Drupal\captions_transcripts\CaptionFileLoader;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheableResponse;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\file\FileInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Serves caption track files to media players.
 *
 * Tracks go through this route rather than the file URL so that every track
 * is sent as text/vtt whatever the web server's MIME map says, is same-origin
 * even when files live on another host (track elements fetch without CORS),
 * and passes the review gate. Access is checked by TrackAccessCheck.
 */
final class TrackController implements ContainerInjectionInterface {

  use AutowireTrait;

  public function __construct(
    protected CaptionFileLoader $loader,
    #[Autowire(service: 'logger.channel.captions_transcripts')]
    protected LoggerChannelInterface $logger,
  ) {}

  /**
   * Sends a track file.
   */
  public function serve(Request $request, EntityInterface $entity, FileInterface $file): CacheableResponse {
    $metadata = (new CacheableMetadata())
      ->addCacheableDependency($entity)
      ->addCacheableDependency($file)
      ->addCacheContexts(['url.query_args:download']);

    $data = $this->loader->read($file);
    // Only ever send WebVTT: a file swapped behind the field's back, or one
    // attached without validation, is refused rather than served.
    if ($data === NULL || $file->getMimeType() !== 'text/vtt' || !preg_match('/^(?:\xEF\xBB\xBF)?WEBVTT(?:[ \t\r\n]|$)/', $data)) {
      $this->logger->warning('Refused to serve caption file @fid: it is missing or not a WebVTT file.', ['@fid' => $file->id()]);
      throw new NotFoundHttpException();
    }

    $disposition = $request->query->has('download') ? HeaderUtils::DISPOSITION_ATTACHMENT : HeaderUtils::DISPOSITION_INLINE;
    $filename = $this->downloadName($file);
    $response = new CacheableResponse($data, 200, [
      'Content-Type' => 'text/vtt; charset=utf-8',
      'Content-Disposition' => HeaderUtils::makeDisposition($disposition, $filename, $this->asciiFallback($filename)),
      'X-Content-Type-Options' => 'nosniff',
      'Content-Security-Policy' => "default-src 'none'; sandbox",
    ]);
    $response->addCacheableDependency($metadata);
    return $response;
  }

  /**
   * Gets the name a downloaded track is saved under.
   */
  protected function downloadName(FileInterface $file): string {
    $name = (string) $file->getFilename();
    $name = preg_replace('/[\x00-\x1F\x7F\/\\\\]+/', '', $name) ?? '';
    if ($name === '') {
      $name = 'captions';
    }
    return str_ends_with(strtolower($name), '.vtt') ? $name : $name . '.vtt';
  }

  /**
   * Gets an ASCII version of a file name for the plain filename parameter.
   */
  protected function asciiFallback(string $name): string {
    $ascii = preg_replace('/[^\x20-\x7E]/', '_', $name) ?? '';
    return str_replace(['"', '%'], '_', $ascii);
  }

}
