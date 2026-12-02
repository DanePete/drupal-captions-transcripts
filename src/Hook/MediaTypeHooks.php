<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Hook;

use Drupal\captions_transcripts\CaptionSetup;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\media\MediaTypeInterface;

/**
 * Offers caption setup from the media type list.
 */
final class MediaTypeHooks {

  use StringTranslationTrait;

  public function __construct(
    protected CaptionSetup $setup,
    protected AccountInterface $currentUser,
  ) {}

  /**
   * Implements hook_entity_operation().
   *
   * @return array<string, array<string, mixed>>
   *   Operations.
   */
  #[Hook('entity_operation')]
  public function entityOperation(EntityInterface $entity, CacheableMetadata $cacheability): array {
    if (!$entity instanceof MediaTypeInterface || !$this->setup->applies($entity)) {
      return [];
    }
    $cacheability->addCacheContexts(['user.permissions']);
    foreach ($this->setup->requiredPermissions() as $permission) {
      if (!$this->currentUser->hasPermission($permission)) {
        return [];
      }
    }
    return [
      'captions_transcripts_setup' => [
        'title' => $this->t('Set up captions'),
        'url' => Url::fromRoute('captions_transcripts.setup', ['media_type' => $entity->id()]),
        'weight' => 40,
      ],
    ];
  }

}
