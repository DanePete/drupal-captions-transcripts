<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\WebVtt;

/**
 * Everything parsed from a WebVTT file, and every problem found.
 */
final class ParseResult {

  /**
   * Constructs a ParseResult.
   *
   * @param list<\Drupal\captions_transcripts\WebVtt\Cue> $cues
   *   The cues browsers would keep, in file order.
   * @param list<\Drupal\captions_transcripts\WebVtt\Problem> $problems
   *   The recorded problems, ordered by line. At most the parser's limit are
   *   kept; the counts below cover all of them.
   * @param int $errorCount
   *   How many errors were found in total.
   * @param int $warningCount
   *   How many warnings were found in total.
   * @param string $header
   *   The text after "WEBVTT" on the first line.
   * @param list<string> $styles
   *   The CSS of each STYLE block.
   * @param list<string> $regions
   *   The identifiers of the regions defined.
   */
  public function __construct(
    public readonly array $cues,
    public readonly array $problems,
    public readonly int $errorCount,
    public readonly int $warningCount,
    public readonly string $header = '',
    public readonly array $styles = [],
    public readonly array $regions = [],
  ) {}

  /**
   * Whether the file has no errors.
   */
  public function isValid(): bool {
    return $this->errorCount === 0;
  }

  /**
   * Gets the recorded errors.
   *
   * @return list<\Drupal\captions_transcripts\WebVtt\Problem>
   *   The errors.
   */
  public function errors(): array {
    return array_values(array_filter($this->problems, static fn (Problem $problem): bool => $problem->isError()));
  }

  /**
   * Gets the recorded warnings.
   *
   * @return list<\Drupal\captions_transcripts\WebVtt\Problem>
   *   The warnings.
   */
  public function warnings(): array {
    return array_values(array_filter($this->problems, static fn (Problem $problem): bool => !$problem->isError()));
  }

  /**
   * Gets the time from the first cue start to the last cue end.
   *
   * @return array{0: int, 1: int}|null
   *   The first start and last end in milliseconds, or NULL without cues.
   */
  public function span(): ?array {
    if ($this->cues === []) {
      return NULL;
    }
    $start = PHP_INT_MAX;
    $end = 0;
    foreach ($this->cues as $cue) {
      $start = min($start, $cue->start);
      $end = max($end, $cue->end);
    }
    return [$start, $end];
  }

}
