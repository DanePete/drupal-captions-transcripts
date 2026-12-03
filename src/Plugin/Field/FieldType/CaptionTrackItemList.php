<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Plugin\Field\FieldType;

use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Entity\TranslatableInterface;
use Drupal\file\Plugin\Field\FieldType\FileFieldItemList;

/**
 * The list of caption tracks on an entity.
 */
class CaptionTrackItemList extends FileFieldItemList {

  /**
   * {@inheritdoc}
   *
   * @return array<\Symfony\Component\Validator\Constraint>
   *   The constraints.
   */
  public function getConstraints() {
    $constraints = parent::getConstraints();
    // Defaults, duplicates and the review permission span all the items.
    $constraints[] = $this->getTypedDataManager()
      ->getValidationConstraintManager()
      ->create('CaptionsTranscriptsTrackList', []);
    return $constraints;
  }

  /**
   * Gets the tracks, in delta order.
   *
   * @param bool $include_unreviewed
   *   Whether to include tracks nobody has reviewed. Only review screens,
   *   behind the review permission, may pass TRUE.
   *
   * @return list<\Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItem>
   *   The tracks with a file.
   */
  public function getTracks(bool $include_unreviewed = FALSE): array {
    $tracks = [];
    foreach ($this->list as $item) {
      if (!$item instanceof CaptionTrackItem || $item->isEmpty()) {
        continue;
      }
      if (!$include_unreviewed && !$item->isReviewed()) {
        continue;
      }
      $tracks[] = $item;
    }
    return $tracks;
  }

  /**
   * Gets what a reviewer approved about a track: its file, kind and language.
   *
   * The label and the default flag are presentation, which anyone who may
   * edit the entity may change; a track in another kind or language reaches
   * other visitors and other transcripts, so it needs a new review.
   */
  public static function reviewKey(CaptionTrackItem $item): string {
    $kind = trim((string) $item->get('kind')->getValue());
    if ($kind === '') {
      // As preSave() fills it in.
      $kind = (string) ($item->getFieldDefinition()->getSetting('default_kind') ?: 'captions');
    }
    return implode("\0", [
      (string) $item->target_id,
      $kind,
      strtolower(trim((string) $item->get('srclang')->getValue())),
    ]);
  }

  /**
   * Gets the review keys of the reviewed tracks in the saved copy.
   *
   * The saved copy is the revision this one was loaded from, so editing a
   * pending draft compares with that draft, not with the published revision.
   *
   * @return list<string>
   *   Review keys, see reviewKey().
   */
  public function savedReviewKeys(): array {
    $entity = $this->getEntity();
    if ($entity->isNew()) {
      return [];
    }
    $storage = \Drupal::entityTypeManager()->getStorage($entity->getEntityTypeId());
    $revision_id = NULL;
    if ($entity instanceof RevisionableInterface && !$entity->wasDefaultRevision()) {
      $revision_id = $entity->getLoadedRevisionId();
    }
    if ($revision_id !== NULL && $storage instanceof RevisionableStorageInterface) {
      // The static cache may hold the very object being changed.
      $storage->resetCache([$entity->id()]);
      $original = $storage->loadRevision($revision_id);
    }
    else {
      $original = $storage->loadUnchanged($entity->id());
    }
    if (!$original instanceof FieldableEntityInterface) {
      return [];
    }
    $langcode = $this->getLangcode();
    if ($original instanceof TranslatableInterface && $original->hasTranslation($langcode)) {
      $original = $original->getTranslation($langcode);
    }
    $field_name = $this->getFieldDefinition()->getName();
    if (!$original->hasField($field_name)) {
      return [];
    }
    $keys = [];
    $original_items = $original->get($field_name);
    if ($original_items instanceof self) {
      foreach ($original_items->getTracks() as $track) {
        $keys[] = static::reviewKey($track);
      }
    }
    return $keys;
  }

  /**
   * Finds the track that holds a file.
   */
  public function findByFileId(int|string $file_id): ?CaptionTrackItem {
    foreach ($this->list as $item) {
      if ($item instanceof CaptionTrackItem && (string) $item->target_id === (string) $file_id) {
        return $item;
      }
    }
    return NULL;
  }

}
