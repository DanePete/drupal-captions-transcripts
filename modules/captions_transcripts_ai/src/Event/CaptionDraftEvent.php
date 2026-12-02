<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts_ai\Event;

use Drupal\ai\OperationType\SpeechToText\SpeechToTextOutput;
use Drupal\Component\EventDispatcher\Event;
use Drupal\media\MediaInterface;

/**
 * Lets modules convert or correct a caption draft before it is saved.
 *
 * Dispatched after the built-in conversion. $webVtt holds its result, or
 * NULL when the provider's output had no timing this module understands; a
 * subscriber can set WebVTT from the raw output, or fix the text, for
 * example to apply a glossary of product names. The result is validated
 * before it is saved, and always saved unreviewed.
 */
final class CaptionDraftEvent extends Event {

  /**
   * Constructs a CaptionDraftEvent.
   *
   * @param \Drupal\media\MediaInterface $media
   *   The media item being captioned.
   * @param \Drupal\ai\OperationType\SpeechToText\SpeechToTextOutput $output
   *   What the provider returned.
   * @param string $langcode
   *   The language of the captions.
   * @param string|null $webVtt
   *   The WebVTT draft, if any.
   */
  public function __construct(
    public readonly MediaInterface $media,
    public readonly SpeechToTextOutput $output,
    public readonly string $langcode,
    public ?string $webVtt,
  ) {}

}
