<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Plugin\Field\FieldType;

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
