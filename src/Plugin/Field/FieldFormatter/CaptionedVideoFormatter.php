<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Plugin\Field\FieldFormatter;

use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\file\Plugin\Field\FieldFormatter\FileVideoFormatter;

/**
 * Core's video formatter, plus track elements for reviewed caption tracks.
 */
#[FieldFormatter(
  id: 'captions_transcripts_video',
  label: new TranslatableMarkup('Video with captions'),
  description: new TranslatableMarkup('Display the file using an HTML5 video tag, with caption, subtitle, description and chapter tracks.'),
  field_types: [
    'file',
  ],
)]
class CaptionedVideoFormatter extends FileVideoFormatter {

  use CaptionedMediaFormatterTrait;

}
