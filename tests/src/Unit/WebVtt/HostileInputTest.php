<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Unit\WebVtt;

use Drupal\captions_transcripts\WebVtt\CueTextParser;
use Drupal\captions_transcripts\WebVtt\NodeType;
use Drupal\captions_transcripts\WebVtt\ProblemCode;
use Drupal\captions_transcripts\WebVtt\WebVttParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests that small hostile files cost bounded time and memory.
 *
 * Each shape was reproduced against the first version of the parser: one cue
 * of repeated tags crashed PHP (memory, or a stack overflow on deep nesting)
 * or took seconds, because every problem was stored and located by scanning
 * the whole text again.
 *
 * What bounds the work is asserted directly: the problems stored, the nesting
 * depth, the nodes kept and the memory added. Time is only a last resort for
 * the shapes whose cost has no counter to assert, and it is never time on the
 * clock: see HANG_CPU_SECONDS.
 */
#[CoversClass(CueTextParser::class)]
#[CoversClass(WebVttParser::class)]
#[Group('captions_transcripts')]
final class HostileInputTest extends TestCase {

  /**
   * Processor seconds after which a parse counts as hung, never as slow.
   *
   * Every shape here costs the parser a third of a second or less. With a
   * list in place of a set, 200,000 unknown tags cost it 58 seconds and
   * 90,000 cue identifiers 69, growing with the square of the input. The
   * ceiling is sixty times what the parser needs, and it counts the
   * processor time this process used rather than time on the clock, so a
   * busy test machine cannot reach it; only that kind of growth can.
   */
  private const HANG_CPU_SECONDS = 20.0;

  /**
   * The most memory a hostile input may add, in bytes.
   */
  private const MAX_BYTES = 64 * 1024 * 1024;

  /**
   * Provides the hostile shapes: name => cue text, with an expected problem.
   *
   * @return array<string, array{string, \Drupal\captions_transcripts\WebVtt\ProblemCode}>
   *   Cue text and a problem the parser must still report.
   */
  public static function shapes(): array {
    return [
      '300,000 start tags' => [str_repeat('<b>', 300000), ProblemCode::NestingTooDeep],
      '300,000 unmatched end tags' => [str_repeat('</b>', 300000), ProblemCode::UnmatchedEndTag],
      '50,000 nested spans' => [str_repeat('<i>', 50000), ProblemCode::NestingTooDeep],
      '100,000 nested spans closed' => [
        str_repeat('<i>', 100000) . 'x' . str_repeat('</i>', 100000),
        ProblemCode::NestingTooDeep,
      ],
      '200,000 distinct unknown tags' => [
        implode('', array_map(static fn (int $i): string => '<t' . $i . '>', range(1, 200000))),
        ProblemCode::UnknownTag,
      ],
      '100,000 short elements' => [
        str_repeat('a <v x>b</v> &amp; <c.k>d</c>', 100000),
        ProblemCode::CueTooComplex,
      ],
      '300,000 bare less-than signs' => [str_repeat("<\n", 300000), ProblemCode::TextDropped],
      '500,000 bare ampersands' => [str_repeat('& ', 500000), ProblemCode::UnescapedAmpersand],
      '500,000 ampersand-letter pairs' => [str_repeat('&q', 500000), ProblemCode::UnescapedAmpersand],
    ];
  }

  /**
   * Runs a callable, failing if it is memory hungry or never comes back.
   */
  private function bounded(callable $work): mixed {
    memory_reset_peak_usage();
    $base = memory_get_peak_usage();
    $start = self::cpuSeconds();
    $result = $work();
    $seconds = self::cpuSeconds() - $start;
    $added = memory_get_peak_usage() - $base;
    $this->assertLessThan(self::MAX_BYTES, $added, sprintf('The parse added %.1f MB of memory.', $added / 1048576));
    $this->assertLessThan(self::HANG_CPU_SECONDS, $seconds, sprintf('The parse used %.1f seconds of processor time.', $seconds));
    return $result;
  }

  /**
   * Gets the processor time this process has used, in seconds.
   *
   * Waiting for a busy machine adds nothing to it, which a clock would count.
   */
  private static function cpuSeconds(): float {
    $usage = getrusage();
    if ($usage === FALSE) {
      // No accounting on this platform; the direct bounds still apply.
      return 0.0;
    }
    return $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']
      + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e6;
  }

