<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts_ai\Plugin\QueueWorker;

use Drupal\captions_transcripts_ai\DraftRunner;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Drafts captions for queued media items.
 *
 * A provider that is rate limiting suspends the queue until the next cron
 * run, keeping the item; any other failure is recorded and the item dropped,
 * since trying the same file again would fail the same way.
 */
#[QueueWorker(
  id: 'captions_transcripts_ai_draft',
  title: new TranslatableMarkup('AI caption drafts'),
  cron: ['time' => 120],
)]
final class DraftCaptionsWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs a DraftCaptionsWorker.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\captions_transcripts_ai\DraftRunner $runner
   *   Runs drafts.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected DraftRunner $runner,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static($configuration, $plugin_id, $plugin_definition, $container->get(DraftRunner::class));
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    if (!is_array($data) || !isset($data['media_id'])) {
      return;
    }
    $result = $this->runner->run($data['media_id'], (string) ($data['langcode'] ?? ''), TRUE);
    if ($result['status'] === DraftRunner::RETRY) {
      throw new SuspendQueueException($result['message']);
    }
  }

}
