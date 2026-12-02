<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\WebVtt;

/**
 * Extra checks for files used as a chapters track.
 *
 * WebVTT defines a chapters file as plain-text titles whose cues nest: a cue
 * may sit inside another or apart from it, but never half overlap it.
 * Browsers still load other files as chapters, so these are warnings.
 *
 * @see https://www.w3.org/TR/webvtt1/#webvtt-file-using-chapter-title-text
 */
final class ChapterRules {

  /**
   * Checks a parsed file against the chapter rules.
   *
   * @return list<\Drupal\captions_transcripts\WebVtt\Problem>
   *   The warnings found.
   */
  public static function check(ParseResult $result): array {
    $problems = [];
    $parser = new CueTextParser();
    foreach ($result->cues as $cue) {
      if ($parser->parse($cue->text)->root->hasMarkup()) {
        $problems[] = new Problem(ProblemCode::ChapterMarkup, $cue->line + 1);
      }
    }

    $cues = $result->cues;
    usort($cues, static fn (Cue $a, Cue $b): int => [$a->start, $b->end] <=> [$b->start, $a->end]);
    $open = [];
    foreach ($cues as $cue) {
      while ($open !== [] && $open[count($open) - 1]->end <= $cue->start) {
        array_pop($open);
      }
      if ($open !== [] && $cue->end > $open[count($open) - 1]->end) {
        $problems[] = new Problem(ProblemCode::ChaptersNotNested, $cue->line, [
          'other' => $open[count($open) - 1]->line,
        ]);
      }
      $open[] = $cue;
    }
    return $problems;
  }

}
