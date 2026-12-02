<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\WebVtt;

/**
 * One cue from a WebVTT file.
 */
final class Cue {

  /**
   * Constructs a Cue.
   *
   * @param string $id
   *   The cue identifier, or an empty string.
   * @param int $start
   *   The start time in milliseconds.
   * @param int $end
   *   The end time in milliseconds.
   * @param string $text
   *   The raw cue payload, lines separated by "\n". It may hold WebVTT
   *   markup and character references: parse it with CueTextParser, never
   *   print it.
   * @param array<string, string> $settings
   *   The cue settings that were well formed, keyed by setting name.
   * @param int $line
   *   The 1-based line number of the timing line.
   */
  public function __construct(
    public readonly string $id,
    public readonly int $start,
    public readonly int $end,
    public readonly string $text,
    public readonly array $settings,
    public readonly int $line,
  ) {}

  /**
   * Gets the cue length in milliseconds.
   */
  public function duration(): int {
    return max(0, $this->end - $this->start);
  }

}
