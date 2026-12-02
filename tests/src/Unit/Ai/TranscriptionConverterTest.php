<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Unit\Ai;

use Drupal\captions_transcripts\WebVtt\WebVttParser;
use Drupal\captions_transcripts_ai\TranscriptionConverter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests turning speech-to-text output into WebVTT.
 */
#[CoversClass(TranscriptionConverter::class)]
#[Group('captions_transcripts')]
final class TranscriptionConverterTest extends TestCase {

  /**
   * Asserts the output is valid WebVTT and returns its cues as text.
   *
   * @return list<string>
   *   "start-end text" for each cue.
   */
  private function cues(?string $vtt): array {
    $this->assertNotNull($vtt);
    $result = (new WebVttParser())->parse($vtt);
    $this->assertTrue($result->isValid(), $vtt);
    return array_map(static fn ($cue): string => $cue->start . '-' . $cue->end . ' ' . str_replace("\n", '|', $cue->text), $result->cues);
  }

  /**
   * WebVTT from the provider passes through with tidy line endings.
   */
  public function testWebVtt(): void {
    $vtt = (new TranscriptionConverter())->convert("\u{FEFF}WEBVTT\r\n\r\n00:00.000 --> 00:01.000\r\nHi\r\n\r\n", NULL);
    $this->assertSame("WEBVTT\n\n00:00.000 --> 00:01.000\nHi\n", $vtt);
  }

  /**
   * SRT becomes WebVTT; its basic tags survive, other markup does not.
   */
  public function testSrt(): void {
    $srt = "1\r\n00:00:01,000 --> 00:00:02,500\r\n<i>Hello</i> & <font color=\"red\">welcome</font>\r\n\r\n2\r\n00:00:03,5 --> 00:00:04,000\r\nA < B\r\n";
    $this->assertSame([
      '1000-2500 <i>Hello</i> &amp; welcome',
      '3500-4000 A &lt; B',
    ], $this->cues((new TranscriptionConverter())->convert($srt, NULL)));
  }

  /**
   * Whisper-style segments become cues, split to fit the lines.
   */
  public function testSegments(): void {
    $raw = [
      'text' => 'ignored',
      'segments' => [
        ['start' => 0.0, 'end' => 2.0, 'text' => ' Short one.'],
        [
          'start' => 2.0,
          'end' => 8.0,
          'text' => ' This segment is far too long to fit in a single caption of two lines, so it must be split into more than one cue.',
        ],
        ['start' => 8.0, 'end' => 8.0, 'text' => 'Zero length is dropped.'],
        ['start' => 9.0, 'end' => 10.0, 'text' => '   '],
      ],
    ];
    $cues = $this->cues((new TranscriptionConverter())->convert('ignored', $raw, 42, 2));
    $this->assertSame('0-2000 Short one.', $cues[0]);
    $this->assertCount(3, $cues);
    // Split by length, covering the whole segment without gaps.
    $this->assertStringStartsWith('2000-', $cues[1]);
    $this->assertStringEndsWith('8000 cue.', explode(' ', $cues[2], 2)[0] . ' ' . substr($cues[2], -4));
    foreach (array_slice($cues, 1) as $cue) {
      foreach (explode('|', explode(' ', $cue, 2)[1]) as $line) {
        $this->assertLessThanOrEqual(42, mb_strlen($line));
      }
    }
  }

  /**
   * Word timings set split points exactly.
   */
  public function testWordTimings(): void {
    $words = [];
    $text = [];
    for ($i = 0; $i < 20; $i++) {
      $words[] = ['word' => "word$i", 'start' => $i * 0.5, 'end' => $i * 0.5 + 0.4];
      $text[] = "word$i";
    }
    $raw = ['segments' => [['start' => 0.0, 'end' => 10.0, 'text' => implode(' ', $text)]], 'words' => $words];
    $cues = $this->cues((new TranscriptionConverter())->convert('', $raw, 30, 1));
    $this->assertGreaterThan(1, count($cues));
    // The second cue starts exactly when its first word starts.
    [$times, $first] = explode(' ', $cues[1], 2);
    $index = (int) substr(explode(' ', $first)[0], 4);
    $this->assertSame((string) ($index * 500), explode('-', $times)[0]);
  }

  /**
   * Hugging Face style chunks and bare word lists are understood.
   */
  public function testChunksAndWords(): void {
    $converter = new TranscriptionConverter();
    $this->assertSame(['0-1500 Hello there.'], $this->cues($converter->convert('', [
      'chunks' => [
        [
          'timestamp' => [0.0, 1.5],
          'text' => ' Hello there.',
        ],
      ],
    ])));
    $this->assertSame(['0-900 Hi you'], $this->cues($converter->convert('', [
      'words' => [
        ['word' => 'Hi', 'start' => 0, 'end' => 0.4],
        ['word' => 'you', 'start' => 0.5, 'end' => 0.9],
      ],
    ])));
    // A string response wrapped in an array.
    $this->assertSame(['0-1000 Hi'], $this->cues($converter->convert('', ['text' => "WEBVTT\n\n00:00.000 --> 00:01.000\nHi\n"])));
    // Objects are read like arrays.
    $this->assertSame(['0-1500 Hello there.'], $this->cues($converter->convert('', (object) [
      'segments' => [
        (object) [
          'start' => 0,
          'end' => 1.5,
          'text' => 'Hello there.',
        ],
      ],
    ])));
  }

  /**
   * Untimed text has no captions in it.
   */
  public function testNoTiming(): void {
    $converter = new TranscriptionConverter();
    $this->assertNull($converter->convert('Just words.', ['text' => 'Just words.']));
    $this->assertNull($converter->convert('Just words.', NULL));
    $this->assertNull($converter->convert('', ['segments' => [['start' => 'soon', 'end' => 1, 'text' => 'x']]]));
  }

}
