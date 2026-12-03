<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Unit\WebVtt;

use Drupal\captions_transcripts\WebVtt\ParseResult;
use Drupal\captions_transcripts\WebVtt\Problem;
use Drupal\captions_transcripts\WebVtt\ProblemCode;
use Drupal\captions_transcripts\WebVtt\WebVttParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the WebVTT parser against the spec's parsing and authoring rules.
 */
#[CoversClass(WebVttParser::class)]
#[CoversClass(ParseResult::class)]
#[Group('captions_transcripts')]
final class WebVttParserTest extends TestCase {

  /**
   * Parses a file.
   */
  private function parse(string $data, int $max_bytes = WebVttParser::DEFAULT_MAX_BYTES, int $max_problems = 200): ParseResult {
    return (new WebVttParser($max_bytes, $max_problems))->parse($data);
  }

  /**
   * Gets "line:code" for every problem, for compact assertions.
   *
   * @return list<string>
   *   The problems.
   */
  private function codes(ParseResult $result): array {
    return array_map(static fn (Problem $problem): string => $problem->line . ':' . $problem->code->value, $result->problems);
  }

  /**
   * A conforming file parses cleanly, with ids, settings and timings.
   */
  public function testValidFile(): void {
    $result = $this->parse("WEBVTT - Acme tour\n\nREGION\nid:fred width:40% lines:3 regionanchor:0%,100% viewportanchor:10%,90% scroll:up\n\nSTYLE\n::cue { color: yellow; }\n\nNOTE This is a comment\nover two lines\n\nintro\n00:01.000 --> 00:04.000 align:start position:10%,line-left line:-1 size:50% region:fred\n<v Ada>Hello <i>there</i></v>\n\n01:00:00.000 --> 01:00:02.500\nAn hour in.\n");
    $this->assertSame([], $this->codes($result));
    $this->assertTrue($result->isValid());
    $this->assertSame('- Acme tour', $result->header);
    $this->assertCount(2, $result->cues);
    $this->assertSame(['fred'], $result->regions);
    $this->assertSame(['::cue { color: yellow; }'], $result->styles);
    $cue = $result->cues[0];
    $this->assertSame('intro', $cue->id);
    $this->assertSame(1000, $cue->start);
    $this->assertSame(4000, $cue->end);
    $this->assertSame(13, $cue->line);
    $this->assertSame("<v Ada>Hello <i>there</i></v>", $cue->text);
    $this->assertSame([
      'align' => 'start',
      'position' => '10%,line-left',
      'line' => '-1',
      'size' => '50%',
      'region' => 'fred',
    ], $cue->settings);
    $this->assertSame(3600000, $result->cues[1]->start);
    $this->assertSame([1000, 3602500], $result->span());
  }

  /**
   * Byte order marks and every kind of line ending are accepted.
   */
  #[DataProvider('lineEndingProvider')]
  public function testLineEndings(string $data): void {
    $result = $this->parse($data);
    $this->assertSame([], $this->codes($result));
    $this->assertCount(2, $result->cues);
    $this->assertSame("Line one\nline two", $result->cues[0]->text);
    $this->assertSame(7, $result->cues[1]->line);
  }

  /**
   * Provides the same file with different line endings.
   *
   * @return array<string, array{string}>
   *   Test cases.
   */
  public static function lineEndingProvider(): array {
    $lines = ['WEBVTT', '', '00:00.000 --> 00:01.000', 'Line one', 'line two', '00:01.000 --> 00:02.000', 'Next'];
    // The cues need a blank line between them.
    array_splice($lines, 5, 0, ['']);
    return [
      'LF' => [implode("\n", $lines) . "\n"],
      'CRLF' => [implode("\r\n", $lines) . "\r\n"],
      'CR' => [implode("\r", $lines) . "\r"],
      'BOM, no final newline' => ["\xEF\xBB\xBF" . implode("\n", $lines)],
    ];
  }

