<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Unit\WebVtt;

use Drupal\captions_transcripts\WebVtt\ProblemCode;
use Drupal\captions_transcripts\WebVtt\Timestamp;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests reading and writing WebVTT timestamps.
 */
#[CoversClass(Timestamp::class)]
#[Group('captions_transcripts')]
final class TimestampTest extends TestCase {

  /**
   * Timestamps parse to milliseconds, as the spec's algorithm does.
   */
  #[DataProvider('parseProvider')]
  public function testParse(string $input, ?int $expected): void {
    $this->assertSame($expected, Timestamp::parse($input));
  }

  /**
   * Provides timestamps.
   *
   * @return array<string, array{string, int|null}>
   *   Test cases.
   */
  public static function parseProvider(): array {
    return [
      'minutes and seconds' => ['01:02.003', 62003],
      'hours' => ['01:02:03.004', 3723004],
      'many hours' => ['1000:00:00.000', 3600000000],
      'single-digit hours' => ['1:00:00.000', 3600000],
      'zero' => ['00:00.000', 0],
      'largest minute value' => ['59:59.999', 3599999],
      'minutes over 59 need hours' => ['60:00.000', NULL],
      'seconds over 59' => ['00:60.000', NULL],
      'comma' => ['00:01,000', NULL],
      'short fraction' => ['00:01.00', NULL],
      'long fraction' => ['00:01.0000', NULL],
      'trailing text' => ['00:01.000x', NULL],
      'empty' => ['', NULL],
      'negative' => ['-00:01.000', NULL],
    ];
  }

  /**
   * Failures say why.
   */
  public function testFailureReasons(): void {
    $position = 0;
    $failure = NULL;
    $canonical = TRUE;
    $this->assertNull(Timestamp::collect('00:01,000', $position, $failure, $canonical));
    $this->assertSame(ProblemCode::TimingCommaDecimal, $failure);
    $position = 0;
    $this->assertNull(Timestamp::collect('00:00:61.000', $position, $failure, $canonical));
    $this->assertSame(ProblemCode::TimingFieldOutOfRange, $failure);
    $position = 0;
    $this->assertSame(3600000, Timestamp::collect('1:00:00.000', $position, $failure, $canonical));
    $this->assertNull($failure);
    $this->assertFalse($canonical);
  }

  /**
   * Formatting covers WebVTT, clock and HTML duration forms.
   */
  public function testFormatting(): void {
    $this->assertSame('00:00:00.000', Timestamp::format(0));
    $this->assertSame('01:02:03.004', Timestamp::format(3723004));
    $this->assertSame('100:00:00.000', Timestamp::format(360000000));
    $this->assertSame('00:00:00.000', Timestamp::format(-5));
    $this->assertSame('0:00', Timestamp::formatClock(999));
    $this->assertSame('1:05', Timestamp::formatClock(65000));
    $this->assertSame('1:02:03', Timestamp::formatClock(3723004));
    $this->assertSame('PT0S', Timestamp::formatDuration(0));
    $this->assertSame('PT1M5S', Timestamp::formatDuration(65000));
    $this->assertSame('PT1H2M3S', Timestamp::formatDuration(3723004));
    $this->assertSame('PT1H', Timestamp::formatDuration(3600000));
  }

}
