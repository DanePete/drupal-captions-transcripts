<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\WebVtt;

/**
 * The node tree of one cue's text, and the problems found in it.
 */
final class CueTextResult {

  /**
   * Constructs a CueTextResult.
   *
   * @param \Drupal\captions_transcripts\WebVtt\CueNode $root
   *   The root of the node tree.
   * @param list<\Drupal\captions_transcripts\WebVtt\Problem> $problems
   *   The first problems, with lines counted from 0 at the first line of the
   *   cue text. The parser stores only a bounded number.
   * @param int $errorCount
   *   All errors found, including those past the storage limit.
   * @param int $warningCount
   *   All warnings found, including those past the storage limit.
   */
  public function __construct(
    public readonly CueNode $root,
    public readonly array $problems,
    public readonly int $errorCount = 0,
    public readonly int $warningCount = 0,
  ) {}

}