  /**
   * Files that are not WebVTT at all are refused at the first line.
   */
  #[DataProvider('signatureProvider')]
  public function testSignature(string $data, ProblemCode $code): void {
    $result = $this->parse($data);
    $this->assertFalse($result->isValid());
    $this->assertSame($code, $result->problems[0]->code);
    $this->assertSame([], $result->cues);
  }

  /**
   * Provides files with a bad signature.
   *
   * @return array<string, array{string, \Drupal\captions_transcripts\WebVtt\ProblemCode}>
   *   Test cases.
   */
  public static function signatureProvider(): array {
    return [
      'empty' => ['', ProblemCode::MissingSignature],
      'lowercase' => ["webvtt\n\n00:00.000 --> 00:01.000\nx\n", ProblemCode::MissingSignature],
      'no separator' => ["WEBVTT-\n", ProblemCode::MissingSignature],
      'SubRip' => ["1\n00:00:01,000 --> 00:00:02,000\nHello\n", ProblemCode::LooksLikeSrt],
      'SubRip after blank lines' => ["\n\n1\n00:00:01,000 --> 00:00:02,000\nHello\n", ProblemCode::LooksLikeSrt],
    ];
  }

  /**
   * The bare signature is a valid file with no cues, which is refused.
   */
  public function testNoCues(): void {
    foreach (["WEBVTT", "WEBVTT\n", "WEBVTT\n\nNOTE nothing here\n"] as $data) {
      $result = $this->parse($data);
      $this->assertSame(['0:no_cues'], $this->codes($result), $data);
    }
  }

  /**
   * Timing lines browsers would drop are errors that name the reason.
   */
  #[DataProvider('timingProvider')]
  public function testBadTimings(string $timing, ProblemCode $code): void {
    $result = $this->parse("WEBVTT\n\n00:00.000 --> 00:01.000\nKept\n\n$timing\nDropped\n");
    $this->assertCount(1, $result->cues);
    $this->assertSame(['6:' . $code->value], $this->codes($result));
    $this->assertSame($timing, $result->problems[0]->args['text']);
  }

  /**
   * Provides timing lines a browser would not accept.
   *
   * @return array<string, array{string, \Drupal\captions_transcripts\WebVtt\ProblemCode}>
   *   Test cases.
   */
  public static function timingProvider(): array {
    return [
      'comma before milliseconds' => ['00:00:01,000 --> 00:00:02,000', ProblemCode::TimingCommaDecimal],
      'minutes above 59' => ['00:61:00.000 --> 00:62:00.000', ProblemCode::TimingFieldOutOfRange],
      'seconds above 59' => ['00:00:60.000 --> 00:01:00.000', ProblemCode::TimingFieldOutOfRange],
      'two-digit milliseconds' => ['00:01.00 --> 00:02.000', ProblemCode::TimingMalformed],
      'one-digit minutes without hours' => ['0:01.000 --> 0:02.000', ProblemCode::TimingMalformed],
      'junk before the arrow' => ['00:01.000 x--> 00:02.000', ProblemCode::TimingMalformed],
      'missing end' => ['00:01.000 -->', ProblemCode::TimingMalformed],
      'letters' => ['one --> two', ProblemCode::TimingMalformed],
    ];
  }

  /**
   * Forms that browsers accept but the syntax does not are warnings.
   */
  public function testNonCanonicalTimings(): void {
    $result = $this->parse("WEBVTT\n\n1:00:00.000 --> 1:00:01.000\nSingle-digit hours\n\n01:00:02.000-->01:00:03.000\nNo spaces\n");
    $this->assertTrue($result->isValid());
    $this->assertCount(2, $result->cues);
    $this->assertSame(3600000, $result->cues[0]->start);
    $this->assertSame(['3:non_canonical_timestamp', '6:non_canonical_timestamp'], $this->codes($result));
  }

  /**
   * Hours have no upper limit; minutes and seconds wrap at 59.
   */
  public function testLongDurations(): void {
    $result = $this->parse("WEBVTT\n\n123:59:59.999 --> 124:00:00.000\nLong\n");
    $this->assertSame([], $this->codes($result));
    $this->assertSame(((123 * 60 + 59) * 60 + 59) * 1000 + 999, $result->cues[0]->start);
  }

