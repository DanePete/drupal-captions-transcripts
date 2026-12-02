<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\FunctionalJavascript;

use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\Tests\captions_transcripts\Traits\CaptionsTestTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests uploading caption tracks with the AJAX file widget.
 */
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class WidgetUploadTest extends WebDriverTestBase {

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createMediaType('video_file', ['id' => 'video', 'label' => 'Video']);
    $this->createCaptionField('video');
    \Drupal::service('entity_display.repository')->getFormDisplay('media', 'video')
      ->setComponent('field_captions', ['type' => 'caption_track'])
      ->save();
  }

  /**
   * Writes a file to upload.
   */
  private function localFile(string $contents, string $name): string {
    $path = $this->tempFilesDirectory . '/' . $name;
    file_put_contents($path, $contents);
    return $path;
  }

  /**
   * Attaches a file once the input accepts one.
   *
   * Core's file.js disables every other file input for a second after an
   * upload starts. A file attached to a disabled input is not sent, so a
   * fast upload followed at once by another would test nothing.
   */
  private function attachFile(string $name, string $path): void {
    $this->assertNotNull($this->assertSession()->waitForElement('css', 'input[name="' . $name . '"]:enabled'));
    $this->getSession()->getPage()->attachFileToField($name, $path);
  }

  /**
   * Uploading shows the track settings; a broken file shows its errors.
   */
  public function testUpload(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'create video media',
      'view media',
      'access content',
      'review caption tracks',
    ]));
    $this->drupalGet('media/add/video');
    $page = $this->getSession()->getPage();
    $session = $this->assertSession();

    $this->attachFile('files[field_media_video_file_0]', $this->localFile('acme video bytes', 'acme.mp4'));
    $this->assertNotNull($session->waitForButton('field_media_video_file_0_remove_button'));

    // A broken file is refused in place, with its line numbers.
    $this->attachFile('files[field_captions_0][]', $this->localFile("WEBVTT\n\n00:00:01,000 --> 00:00:02,000\nComma\n", 'broken.vtt'));
    $this->assertTrue($session->waitForText('uses a comma before the milliseconds'));
    $session->fieldNotExists('field_captions[0][kind]');

    // A good file brings up the settings for the track.
    $this->attachFile('files[field_captions_0][]', $this->localFile(static::captionsVtt(), 'acme-en.vtt'));
    $language = $session->waitForField('field_captions[0][srclang]');
    $this->assertNotNull($language);
    $this->assertSame('en', $language->getValue());
    $session->checkboxChecked('field_captions[0][reviewed]');
    $page->fillField('field_captions[0][label]', 'English');
    $page->fillField('name[0][value]', 'Acme rocket tour');
    $page->pressButton('Save');
    $this->assertTrue($session->waitForText('Acme rocket tour has been created.'));
    $item = $this->firstTrack($this->loadMedia(1));
    $this->assertSame('English', $item->get('label')->getValue());
    $this->assertTrue($item->isReviewed());
  }

}
