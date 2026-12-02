<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts_ai;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Batch callbacks for "Draft now".
 *
 * Batch operations are stored between requests, so they are static and
 * fetch their services when they run.
 */
final class DraftBatch {

  /**
   * Batch operation: drafts captions for one media item.
   *
   * @param int|string $media_id
   *   The media ID.
   * @param string $langcode
   *   The spoken language, or empty for the media item's.
   * @param array<string, mixed>|\ArrayAccess<string, mixed> $context
   *   The batch context.
   */
  public static function process(int|string $media_id, string $langcode, array|\ArrayAccess &$context): void {
    $result = \Drupal::service(DraftRunner::class)->run($media_id, $langcode);
    $context['results'][] = $result;
    $context['message'] = $result['message'];
  }

  /**
   * Batch finished callback: reports the outcome.
   *
   * @param bool $success
   *   Whether the batch completed.
   * @param array<int, array{status: string, message: string}> $results
   *   The operation results.
   */
  public static function finished(bool $success, array $results): void {
    $messenger = \Drupal::messenger();
    if (!$success || $results === []) {
      $messenger->addError(new TranslatableMarkup('Drafting stopped unexpectedly. The site log has the details.'));
      return;
    }
    foreach ($results as $result) {
      if ($result['status'] === DraftJobStore::DONE) {
        $messenger->addStatus($result['message']);
      }
      else {
        $messenger->addError($result['message']);
      }
    }
  }

}