  /**
   * A cue that ends when it starts never shows, so it is an error.
   */
  public function testEndNotAfterStart(): void {
    $result = $this->parse("WEBVTT\n\n00:02.000 --> 00:02.000\nZero length\n\n00:03.000 --> 00:02.500\nBackwards\n");
    $this->assertSame(['3:cue_end_not_after_start', '6:cue_end_not_after_start'], $this->codes($result));
    $this->assertSame('00:00:02.000', $result->problems[0]->args['start']);
  }

  /**
   * Cues must be in start order; overlapping is fine.
   */
  public function testOrdering(): void {
    $result = $this->parse("WEBVTT\n\n00:05.000 --> 00:08.000\nFirst\n\n00:06.000 --> 00:07.000\nOverlaps, fine\n\n00:06.000 --> 00:09.000\nSame start, fine\n\n00:01.000 --> 00:02.000\nOut of order\n");
    $this->assertSame(['12:cue_out_of_order'], $this->codes($result));
    $this->assertSame('00:00:06.000', $result->problems[0]->args['previous']);

    // Each cue is compared with the latest start, not just the cue above.
    $result = $this->parse("WEBVTT\n\n00:05.000 --> 00:06.000\nA\n\n00:01.000 --> 00:02.000\nB\n\n00:02.000 --> 00:03.000\nC\n");
    $this->assertSame(['6:cue_out_of_order', '9:cue_out_of_order'], $this->codes($result));
  }

  /**
   * Text outside any cue, and "-->" inside cue text, are caught.
   */
  public function testStrayText(): void {
    $result = $this->parse("WEBVTT\n\nJust some text\nwith no timing\n\n00:01.000 --> 00:02.000\nGood\nbut this line has --> in it\nand more\n");
    $this->assertSame(['3:orphan_text', '8:timing_malformed'], $this->codes($result));
    $this->assertSame('text', $result->problems[1]->args['context']);
    // The browser keeps the first part of the cue.
    $this->assertSame('Good', $result->cues[0]->text);
  }

  /**
   * A cue right after another, with no blank line, is read but warned about.
   */
  public function testMissingBlankLines(): void {
    $result = $this->parse("WEBVTT\n00:00.000 --> 00:01.000\nUnder the header\n00:01.000 --> 00:02.000\nNo gap\n");
    $this->assertCount(2, $result->cues);
    $this->assertSame(['2:missing_blank_line', '4:missing_blank_line'], $this->codes($result));
  }

  /**
   * Lines under the WEBVTT line are ignored by browsers; warn, not refuse.
   */
  public function testHeaderMetadata(): void {
    $result = $this->parse("WEBVTT\nKind: captions\nLanguage: en\n\n00:00.000 --> 00:01.000\nHello\n");
    $this->assertTrue($result->isValid());
    $this->assertSame(['2:header_text_ignored'], $this->codes($result));
  }

  /**
   * STYLE blocks may style cues but never load anything.
   */
  #[DataProvider('styleProvider')]
  public function testStyleSecurity(string $css, bool $allowed): void {
    $result = $this->parse("WEBVTT\n\nSTYLE\n$css\n\n00:00.000 --> 00:01.000\nHello\n");
    $this->assertSame($allowed, $result->isValid(), $css);
    $this->assertSame($allowed ? [] : ['3:style_external_resource'], $this->codes($result));
  }

  /**
   * Provides style blocks.
   *
   * @return array<string, array{string, bool}>
   *   Test cases.
   */
  public static function styleProvider(): array {
    return [
      'colors' => ['::cue(.loud) { color: red; font-weight: bold; }', TRUE],
      'background image' => ['::cue { background-image: url("https://tracker.example.test/p.gif"); }', FALSE],
      'uppercase URL' => ['::cue { background: URL(x.png); }', FALSE],
      'import' => ['@import "https://example.test/a.css";', FALSE],
      'escape hiding url' => ['::cue { background: u\72l(x.png); }', FALSE],
      'image-set' => ['::cue { background-image: image-set("a.png" 1x); }', FALSE],
    ];
  }

