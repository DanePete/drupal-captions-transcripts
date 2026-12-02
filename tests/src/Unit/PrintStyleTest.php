<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the print rule for a collapsed transcript.
 *
 * Browsers hide hidden="until-found" with content-visibility, not display, so
 * a rule that only sets display leaves the transcript out of a printout. No
 * browser driver can switch to print media, so this reads the stylesheet.
 */
#[Group('captions_transcripts')]
final class PrintStyleTest extends TestCase {

  /**
   * The print rule undoes both ways a transcript body can be hidden.
   */
  public function testPrintShowsCollapsedTranscript(): void {
    $css = (string) file_get_contents(dirname(__DIR__, 3) . '/css/transcript.css');
    $this->assertSame(1, preg_match('/@media print\s*\{(.*?)\n\}/s', $css, $match), 'The stylesheet has a print rule.');
    $this->assertStringContainsString('.captions-transcripts-transcript__body[hidden]', $match[1]);
    $this->assertStringContainsString('display: block;', $match[1]);
    $this->assertStringContainsString('content-visibility: visible;', $match[1]);
  }

}
