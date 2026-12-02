<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Plugin\Validation\Constraint;

use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItem;
use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItemList;
use Drupal\captions_transcripts\TrackKind;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\TranslatableInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validates the CaptionsTranscriptsTrackList constraint.
 */
class CaptionTrackListConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  public function __construct(
    protected AccountInterface $currentUser,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('current_user'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    if (!$constraint instanceof CaptionTrackListConstraint) {
      throw new UnexpectedTypeException($constraint, CaptionTrackListConstraint::class);
    }
    if (!$value instanceof CaptionTrackItemList) {
      return;
    }

    $defaults = [];
    $seen = [];
    foreach ($value as $delta => $item) {
      if (!$item instanceof CaptionTrackItem || $item->isEmpty()) {
        continue;
      }
      $kind = $item->getKind();

      if ($item->get('is_default')->getValue()) {
        $group = $kind->defaultGroup();
        if (isset($defaults[$group])) {
          $this->context->buildViolation($constraint->defaultMessage, ['@group' => $this->groupLabel($kind)])
            ->atPath($delta . '.is_default')
            ->addViolation();
        }
        $defaults[$group] = TRUE;
      }

      $key = implode("\0", [
        $kind->value,
        strtolower(trim((string) $item->get('srclang')->getValue())),
        trim((string) $item->get('label')->getValue()),
      ]);
      if (isset($seen[$key])) {
        $this->context->buildViolation($constraint->duplicateMessage, [
          '@kind' => mb_strtolower((string) $kind->label()),
          '%language' => (string) $item->get('srclang')->getValue(),
        ])
          ->atPath($delta . '.label')
          ->addViolation();
      }
      $seen[$key] = TRUE;
    }

    $this->validateReviewPermission($value, $constraint);
  }

  /**
   * Refuses newly reviewed tracks from users who may not review.
   *
   * A track stays reviewed when the same file was already reviewed before
   * this change, so such users can still edit other fields and reorder.
   */
  protected function validateReviewPermission(CaptionTrackItemList $items, CaptionTrackListConstraint $constraint): void {
    if ($this->currentUser->hasPermission('review caption tracks')) {
      return;
    }
    $already_reviewed = $this->originalReviewedFileIds($items);
    foreach ($items as $delta => $item) {
      if (!$item instanceof CaptionTrackItem || $item->isEmpty() || !$item->isReviewed()) {
        continue;
      }
      if (!in_array((string) $item->target_id, $already_reviewed, TRUE)) {
        $this->context->buildViolation($constraint->reviewMessage)
          ->atPath($delta . '.reviewed')
          ->addViolation();
      }
    }
  }

  /**
   * Gets the file IDs that were reviewed in the saved copy of the entity.
   *
   * @return list<string>
   *   File IDs.
   */
  protected function originalReviewedFileIds(CaptionTrackItemList $items): array {
    $entity = $items->getEntity();
    if ($entity->isNew()) {
      return [];
    }
    $original = $this->entityTypeManager->getStorage($entity->getEntityTypeId())->loadUnchanged($entity->id());
    if (!$original instanceof FieldableEntityInterface) {
      return [];
    }
    $langcode = $items->getLangcode();
    if ($original instanceof TranslatableInterface && $original->hasTranslation($langcode)) {
      $original = $original->getTranslation($langcode);
    }
    $field_name = $items->getFieldDefinition()->getName();
    if (!$original->hasField($field_name)) {
      return [];
    }
    $ids = [];
    $original_items = $original->get($field_name);
    if ($original_items instanceof CaptionTrackItemList) {
      foreach ($original_items->getTracks() as $track) {
        $ids[] = (string) $track->target_id;
      }
    }
    return $ids;
  }

  /**
   * Gets the name of a kind's default group, for messages.
   */
  protected function groupLabel(TrackKind $kind): TranslatableMarkup {
    return match ($kind->defaultGroup()) {
      TrackKind::Captions->value => new TranslatableMarkup('captions or subtitles'),
      TrackKind::Descriptions->value => new TranslatableMarkup('descriptions'),
      default => new TranslatableMarkup('chapters'),
    };
  }

}