  /**
   * STYLE and REGION after the first cue are ignored by browsers.
   */
  public function testBlocksAfterCues(): void {
    $result = $this->parse("WEBVTT\n\n00:00.000 --> 00:01.000\nHello\n\nSTYLE\n::cue { color: red; }\n\nREGION\nid:late\n");
    $this->assertTrue($result->isValid());
    $this->assertSame(['6:style_after_cues', '9:region_after_cues'], $this->codes($result));
    $this->assertSame([], $result->styles);
  }

  /**
   * Cue settings are checked against the authoring syntax.
   */
  public function testCueSettings(): void {
    $result = $this->parse("WEBVTT\n\nREGION\nid:r1\n\n00:00.000 --> 00:01.000 align:middle position:120% size:50% size:60% color:red vertical:rl region:r2 line\nHello\n");
    $this->assertSame([
      '6:invalid_cue_setting',
      '6:invalid_cue_setting',
      '6:duplicate_cue_setting',
      '6:unknown_cue_setting',
      '6:unknown_region',
      '6:invalid_cue_setting',
    ], $this->codes($result));
    $this->assertTrue($result->isValid());
    $this->assertSame(['size' => '60%', 'vertical' => 'rl'], $result->cues[0]->settings);
  }

  /**
   * Region definitions are checked.
   */
  public function testRegionSettings(): void {
    $result = $this->parse("WEBVTT\n\nREGION\nwidth:140% lines:x scroll:down\n\n00:00.000 --> 00:01.000\nHello\n");
    $this->assertSame([
      '3:invalid_region_setting',
      '3:invalid_region_setting',
      '3:invalid_region_setting',
      '3:region_without_id',
    ], $this->codes($result));
    $this->assertSame([], $result->regions);
  }

  /**
   * Duplicate identifiers and empty cues are warnings.
   */
  public function testIdentifiersAndEmptyCues(): void {
    $result = $this->parse("WEBVTT\n\na\n00:00.000 --> 00:01.000\nOne\n\na\n00:01.000 --> 00:02.000\nTwo\n\n00:02.000 --> 00:03.000\n");
    $this->assertSame(['7:duplicate_cue_id', '11:empty_cue'], $this->codes($result));
    $this->assertCount(3, $result->cues);
  }

  /**
   * Problems inside cue text get the file's line numbers.
   */
  public function testCueTextLineNumbers(): void {
    $result = $this->parse("WEBVTT\n\n00:00.000 --> 00:01.000\nFirst line\nsecond <font>line</font>\nthird is 1 < 2\n");
    $this->assertSame(['5:unknown_tag', '6:text_dropped'], $this->codes($result));
    $this->assertFalse($result->isValid());
  }

  /**
   * Broken encodings are reported with the line.
   */
  public function testEncoding(): void {
    $result = $this->parse("WEBVTT\n\n00:00.000 --> 00:01.000\nCaf\xE9\n");
    $this->assertSame(['4:invalid_utf8'], $this->codes($result));
    $this->assertCount(1, $result->cues);

    $result = $this->parse("WEBVTT\n\n00:00.000 --> 00:01.000\nNul\0here\n");
    $this->assertSame(['4:nul_character'], $this->codes($result));
    $this->assertSame("Nul\u{FFFD}here", $result->cues[0]->text);
  }

  /**
   * Oversized files are refused without being parsed.
   */
  public function testSizeLimit(): void {
    $result = $this->parse("WEBVTT\n\n00:00.000 --> 00:01.000\n" . str_repeat('x', 100) . "\n", 64);
    $this->assertSame(['0:file_too_large'], $this->codes($result));
    $this->assertSame(64, $result->problems[0]->args['max']);
    $this->assertSame([], $result->cues);
  }

