<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts_test\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;

/**
 * Lets tests deny view access to a field or to media items.
 */
final class TestHooks {

  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * Implements hook_entity_field_access().
   *
   * @param string $operation
   *   The operation.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field_definition
   *   The field definition.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface>|null $items
   *   The field items.
   */
  #[Hook('entity_field_access')]
  public function entityFieldAccess(string $operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    $denied = $this->state->get('captions_transcripts_test.deny_field');
    return AccessResult::forbiddenIf($operation === 'view' && $field_definition->getName() === $denied)->setCacheMaxAge(0);
  }

  /**
   * Implements hook_media_access().
   *
   * Stands in for access modules that restrict media without query access.
   */
  #[Hook('media_access')]
  public function mediaAccess(EntityInterface $media, string $operation, AccountInterface $account): AccessResultInterface {
    $denied = (array) $this->state->get('captions_transcripts_test.deny_media', []);
    return AccessResult::forbiddenIf($operation === 'view' && in_array($media->id(), $denied, FALSE))->setCacheMaxAge(0);
  }

}
