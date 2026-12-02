<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Kernel;

use Drupal\captions_transcripts\ProblemFormatter;
use Drupal\captions_transcripts\WebVtt\Problem;
use Drupal\captions_transcripts\WebVtt\ProblemCode;
use Drupal\captions_transcripts\WebVtt\WebVttParser;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the messages editors see for WebVTT problems.
 */
#[CoversClass(ProblemFormatter::class)]
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class ProblemFormatterTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['captions_transcripts', 'field', 'file', 'image', 'media', 'system', 'user'];

  /**
   * Every problem has a message, and file content is escaped in it.
   */
  public function testEveryCode(): void {
    $formatter = \Drupal::service(ProblemFormatter::class);
    $hostile = '<img src=x onerror=alert(1)>';
    foreach (ProblemCode::cases() as $code) {
      $args = [
        'text' => $hostile,
        'context' => 'timing',
        'size' => 10,
        'max' => 5,
        'start' => '00:00:01.000',
        'end' => '00:00:00.500',
        'previous' => '00:00:02.000',
        'id' => $hostile,
        'name' => $hostile,
        'value' => $hostile,
        'tag' => $hostile,
        'time' => '00:00:03.000',
        'other' => 9,
      ];
      $message = (string) $formatter->format(new Problem($code, 7, $args));
      $this->assertNotSame('', $message, $code->value);
      $this->assertStringNotContainsString('<img', $message, $code->value);
      $this->assertStringNotContainsString('@', str_replace('@import', '', $message), "Placeholder left in {$code->value}");
    }
  }

  /**
   * Results are listed errors first, then summarized past the limit.
   */
  public function testFormatResult(): void {
    $result = (new WebVttParser())->parse("WEBVTT\n\nstray one\n\nstray two\n\nstray three\n\n00:00.000 --> 00:01.000\n<font>x</font>\n");
    $formatter = \Drupal::service(ProblemFormatter::class);
    $messages = array_map('strval', $formatter->formatResult($result, 2));
    $this->assertCount(3, $messages);
    $this->assertStringContainsString('Line 3:', $messages[0]);
    $this->assertSame('There are 2 more problems.', $messages[2]);
    $errors = array_map('strval', $formatter->formatResult($result, 10, TRUE));
    $this->assertCount(3, $errors);
  }

}
