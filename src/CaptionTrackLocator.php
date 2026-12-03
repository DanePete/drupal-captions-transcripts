<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts;

use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItem;
use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItemList;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Entity\TranslatableInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\file\FileInterface;
use Drupal\file\FileUsage\FileUsageInterface;

/**
 * Finds the caption tracks that hold a file, and decides who may read them.
 *
 * One place answers "is this file a reviewed track?" for the track route,
 * for direct private-file downloads and for file entity access, so a draft
 * cannot leak through a path that forgot to check.
 */
class CaptionTrackLocator {

  /**
   * The permission that allows reviewing, and so reading, draft tracks.
   */
  public const REVIEW_PERMISSION = 'review caption tracks';

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FileUsageInterface $fileUsage,
  ) {}

  /**
   * Whether a field on an entity is a caption track field.
   */
  public function isCaptionField(FieldableEntityInterface $entity, string $field_name): bool {
    return $field_name !== ''
      && $entity->hasField($field_name)
      && $entity->getFieldDefinition($field_name)?->getType() === 'caption_track';
  }

  /**
   * Gets the names of the caption track fields on an entity.
   *
   * @return list<string>
   *   Field names.
   */
  public function captionFields(FieldableEntityInterface $entity): array {
    $names = [];
    foreach ($entity->getFieldDefinitions() as $name => $definition) {
      if ($definition->getType() === 'caption_track') {
        $names[] = (string) $name;
      }
    }
    return $names;
  }

  /**
   * Finds the track holding a file, in any translation of an entity.
   *
   * The translation being viewed is checked first.
   */
  public function findItem(FieldableEntityInterface $entity, string $field_name, FileInterface $file): ?CaptionTrackItem {
    if (!$this->isCaptionField($entity, $field_name)) {
      return NULL;
    }
    $candidates = [$entity];
    if ($entity instanceof TranslatableInterface) {
      foreach (array_keys($entity->getTranslationLanguages()) as $langcode) {
        $candidates[] = $entity->getTranslation($langcode);
      }
    }
    foreach ($candidates as $candidate) {
      $items = $candidate->get($field_name);
      if ($items instanceof CaptionTrackItemList && ($item = $items->findByFileId((int) $file->id()))) {
        return $item;
      }
    }
    return NULL;
  }

  /**
   * Gets the latest revision of an entity, when it is not the one loaded.
   */
  public function latestRevision(FieldableEntityInterface $entity): ?FieldableEntityInterface {
    if (!$entity instanceof RevisionableInterface || $entity->id() === NULL) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage($entity->getEntityTypeId());
    if (!$storage instanceof RevisionableStorageInterface) {
      return NULL;
    }
    $latest_id = $storage->getLatestRevisionId($entity->id());
    if ($latest_id === NULL || (string) $latest_id === (string) $entity->getRevisionId()) {
      return NULL;
    }
    $latest = $storage->loadRevision($latest_id);
    return $latest instanceof FieldableEntityInterface ? $latest : NULL;
  }

  /**
   * Decides access to a track served by the track route.
   */
  public function trackAccess(FieldableEntityInterface $entity, string $field_name, FileInterface $file, AccountInterface $account): AccessResultInterface {
    if (!$this->isCaptionField($entity, $field_name)) {
      return AccessResult::forbidden('Not a caption track field.')->addCacheableDependency($entity);
    }

    // Carries the entity and file as dependencies through andIf().
    $dependencies = AccessResult::allowed()
      ->addCacheableDependency($entity)
      ->addCacheableDependency($file);

    // Drafts, and tracks only in a newer revision, are for reviewers.
    $review = AccessResult::allowedIfHasPermission($account, self::REVIEW_PERMISSION)
      ->andIf($entity->access('update', $account, TRUE))
      ->andIf($dependencies);

    $item = $this->findItem($entity, $field_name, $file);
    if ($item !== NULL && $item->isReviewed()) {
      // The translation holding the track decides: each translation has its
      // own published state, so a track of an unpublished translation must
      // not be served to visitors of a published one. Reviewers still get
      // it, as they get drafts.
      $holder = $item->getEntity();
      return $holder->access('view', $account, TRUE)
        ->andIf($holder->get($field_name)->access('view', $account, TRUE))
        ->andIf($dependencies)
        ->orIf($review);
    }

    if ($item === NULL && $review->isAllowed()) {
      $latest = $this->latestRevision($entity);
      $item = $latest !== NULL ? $this->findItem($latest, $field_name, $file) : NULL;
    }
    if ($item === NULL) {
      return AccessResult::forbidden('The file is not a track of this field.')
        ->addCacheableDependency($entity)
        ->addCacheableDependency($file)
        ->cachePerPermissions();
    }
    return $review;
  }

  /**
   * Decides file entity access for files held by caption tracks.
   *
   * Only an opinion when no track holding the file is public, that is
   * reviewed and in a translation the account may view: then only reviewers
   * who may edit one of the host entities get through. Other files, and
   * public tracks, are left to the file module.
   */
  public function fileAccess(FileInterface $file, string $operation, AccountInterface $account): AccessResultInterface {
    // Caption files are always text/vtt, so everything else costs nothing.
    if (!in_array($operation, ['view', 'download'], TRUE) || $file->getMimeType() !== 'text/vtt') {
      return AccessResult::neutral();
    }
    $references = $this->references($file);
    if ($references === []) {
      return AccessResult::neutral()->addCacheableDependency($file);
    }

    $result = AccessResult::neutral()->addCacheableDependency($file);
    foreach ($references as [$entity, $item]) {
      $result->addCacheableDependency($entity);
      if (!$item->isReviewed()) {
        continue;
      }
      // Core checks the default translation only. A track held by another
      // translation is public only while that translation may be viewed.
      $holder = $item->getEntity();
      if (!$holder instanceof TranslatableInterface || $holder->isDefaultTranslation()) {
        return $result;
      }
      $view = $holder->access('view', $account, TRUE);
      $result = $result->inheritCacheability($view);
      if ($view->isAllowed()) {
        return $result;
      }
    }
    foreach ($references as [$entity]) {
      $review = AccessResult::allowedIfHasPermission($account, self::REVIEW_PERMISSION)
        ->andIf($entity->access('update', $account, TRUE));
      if ($review->isAllowed()) {
        return $result->inheritCacheability($review);
      }
      $result = $result->inheritCacheability($review);
    }
    return AccessResult::forbidden('The caption track has not been reviewed.')->inheritCacheability($result);
  }

  /**
   * Finds the caption tracks holding a file, through its usage records.
   *
   * The default revision decides. When it does not hold the file, the most
   * recent revision that does is used, as core's file access does since
   * Drupal 11.4: a forward revision, or an earlier one that kept a draft
   * after it was removed or its cues were edited.
   *
   * @return list<array{0: \Drupal\Core\Entity\FieldableEntityInterface, 1: \Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItem}>
   *   Host entities, or revisions of them, paired with the track that holds
   *   the file.
   */
  public function references(FileInterface $file): array {
    $references = [];
    $usage = $this->fileUsage->listUsage($file);
    foreach ($usage['file'] ?? [] as $entity_type_id => $ids) {
      if (!$this->entityTypeManager->hasDefinition($entity_type_id)) {
        continue;
      }
      $entities = $this->entityTypeManager->getStorage($entity_type_id)->loadMultiple(array_keys($ids));
      foreach ($entities as $entity) {
        if (!$entity instanceof FieldableEntityInterface) {
          continue;
        }
        $found = $this->itemsHolding($entity, $file);
        if ($found === [] && ($revision = $this->revisionHolding($entity, $file))) {
          $found = $this->itemsHolding($revision, $file);
        }
        array_push($references, ...$found);
      }
    }
    return $references;
  }

  /**
   * Finds the caption tracks of one entity, or revision, that hold a file.
   *
   * @return list<array{0: \Drupal\Core\Entity\FieldableEntityInterface, 1: \Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItem}>
   *   The entity paired with each track holding the file.
   */
  protected function itemsHolding(FieldableEntityInterface $entity, FileInterface $file): array {
    $found = [];
    foreach ($this->captionFields($entity) as $field_name) {
      if ($item = $this->findItem($entity, $field_name, $file)) {
        $found[] = [$entity, $item];
      }
    }
    return $found;
  }

  /**
   * Gets the most recent revision whose caption tracks hold a file.
   */
  protected function revisionHolding(FieldableEntityInterface $entity, FileInterface $file): ?FieldableEntityInterface {
    $fields = $this->captionFields($entity);
    if ($fields === [] || !$entity instanceof RevisionableInterface || $entity->id() === NULL) {
      return NULL;
    }
    $entity_type = $entity->getEntityType();
    $storage = $this->entityTypeManager->getStorage($entity->getEntityTypeId());
    $revision_key = $entity_type->getKey('revision');
    if (!$storage instanceof RevisionableStorageInterface || !$revision_key) {
      return NULL;
    }
    $query = $storage->getQuery()
      ->allRevisions()
      ->accessCheck(FALSE)
      ->condition((string) $entity_type->getKey('id'), $entity->id())
      ->sort($revision_key, 'DESC')
      ->range(0, 1);
    $holds = $query->orConditionGroup();
    foreach ($fields as $field_name) {
      $holds->condition($field_name . '.target_id', $file->id());
    }
    $revision_ids = array_keys($query->condition($holds)->execute());
    if ($revision_ids === []) {
      return NULL;
    }
    $revision = $storage->loadRevision($revision_ids[0]);
    return $revision instanceof FieldableEntityInterface ? $revision : NULL;
  }

}
