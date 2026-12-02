<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts_ai;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;

/**
 * Remembers the last draft request of each media item.
 *
 * Lets the review screen say "queued", "failed because…" or "done" without
 * a table of its own. Entries hold no personal data and are removed with
 * the media item and on uninstall.
 */
class DraftJobStore {

  /**
   * The request is waiting in the queue.
   */
  public const QUEUED = 'queued';

  /**
   * The last attempt failed.
   */
  public const FAILED = 'failed';

  /**
   * A draft was made.
   */
  public const DONE = 'done';

  public function __construct(
    protected KeyValueFactoryInterface $keyValueFactory,
    protected TimeInterface $time,
  ) {}

  /**
   * Records the state of a media item's draft.
   *
   * @param int|string $media_id
   *   The media ID.
   * @param string $status
   *   One of the status constants.
   * @param string $message
   *   A message for editors, already translated.
   * @param string $langcode
   *   The language asked for.
   */
  public function set(int|string $media_id, string $status, string $message = '', string $langcode = ''): void {
    $this->store()->set((string) $media_id, [
      'status' => $status,
      'message' => $message,
      'langcode' => $langcode,
      'updated' => $this->time->getRequestTime(),
    ]);
  }

  /**
   * Gets the state of a media item's draft.
   *
   * @return array{status: string, message: string, langcode: string, updated: int}|null
   *   The state, or NULL when nothing was requested.
   */
  public function get(int|string $media_id): ?array {
    $value = $this->store()->get((string) $media_id);
    if (!is_array($value)) {
      return NULL;
    }
    return [
      'status' => (string) ($value['status'] ?? ''),
      'message' => (string) ($value['message'] ?? ''),
      'langcode' => (string) ($value['langcode'] ?? ''),
      'updated' => (int) ($value['updated'] ?? 0),
    ];
  }

  /**
   * Forgets a media item's draft state.
   */
  public function delete(int|string $media_id): void {
    $this->store()->delete((string) $media_id);
  }

  /**
   * Gets the key-value collection.
   */
  protected function store(): KeyValueStoreInterface {
    return $this->keyValueFactory->get('captions_transcripts_ai.jobs');
  }

}