  /**
   * Cue text parsing stays small and bounded, and still reports.
   */
  #[DataProvider('shapes')]
  public function testCueTextIsBounded(string $text, ProblemCode $expected): void {
    $result = $this->bounded(static fn () => (new CueTextParser())->parse($text));
    $this->assertLessThanOrEqual(CueTextParser::MAX_PROBLEMS, count($result->problems));
    $this->assertGreaterThan(0, $result->errorCount + $result->warningCount);
    $codes = array_map(static fn ($problem): ProblemCode => $problem->code, $result->problems);
    $this->assertContains($expected, $codes);
  }

  /**
   * A whole file of a hostile cue parses in bounds, with exact totals.
   */
  #[DataProvider('shapes')]
  public function testFileIsBounded(string $text, ProblemCode $expected): void {
    $file = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\n" . str_replace("\n", ' ', $text) . "\n";
    $result = $this->bounded(static fn () => (new WebVttParser())->parse($file));
    $this->assertLessThanOrEqual(200, count($result->problems));
    $this->assertCount(1, $result->cues);
    $this->assertGreaterThan(0, $result->errorCount + $result->warningCount);
  }

  /**
   * Tens of thousands of distinct cue identifiers parse in linear time.
   *
   * Each identifier used to be compared with every cue before it. The
   * comparisons have no counter to assert, so the hang ceiling is what
   * catches them coming back: 90,000 cues, nearly the largest file the
   * parser accepts, take a third of a second with a set and over a minute
   * without one.
   */
  public function testManyCueIdentifiers(): void {
    $file = "WEBVTT\n\n";
    for ($i = 0; $i < 90000; $i++) {
      $file .= "id$i\n00:00:01.000 --> 00:00:02.000\nx\n\n";
    }
    $file .= "id7\n00:00:03.000 --> 00:00:04.000\nrepeated\n";
    $this->assertLessThan(WebVttParser::DEFAULT_MAX_BYTES, strlen($file));
    $result = $this->bounded(static fn () => (new WebVttParser())->parse($file));
    $this->assertCount(90001, $result->cues);
    $duplicates = array_filter($result->problems, static fn ($problem): bool => $problem->code === ProblemCode::DuplicateCueId);
    $this->assertCount(1, $duplicates);
  }

  /**
   * A cue of too many pieces is cut off, reported as an error, and refused.
   */
  public function testCueSizeIsCapped(): void {
    $result = (new CueTextParser())->parse(str_repeat('x<b>y</b>', 20000));
    $codes = array_map(static fn ($problem): ProblemCode => $problem->code, $result->problems);
    $this->assertContains(ProblemCode::CueTooComplex, $codes);
    $this->assertGreaterThan(0, $result->errorCount);
    $file = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\n" . str_repeat('x<b>y</b>', 20000) . "\n";
    $this->assertFalse((new WebVttParser())->parse($file)->isValid());
    // An ordinary long cue is untouched.
    $normal = (new CueTextParser())->parse(str_repeat('word <i>word</i> ', 500));
    $this->assertSame(0, $normal->errorCount);
  }

  /**
   * Counts stay exact past the storage limit.
   */
  public function testCountsIncludeUnstoredProblems(): void {
    $result = (new CueTextParser())->parse(str_repeat('</b>', 1000));
    $this->assertCount(CueTextParser::MAX_PROBLEMS, $result->problems);
    $this->assertSame(1000, $result->warningCount);
    $this->assertSame(0, $result->errorCount);

    $file = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\n" . str_repeat('</b>', 1000) . "\n";
    $parsed = (new WebVttParser())->parse($file);
    $this->assertSame(1000, $parsed->warningCount);
    // Each cue stores a bounded number of problems, however many it has.
    $this->assertCount(CueTextParser::MAX_PROBLEMS, $parsed->problems);
  }

  /**
   * Lines of stored problems are right with the incremental counting.
   */
  public function testProblemLinesAreCounted(): void {
    $result = (new CueTextParser())->parse("one\ntwo </b>\nthree\n</i> four </u>");
    $lines = array_map(static fn ($problem): int => $problem->line, $result->problems);
    $this->assertSame([1, 3, 3], $lines);
  }

  /**
   * The tree never gets deeper than the cap, and keeps the text.
   */
  public function testNestingIsCapped(): void {
    $result = (new CueTextParser())->parse(str_repeat('<i>', 5000) . 'deep');
    $depth = 0;
    $node = $result->root;
    while ($node->children !== [] && $node->children[0]->type !== NodeType::Text) {
      $node = $node->children[0];
      $depth++;
    }
    $this->assertSame(CueTextParser::MAX_DEPTH, $depth);
    $this->assertSame('deep', $result->root->textContent());
  }

}
