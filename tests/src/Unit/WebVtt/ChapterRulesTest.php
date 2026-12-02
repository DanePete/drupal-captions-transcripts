<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Unit\WebVtt;

use Drupal\captions_transcripts\WebVtt\ChapterRules;
use Drupal\captions_transcripts\WebVtt\Problem;
use Drupal\captions_transcripts\WebVtt\WebVttParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the extra rules for chapter tracks.
 */
#[CoversClass(ChapterRules::class)]
#[Group('captions_transcripts')]
final class ChapterRulesTest extends TestCase {

  /**
   * Nested and separate chapters pass; half-overlapping ones and markup warn.
   */
  public function testRules(): void {
    // The spec's own example of nested chapters.
    $nested = (new WebVttParser())->parse("WEBVTT\n\n00:00.000 --> 01:24.000\nIntroduction\n\n00:00.000 --> 00:44.000\nTopics\n\n00:44.000 --> 01:19.000\nPresenters\n\n01:24.000 --> 05:00.000\nScrolling Effects\n\n01:35.000 --> 03:00.000\nDemo\n\n03:00.000 --> 05:00.000\nTimeline Panel\n");
    $this->assertSame([], ChapterRules::check($nested));

    $overlapping = (new WebVttParser())->parse("WEBVTT\n\n00:00.000 --> 01:00.000\nThe First Minute\n\n00:30.000 --> 01:30.000\nThe <b>Final</b> Minute\n");
    $problems = array_map(static fn (Problem $problem): string => $problem->line . ':' . $problem->code->value, ChapterRules::check($overlapping));
    $this->assertSame(['7:chapter_markup', '6:chapters_not_nested'], $problems);
  }

}
