<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts_ai\Drush\Commands;

use Drupal\captions_transcripts_ai\DraftJobStore;
use Drupal\captions_transcripts_ai\DraftRunner;
use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\media\MediaInterface;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for drafting captions with speech recognition.
 */
final class CaptionsTranscriptsAiCommands extends DrushCommands {

  use AutowireTrait;

  public function __construct(
    protected DraftRunner $runner,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct();
  }

  /**
   * Drafts captions for media items, now or at the next cron run.
   *
   * @param string $ids
   *   Comma-separated media IDs.
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'captions-transcripts:ai-draft', aliases: ['ct-ai-draft'])]
  #[CLI\Argument(name: 'ids', description: 'Comma-separated media IDs.')]
  #[CLI\Option(name: 'langcode', description: 'The spoken language; defaults to each media item’s language.')]
  #[CLI\Option(name: 'queue', description: 'Queue the drafts for cron instead of making them now.')]
  #[CLI\Usage(name: 'drush captions-transcripts:ai-draft 12,14', description: 'Draft captions for media 12 and 14 now.')]
  public function draft(string $ids, array $options = ['langcode' => '', 'queue' => FALSE]): int {
    $failed = 0;
    foreach (array_filter(array_map('trim', explode(',', $ids))) as $id) {
      $media = $this->entityTypeManager->getStorage('media')->load($id);
      if (!$media instanceof MediaInterface) {
        $this->logger()?->error(dt('No media item @id.', ['@id' => $id]));
        $failed++;
        continue;
      }
      if (!empty($options['queue'])) {
        $queued = $this->runner->request($media, (string) $options['langcode']);
        $this->logger()?->notice($queued
          ? dt('Queued a draft for media @id.', ['@id' => $id])
          : dt('A draft for media @id is already queued.', ['@id' => $id]));
        continue;
      }
      $result = $this->runner->run($id, (string) $options['langcode']);
      // The message is written for the review screen; a terminal wants it
      // without entities or tags.
      $message = dt('Media @id: @message', [
        '@id' => $id,
        '@message' => PlainTextOutput::renderFromHtml($result['message']),
      ]);
      if ($result['status'] === DraftJobStore::DONE) {
        $this->logger()?->notice($message);
      }
      else {
        $this->logger()?->error($message);
        $failed++;
      }
    }
    return $failed === 0 ? self::EXIT_SUCCESS : self::EXIT_FAILURE;
  }

}
