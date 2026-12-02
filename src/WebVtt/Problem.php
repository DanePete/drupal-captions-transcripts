<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\WebVtt;

/**
 * One problem found in a WebVTT file, tied to the line it was found on.
 */
final class Problem {

  /**
   * Constructs a Problem.
   *
   * @param \Drupal\captions_transcripts\WebVtt\ProblemCode $code
   *   What went wrong.
   * @param int $line
   *   The 1-based line number in the file, or 0 for the whole file.
   * @param array<string, string|int> $args
   *   Details for the message, keyed by placeholder name without prefix.
   */
  public function __construct(
    public readonly ProblemCode $code,
    public readonly int $line,
    public readonly array $args = [],
  ) {}

  /**
   * Gets the severity of the problem.
   */
  public function severity(): Severity {
    return $this->code->severity();
  }

  /**
   * Whether the problem stops the file being accepted.
   */
  public function isError(): bool {
    return $this->code->severity() === Severity::Error;
  }

}
