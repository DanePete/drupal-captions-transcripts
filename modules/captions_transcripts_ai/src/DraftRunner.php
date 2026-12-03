<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts_ai;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\media\MediaInterface;

/**
 * Requests caption drafts and runs them, keeping their state.
 *
 * The queue worker, the "Draft now" batch and the Drush command all go
 * through run(), so a failure reads the same wherever it happened.
 */
class DraftRunner {

  use StringTranslationTrait;

  /**
   * The queue drafts wait in until cron.
   */
  public const QUEUE = 'captions_transcripts_ai_draft';

  /**
   * The result of run() when the draft should be tried again later.
   */
  public const RETRY = 'retry';

  /**
   * Seconds after which a queued request is assumed lost.
   */
  public const WAIT_LIMIT = 86400;

  public function __construct(
    protected CaptionDrafter $drafter,
    protected DraftJobStore $jobs,
    protected QueueFactory $queueFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TimeInterface $time,
  ) {}

  /**
   * Queues a draft for the next cron run.
   *
   * A media item already waiting in the queue is not queued again: each draft
   * is a paid provider call, and the permission is not rate limited.
   *
   * @return bool
   *   Whether a draft was queued.
   */
  public function request(MediaInterface $media, string $langcode = ''): bool {
    $id = $media->id();
    if ($id === NULL) {
      // Only saved media can be queued.
      return FALSE;
    }
    if ($this->isWaiting($id)) {
      return FALSE;
    }
    $this->queueFactory->get(self::QUEUE)->createItem([
      'media_id' => $id,
      'langcode' => $langcode,
    ]);
    $this->jobs->set($id, DraftJobStore::QUEUED, (string) $this->t('Waiting for the next cron run.'), $langcode);
    return TRUE;
  }

  /**
   * Whether a draft for the media item is already waiting for cron.
   *
   * A request older than a day is treated as lost (the queue was emptied or
   * cron stopped), so it cannot block new requests for ever.
   */
  public function isWaiting(int|string $media_id): bool {
    $job = $this->jobs->get($media_id);
    return $job !== NULL
      && $job['status'] === DraftJobStore::QUEUED
      && $this->time->getRequestTime() - $job['updated'] < self::WAIT_LIMIT;
  }

  /**
   * Makes a draft now and records the outcome.
   *
   * When the provider is busy the editor is told the draft will be tried
   * again later, so a draft made outside the queue ("Draft now", Drush) is
   * queued for cron then, unless one is already waiting. The queue worker
   * passes $from_queue, as cron puts its own item back.
   *
   * @param int|string $media_id
   *   The media ID.
   * @param string $langcode
   *   The spoken language, or empty for the media item's.
   * @param bool $from_queue
   *   Whether the queue worker is running the draft.
   *
   * @return array{status: string, message: string}
   *   The status (a DraftJobStore constant or RETRY) and a message.
   */
  public function run(int|string $media_id, string $langcode = '', bool $from_queue = FALSE): array {
    $media = $this->entityTypeManager->getStorage('media')->load($media_id);
    if (!$media instanceof MediaInterface) {
      $this->jobs->delete($media_id);
      return ['status' => DraftJobStore::FAILED, 'message' => (string) $this->t('The media item no longer exists.')];
    }
    try {
      $file = $this->drafter->draft($media, $langcode === '' ? NULL : $langcode);
      $message = (string) $this->t('Draft captions were added as @file. They stay hidden from visitors until someone reviews them.', ['@file' => (string) $file->getFilename()]);
      $this->jobs->set($media_id, DraftJobStore::DONE, $message, $langcode);
      return ['status' => DraftJobStore::DONE, 'message' => $message];
    }
    catch (DraftException $e) {
      $message = (string) $e->userMessage;
      if ($e->isRetryable()) {
        if (!$from_queue && !$this->isWaiting($media_id)) {
          $this->queueFactory->get(self::QUEUE)->createItem([
            'media_id' => $media_id,
            'langcode' => $langcode,
          ]);
        }
        $this->jobs->set($media_id, DraftJobStore::QUEUED, $message, $langcode);
        return ['status' => self::RETRY, 'message' => $message];
      }
      $this->jobs->set($media_id, DraftJobStore::FAILED, $message, $langcode);
      return ['status' => DraftJobStore::FAILED, 'message' => $message];
    }
  }

}