  /**
   * Past the storage limit, problems are counted but not kept.
   */
  public function testProblemLimit(): void {
    $data = "WEBVTT\n\n";
    for ($i = 0; $i < 30; $i++) {
      $data .= "stray $i\n\n";
    }
    $data .= "00:00.000 --> 00:01.000\nOk\n";
    $result = $this->parse($data, WebVttParser::DEFAULT_MAX_BYTES, 10);
    $this->assertCount(10, $result->problems);
    $this->assertSame(30, $result->errorCount);
    $this->assertCount(10, $result->errors());
    $this->assertSame([], $result->warnings());
  }

  /**
   * A large, realistic file parses in full, in little memory.
   *
   * Five thousand cues is about three hours of dense captions. Time is not
   * measured here: a clock says more about the machine than the parser, and
   * HostileInputTest covers the inputs that could make parsing slow.
   */
  public function testLargeFile(): void {
    $data = "WEBVTT\n\n";
    for ($i = 0; $i < 5000; $i++) {
      $start = $i * 2000;
      $data .= sprintf("%02d:%02d:%02d.000 --> %02d:%02d:%02d.500\n<v Speaker %d>Caption number %d with <i>some</i> text &amp; more.\n\n", intdiv($start, 3600000), intdiv($start % 3600000, 60000), intdiv($start % 60000, 1000), intdiv($start, 3600000), intdiv($start % 3600000, 60000), intdiv($start % 60000, 1000), $i % 3, $i);
    }
    memory_reset_peak_usage();
    $before = memory_get_peak_usage();
    $result = $this->parse($data);
    $added = memory_get_peak_usage() - $before;
    $this->assertSame([], $this->codes($result));
    $this->assertCount(5000, $result->cues);
    $this->assertSame(9998500, $result->cues[4999]->end);
    $this->assertLessThan(16 * 1024 * 1024, $added, sprintf('Parsing added %.1f MB of memory.', $added / 1048576));
  }

  /**
   * An arrow in a comment is a warning, as browsers lose nothing shown.
   *
   * The authoring rules forbid "-->" in a NOTE block. Browsers read such a
   * line as a failed timing line and skip the rest of its block, which is
   * comment text too. A NOTE line over a broken timing line is different:
   * that is a cue browsers drop, so it stays an error.
   */
  public function testArrowInComment(): void {
    foreach ([
      "WEBVTT\n\nNOTE converted from SRT --> VTT\n\n00:01.000 --> 00:02.000\nHello\n" => ['3:note_contains_arrow'],
      "WEBVTT\n\nNOTE\nconverted 00:01 --> 00:02 by a tool\n\n00:01.000 --> 00:02.000\nHello\n" => ['4:note_contains_arrow'],
      "WEBVTT\n\nNOTE\nfirst line\nsee --> here\nand more\n\n00:01.000 --> 00:02.000\nHello\n" => ['5:note_contains_arrow'],
      "WEBVTT\n\nNOTE\nfirst --> line\nsee --> here\n\n00:01.000 --> 00:02.000\nHello\n" => [
        '4:note_contains_arrow',
        '5:note_contains_arrow',
      ],
      // A timing line right after a comment is still a cue.
      "WEBVTT\n\nNOTE\nabout this\n00:01.000 --> 00:02.000\nHello\n" => ['5:missing_blank_line'],
    ] as $data => $codes) {
      $result = $this->parse($data);
      $this->assertSame($codes, $this->codes($result), $data);
      $this->assertTrue($result->isValid(), $data);
      $this->assertCount(1, $result->cues, $data);
      $this->assertSame('Hello', $result->cues[0]->text, $data);
    }

    $result = $this->parse("WEBVTT\n\nNOTE\n00:00:01,000 --> 00:00:02,000\nHello\n\n00:03.000 --> 00:04.000\nThere\n");
    $this->assertSame(['4:timing_comma_decimal'], $this->codes($result));
    // An arrow in cue text is still an error: the words after it are lost.
    $result = $this->parse("WEBVTT\n\nNOTE\n00:01.000 --> 00:02.000\nHello\nwhat --> now\n");
    $this->assertSame('NOTE', $result->cues[0]->id);
    $this->assertSame(['6:timing_malformed'], $this->codes($result));
  }

}
