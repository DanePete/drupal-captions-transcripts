<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Functional;

use Drupal\captions_transcripts\Drush\Commands\CaptionsTranscriptsCommands;
use Drush\TestTraits\DrushTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Drush commands.
 */
#[CoversClass(CaptionsTranscriptsCommands::class)]
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class DrushCommandsTest extends CaptionsBrowserTestBase {

  use DrushTestTrait;

  /**
   * Validation reports problems and fails on errors, for CI use.
   */
  public function testValidate(): void {
    $good = $this->tempFilesDirectory . '/good.vtt';
    file_put_contents($good, static::captionsVtt());
    $this->drush('captions-transcripts:validate', [$good]);
    $this->assertStringContainsString('Cues: 4. Errors: 0. Warnings: 0.', $this->getOutput());

    $bad = $this->tempFilesDirectory . '/bad.vtt';
    file_put_contents($bad, "WEBVTT\n\n00:00:01,000 --> 00:00:02,000\nComma\n\n00:00.000 --> 00:01.000\n<font>x</font>\n");
    $this->drush('captions-transcripts:validate', [$bad], [], NULL, NULL, 1);
    $output = $this->getOutput();
    $this->assertStringContainsString('Error: Line 3: 00:00:01,000 --> 00:00:02,000 uses a comma before the milliseconds.', $output);
    $this->assertStringContainsString('Warning: Line 7: <font> is not a WebVTT tag.', $output);

    $this->drush('captions-transcripts:validate', [$bad], ['format' => 'json'], NULL, NULL, 1);
    $json = $this->getOutputFromJSON();
    $this->assertFalse($json['valid']);
    $this->assertSame(1, $json['cues']);
    $this->assertSame('timing_comma_decimal', $json['problems'][0]['code']);

    // Managed files by ID, and the chapter rules.
    $file = $this->createVttFile("WEBVTT\n\n00:00.000 --> 01:00.000\nThe <b>First</b> Minute\n\n00:30.000 --> 01:30.000\nOverlap\n", 'chapters.vtt');
    $this->drush('ct-validate', [(string) $file->id()], ['chapters' => NULL]);
    $this->assertStringContainsString('chapter titles should be plain text', $this->getOutput());
    $this->assertStringContainsString('overlaps the chapter at line 3', $this->getOutput());

    $this->drush('captions-transcripts:validate', ['/no/such/file.vtt'], [], NULL, NULL, 1);
  }

  /**
   * The report counts media and can fail a deploy check.
   */
  public function testReport(): void {
    $this->createCaptionedMedia($this->videoType, []);
    $this->drush('captions-transcripts:report');
    $this->assertStringContainsString('No captions: 1', $this->getOutput());
    $this->drush('captions-transcripts:report', [], ['fail-on' => 'missing'], NULL, NULL, 1);
    $this->drush('captions-transcripts:report', [], ['fail-on' => 'draft']);
    // A mistyped status fails instead of passing the gate.
    $this->drush('captions-transcripts:report', [], ['fail-on' => 'mising'], NULL, NULL, 1);
    $this->assertStringContainsString('Unknown status in --fail-on: mising', $this->getErrorOutput());
    $this->drush('ct-report', [], ['format' => 'json']);
    $this->assertSame(1, $this->getOutputFromJSON('counts')['missing']);
  }

  /**
   * Setup takes media type IDs or --all, and says what it did.
   */
  public function testSetup(): void {
    $this->createMediaType('audio_file', ['id' => 'podcast', 'label' => 'Podcast']);
    $this->createMediaType('file', ['id' => 'document', 'label' => 'Document']);

    $this->drush('captions-transcripts:setup', ['podcast']);
    $this->assertStringContainsString('podcast: Added the Captions and transcripts field.', $this->getErrorOutput());
    $this->drush('ct-setup', [], ['all' => NULL]);
    $this->assertStringContainsString('podcast was already set up.', $this->getErrorOutput());
    $this->assertStringContainsString('video was already set up.', $this->getErrorOutput());
    $this->assertStringNotContainsString('document', $this->getErrorOutput());

    $this->drush('ct-setup', [], [], NULL, NULL, 1);
    $this->drush('ct-setup', ['document'], [], NULL, NULL, 1);
    $this->assertStringContainsString('document does not hold video or audio.', $this->getErrorOutput());
    $this->drush('ct-setup', ['acme'], [], NULL, NULL, 1);
    $this->assertStringContainsString('No media type acme.', $this->getErrorOutput());
  }

}
