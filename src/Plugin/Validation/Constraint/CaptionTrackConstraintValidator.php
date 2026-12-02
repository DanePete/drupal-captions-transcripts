<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Plugin\Validation\Constraint;

use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItem;
use Drupal\captions_transcripts\WebVtt\LanguageTag;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validates the CaptionsTranscriptsTrack constraint.
 */
class CaptionTrackConstraintValidator extends ConstraintValidator {

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    if (!$constraint instanceof CaptionTrackConstraint) {
      throw new UnexpectedTypeException($constraint, CaptionTrackConstraint::class);
    }
    if (!$value instanceof CaptionTrackItem || $value->isEmpty()) {
      return;
    }

    $kind = (string) $value->get('kind')->getValue();
    $allowed = (array) $value->getFieldDefinition()->getSetting('kinds');
    if ($kind !== '' && !in_array($kind, $allowed, TRUE)) {
      $this->context->buildViolation($constraint->kindMessage, ['%kind' => $kind])
        ->atPath('kind')
        ->addViolation();
    }

    $srclang = trim((string) $value->get('srclang')->getValue());
    if ($srclang === '') {
      // HTML only requires srclang for subtitles, but players group and
      // announce every track by language, so it is required here.
      $this->context->buildViolation($constraint->languageMissingMessage)
        ->atPath('srclang')
        ->addViolation();
    }
    elseif (!LanguageTag::isWellFormed($srclang)) {
      $this->context->buildViolation($constraint->languageInvalidMessage, ['%value' => $srclang])
        ->atPath('srclang')
        ->addViolation();
    }

    if (mb_strlen((string) $value->get('label')->getValue()) > 255) {
      $this->context->buildViolation($constraint->labelLengthMessage, ['@max' => 255])
        ->atPath('label')
        ->addViolation();
    }
  }

}
