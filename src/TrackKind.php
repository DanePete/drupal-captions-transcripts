<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The values of the HTML track element's kind attribute this module handles.
 *
 * The "metadata" kind is left out: it is for scripts, shows nothing to
 * people, and has no accessibility purpose.
 *
 * @see https://html.spec.whatwg.org/multipage/media.html#attr-track-kind
 */
enum TrackKind: string {

  case Captions = 'captions';
  case Subtitles = 'subtitles';
  case Descriptions = 'descriptions';
  case Chapters = 'chapters';

  /**
   * Gets a human-readable name.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Captions => new TranslatableMarkup('Captions'),
      self::Subtitles => new TranslatableMarkup('Subtitles'),
      self::Descriptions => new TranslatableMarkup('Descriptions'),
      self::Chapters => new TranslatableMarkup('Chapters'),
    };
  }

  /**
   * Gets a longer explanation, for forms.
   */
  public function description(): TranslatableMarkup {
    return match ($this) {
      self::Captions => new TranslatableMarkup('Dialogue plus sound effects, music and speaker names, for people who cannot hear the audio.'),
      self::Subtitles => new TranslatableMarkup('Dialogue only, usually a translation, for people who can hear but not understand the audio.'),
      self::Descriptions => new TranslatableMarkup('Text descriptions of what is on screen, for people who cannot see the video.'),
      self::Chapters => new TranslatableMarkup('Chapter titles for navigating the media.'),
    };
  }

  /**
   * Gets the group within which only one track may be the default.
   *
   * HTML allows one default among captions and subtitles together, one among
   * descriptions, and one among chapters.
   */
  public function defaultGroup(): string {
    return $this === self::Subtitles ? self::Captions->value : $this->value;
  }

  /**
   * Whether the track holds what people say, so it can feed a transcript.
   */
  public function isSpoken(): bool {
    return $this === self::Captions || $this === self::Subtitles;
  }

  /**
   * Gets every kind as form options.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Labels keyed by kind value.
   */
  public static function options(): array {
    $options = [];
    foreach (self::cases() as $kind) {
      $options[$kind->value] = $kind->label();
    }
    return $options;
  }

}
