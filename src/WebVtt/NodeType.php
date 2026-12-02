<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\WebVtt;

/**
 * The kinds of WebVTT Node Object that cue text parses into.
 *
 * @see https://www.w3.org/TR/webvtt1/#webvtt-cue-text-parsing-rules
 */
enum NodeType: string {

  case Root = 'root';
  case ClassSpan = 'c';
  case Italic = 'i';
  case Bold = 'b';
  case Underline = 'u';
  case Ruby = 'ruby';
  case RubyText = 'rt';
  case Voice = 'v';
  case Language = 'lang';
  case Text = 'text';
  case Timestamp = 'timestamp';

  /**
   * Gets the node type a start tag name creates, if WebVTT knows the tag.
   */
  public static function fromTagName(string $name): ?self {
    return match ($name) {
      'c' => self::ClassSpan,
      'i' => self::Italic,
      'b' => self::Bold,
      'u' => self::Underline,
      'ruby' => self::Ruby,
      'rt' => self::RubyText,
      'v' => self::Voice,
      'lang' => self::Language,
      default => NULL,
    };
  }

}
