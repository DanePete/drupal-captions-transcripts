<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\FieldableEntityInterface;

/**
 * Lets modules change a transcript before it is rendered.
 *
 * Subscribers can rename speakers, drop sections or add paragraphs. The
 * structure is the one TranscriptBuilder::build() returns; text nodes hold
 * plain text, which the template escapes, so do not put markup in them. Add
 * cacheability for anything a change depends on.
 *
 * @see \Drupal\captions_transcripts\Transcript\TranscriptBuilder::build()
 */
final class TranscriptBuildEvent extends Event {

  /**
   * Constructs a TranscriptBuildEvent.
   *
   * @param array{sections: list<array{chapter: array{title: string, level: int, start: string}|null, paragraphs: list<array<string, mixed>>}>, cue_count: int, joined: bool} $transcript
   *   The transcript.
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity whose caption field is rendered.
   * @param string $fieldName
   *   The caption track field.
   * @param string $language
   *   The language of the track the transcript was built from.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   The cacheability of the rendered transcript.
   */
  public function __construct(
    public array $transcript,
    public readonly FieldableEntityInterface $entity,
    public readonly string $fieldName,
    public readonly string $language,
    public readonly CacheableMetadata $cacheability,
  ) {}

}
