<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\FunctionalJavascript;

use Behat\Mink\Driver\Selenium2Driver;
use Drupal\Core\File\FileExists;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\media\MediaInterface;
use Drupal\Tests\captions_transcripts\Traits\CaptionsTestTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the transcript in a real browser: keyboard, player and tracks.
 */
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class TranscriptTest extends WebDriverTestBase {

  use CaptionsTestTrait;
  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['captions_transcripts', 'media', 'file', 'field'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The media item on the page.
   */
  protected MediaInterface $media;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $type = $this->createMediaType('audio_file', ['id' => 'audio', 'label' => 'Audio']);
    $this->createCaptionField('audio');
    \Drupal::service('entity_display.repository')->getViewDisplay('media', 'audio')
      ->setComponent('field_media_audio_file', [
        'type' => 'captions_transcripts_audio',
        'settings' => ['caption_field' => 'field_captions'],
      ])
      ->setComponent('field_captions', [
        'type' => 'captions_transcripts_transcript',
        'settings' => ['collapsed' => TRUE, 'link_playback' => TRUE],
      ])
      ->save();
    $this->config('media.settings')->set('standalone_url', TRUE)->save();
    \Drupal::service('router.builder')->rebuild();
    $this->grantAnonymous(['view media', 'access content']);

    // Fifteen seconds of silence, so the browser has something to seek in.
    $audio = \Drupal::service('file.repository')->writeData(static::silence(15), 'public://acme-tour.wav', FileExists::Rename);
    $captions = $this->createVttFile(static::captionsVtt());
    $this->media = $this->createCaptionedMedia($type, [static::track($captions)], [
      'field_media_audio_file' => ['target_id' => $audio->id()],
    ]);
  }

  /**
   * Builds a WAV file of silence: 8 kHz, 8-bit, mono.
   */
  private static function silence(int $seconds): string {
    $data = str_repeat("\x80", 8000 * $seconds);
    return 'RIFF' . pack('V', 36 + strlen($data)) . 'WAVE'
      . 'fmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8)
      . 'data' . pack('V', strlen($data)) . $data;
  }

  /**
   * The heading becomes a keyboard-operable disclosure button.
   */
  public function testDisclosure(): void {
    $this->drupalGet($this->media->toUrl());
    $session = $this->assertSession();
    $button = $session->waitForElementVisible('css', 'button.captions-transcripts-transcript__toggle');
    $this->assertNotNull($button);
    $this->assertSame('Transcript', $button->getText());
    $this->assertSame('false', $button->getAttribute('aria-expanded'));
    $body_id = (string) $button->getAttribute('aria-controls');
    $this->assertNotSame('', $body_id);
    $body = $this->getSession()->getPage()->find('css', '#' . $body_id);
    $this->assertNotNull($body);
    $this->assertFalse($this->contentShown($body_id), 'The transcript starts closed.');
    // Hidden until found, so find-in-page can still reach it.
    $this->assertSame('until-found', $body->getAttribute('hidden'));
    // Still a heading, so screen reader users can jump to it.
    $this->assertNotNull($this->getSession()->getPage()->find('css', 'h2 > button.captions-transcripts-transcript__toggle'));

    // It is in the tab order, and Enter and Space work because it is a real
    // button. Keys are sent as real keystrokes, not synthetic events.
    $this->assertSame(0, $this->getSession()->evaluateScript('document.querySelector(".captions-transcripts-transcript__toggle").tabIndex'));
    $this->getSession()->executeScript('document.querySelector(".captions-transcripts-transcript__toggle").focus();');
    $this->pressKey("\u{E007}");
    $this->assertTrue($this->getSession()->wait(5000, 'document.querySelector(".captions-transcripts-transcript__toggle").getAttribute("aria-expanded") === "true"'));
    $this->assertTrue($this->contentShown($body_id), 'Enter opened the transcript.');
    $session->pageTextContains('Welcome to the Acme Rocket tour & demo.');
    $this->pressKey(' ');
    $this->assertTrue($this->getSession()->wait(5000, 'document.querySelector(".captions-transcripts-transcript__toggle").getAttribute("aria-expanded") === "false"'));
    $this->assertFalse($this->contentShown($body_id), 'Space closed the transcript.');

    // A find-in-page match opens it.
    $this->getSession()->executeScript('document.getElementById(' . json_encode($body_id) . ').dispatchEvent(new Event("beforematch"));');
    $this->assertTrue($this->getSession()->wait(5000, 'document.querySelector(".captions-transcripts-transcript__toggle").getAttribute("aria-expanded") === "true"'));
  }

  /**
   * Returns whether the transcript body's content is shown.
   *
   * @param string $id
   *   The body element's ID.
   */
  private function contentShown(string $id): bool {
    // The browser's own answer. WebDriver's "displayed" check differs between
    // Chrome versions for hidden="until-found" (content-visibility: hidden):
    // Chrome 127 calls the box displayed. checkVisibility() is false for
    // anything inside such a box, and for a display: none one, everywhere.
    return (bool) $this->getSession()->evaluateScript('(() => { const body = document.getElementById(' . json_encode($id) . '); const first = body && body.firstElementChild; return !!(first && first.checkVisibility()); })()');
  }

  /**
   * Sends a real keystroke to the focused element.
   *
   * @param string $key
   *   The key, as WebDriver names it.
   */
  private function pressKey(string $key): void {
    $driver = $this->getSession()->getDriver();
    $this->assertInstanceOf(Selenium2Driver::class, $driver);
    $webdriver = $driver->getWebDriverSession();
    $webdriver->postActions([
      'actions' => [
        [
          'type' => 'key',
          'id' => 'keyboard',
          'actions' => [
            ['type' => 'keyDown', 'value' => $key],
            ['type' => 'keyUp', 'value' => $key],
          ],
        ],
      ],
    ]);
    $webdriver->deleteActions();
  }

  /**
   * The browser loads the track from the site and parses every cue.
   */
  public function testTrackLoads(): void {
    $this->drupalGet($this->media->toUrl());
    $this->assertNotNull($this->assertSession()->waitForElement('css', 'audio track'));
    // Audio elements do not show tracks, so ask for this one explicitly.
    $this->getSession()->executeScript('document.querySelector("audio").textTracks[0].mode = "hidden";');
    $this->assertTrue($this->getSession()->wait(10000, 'document.querySelector("audio track").readyState === 2'), 'The track loaded.');
    $cues = $this->getSession()->evaluateScript('Array.from(document.querySelector("audio").textTracks[0].cues).map((cue) => [cue.id, cue.startTime, cue.endTime])');
    $this->assertSame([['intro', 0.5, 2], ['', 2, 4], ['', 4, 6.5], ['', 10, 12]], $cues);
  }

  /**
   * Times play the media from that point; the spoken words are marked.
   */
  public function testPlayback(): void {
    $this->drupalGet($this->media->toUrl());
    $session = $this->assertSession();
    $toggle = $session->waitForElementVisible('css', 'button.captions-transcripts-transcript__toggle');
    $this->assertNotNull($toggle);
    $toggle->click();
    $seek = $session->waitForElementVisible('css', 'button[aria-label="0:10, play from here"]');
    $this->assertNotNull($seek);
    $this->assertSame('0:10', $seek->getText());
    $time = $seek->find('css', 'time');
    $this->assertNotNull($time);
    $this->assertSame('PT10S', $time->getAttribute('datetime'));

    // Wait for the browser to know the media's length before seeking.
    $this->assertTrue($this->getSession()->wait(10000, 'document.querySelector("audio").readyState >= 1'));
    $seek->click();
    $this->assertTrue($this->getSession()->wait(10000, 'document.querySelector("audio").currentTime >= 10'));
    $this->getSession()->executeScript('document.querySelector("audio").pause();');

    // Seeking elsewhere moves the marker to the words spoken there.
    $this->getSession()->executeScript('document.querySelector("audio").currentTime = 4.5;');
    $this->assertTrue($this->getSession()->wait(10000, 'document.querySelectorAll("[aria-current=time]").length === 1 && document.querySelector("[aria-current=time]").textContent === "Thanks, Ada."'));
    $this->getSession()->executeScript('document.querySelector("audio").currentTime = 8;');
    $this->assertTrue($this->getSession()->wait(10000, 'document.querySelectorAll("[aria-current=time]").length === 0'), 'No words are spoken in the pause.');
    // The page stays where the reader is: focus did not move.
    $this->assertSame('0:10, play from here', $this->getSession()->evaluateScript('document.activeElement.getAttribute("aria-label")'));
  }

  /**
   * Without a player on the page, times stay plain text.
   */
  public function testWithoutPlayer(): void {
    \Drupal::service('entity_display.repository')->getViewDisplay('media', 'audio')
      ->removeComponent('field_media_audio_file')
      ->save();
    $this->drupalGet($this->media->toUrl());
    $session = $this->assertSession();
    $toggle = $session->waitForElementVisible('css', 'button.captions-transcripts-transcript__toggle');
    $this->assertNotNull($toggle);
    $toggle->click();
    $session->pageTextContains('0:10');
    $session->elementNotExists('css', 'button.captions-transcripts-transcript__seek');
  }

}
