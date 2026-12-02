<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Checks one caption track's kind, language and label.
 */
#[Constraint(
  id: 'CaptionsTranscriptsTrack',
  label: new TranslatableMarkup('Caption track', [], ['context' => 'Validation']),
  type: ['field_item:caption_track'],
)]
class CaptionTrackConstraint extends SymfonyConstraint {

  /**
   * Message when the kind is not allowed on the field.
   */
  public string $kindMessage = 'The kind %kind is not allowed for this field.';

  /**
   * Message when the language is missing.
   */
  public string $languageMissingMessage = 'Enter the language of the track, such as en or fr-CA.';

  /**
   * Message when the language is not a BCP 47 tag.
   */
  public string $languageInvalidMessage = '%value is not a valid language tag. Use a BCP 47 tag such as en, en-US or es-419.';

  /**
   * Message when the label is too long.
   */
  public string $labelLengthMessage = 'The label may be at most @max characters.';

}
