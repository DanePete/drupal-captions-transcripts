<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Plugin\Field\FieldFormatter;

use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\file\Plugin\Field\FieldFormatter\FileAudioFormatter;

/**
 * Core's audio formatter, plus track elements for reviewed caption tracks.
 *
 * Browsers do not draw captions over audio, but the tracks still load, so a
 * transcript on the same page can follow along and seek.
 */
#[FieldFormatter(
  id: 'captions_transcripts_audio',
  label: new TranslatableMarkup('Audio with captions'),
  description: new TranslatableMarkup('Display the file using an HTML5 audio tag, with caption and chapter tracks for a transcript to follow.'),
  field_types: [
    'file',
  ],
)]
class CaptionedAudioFormatter extends FileAudioFormatter {

  use CaptionedMediaFormatterTrait;

}
