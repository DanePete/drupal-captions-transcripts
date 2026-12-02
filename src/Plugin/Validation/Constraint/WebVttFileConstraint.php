<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Checks that an uploaded file is a WebVTT file browsers will play in full.
 *
 * Used as a file upload validator, so it runs on upload through the widget,
 * JSON:API and REST, and again whenever the host entity is validated.
 */
#[Constraint(
  id: 'CaptionsTranscriptsWebVtt',
  label: new TranslatableMarkup('WebVTT file', [], ['context' => 'Validation']),
  type: 'file',
)]
class WebVttFileConstraint extends SymfonyConstraint {

  /**
   * How many problems to list before summarizing the rest.
   */
  public int $maxMessages = 10;

}
