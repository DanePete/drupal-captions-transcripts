<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\FunctionalJavascript;

use Drupal\field\Entity\FieldConfig;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\media\MediaTypeInterface;
use Drupal\Tests\captions_transcripts\Traits\CaptionsTestTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Drives the admin forms the way a person does, in a real browser.
 *
 * Each test fills a field and presses the submit button at once, with no wait
 * between them, then waits on the result. A form that dropped the value typed
 * last, or that needed a wait to settle, would fail here and never in a test
 * that submits through the form API.
 */
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class FormsAtPersonPaceTest extends WebDriverTestBase {

  use CaptionsTestTrait;
  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['captions_transcripts', 'media', 'file', 'field', 'field_ui', 'help'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The video media type.
   */
  protected MediaTypeInterface $videoType;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->videoType = $this->createMediaType('video_file', ['id' => 'video', 'label' => 'Video']);
    $this->createCaptionField('video', 'field_captions', 'private');
    \Drupal::service('entity_display.repository')->getViewDisplay('media', 'video')
      ->setComponent('field_media_video_file', [
        'type' => 'captions_transcripts_video',
        'settings' => ['caption_field' => 'field_captions'],
      ])
      ->setComponent('field_captions', ['type' => 'captions_transcripts_transcript'])
      ->save();
    \Drupal::service('entity_display.repository')->getFormDisplay('media', 'video')
      ->setComponent('field_captions', ['type' => 'caption_track'])
      ->save();
    $this->config('media.settings')->set('standalone_url', TRUE)->save();
    \Drupal::service('router.builder')->rebuild();
  }

  /**
   * Forgets what this process cached, so it reads what the browser saved.
   *
   * Pressing a button in the browser saves in another process. Core's
   * submitForm() refreshes this one afterwards; a test that presses the
   * button itself has to. refreshVariables() also resets the cache bins,
   * whose fast (APCu) half would otherwise go on serving this process the
   * configuration it read before the save.
   */
  private function forgetCaches(): void {
    $this->refreshVariables();
    \Drupal::configFactory()->reset();
    foreach (['field_config', 'field_storage_config', 'entity_view_display'] as $type) {
      \Drupal::entityTypeManager()->getStorage($type)->resetCache();
    }
    \Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();
  }

  /**
   * Logs in someone who can review captions on any media.
   */
  private function loginReviewer(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'view media',
      'update any media',
      'review caption tracks',
      'access content',
    ]));
  }

  /**
   * The review screen marks a track reviewed on one press.
   */
  public function testReviewToggle(): void {
    $draft = $this->createVttFile(static::captionsVtt(), 'draft.vtt', 'private');
    $media = $this->createCaptionedMedia($this->videoType, [static::track($draft, 'captions', 'en', FALSE)]);
    $this->loginReviewer();
    $this->drupalGet('media/' . $media->id() . '/captions');
    $page = $this->getSession()->getPage();
    $session = $this->assertSession();

    $page->pressButton('Mark as reviewed');
    $this->assertTrue($session->waitForText('English captions is now available to visitors.'));
    $session->pageTextContains('Reviewed: shown to visitors');
    $this->assertTrue($this->firstTrack($this->loadMedia($media->id()))->isReviewed());

    $page->pressButton('Mark as waiting for review');
    $this->assertTrue($session->waitForText('English captions is hidden from visitors until it is reviewed again.'));
    $this->assertFalse($this->firstTrack($this->loadMedia($media->id()))->isReviewed());
  }

  /**
   * The cue editor keeps what was typed last, and its errors read in place.
   */
  public function testCueEditor(): void {
    $draft = $this->createVttFile(static::captionsVtt(), 'draft.vtt', 'private');
    $media = $this->createCaptionedMedia($this->videoType, [static::track($draft, 'captions', 'en', FALSE)]);
    $this->loginReviewer();
    $page = $this->getSession()->getPage();
    $session = $this->assertSession();
    $url = 'media/' . $media->id() . '/captions/field_captions/' . $draft->id();

    // Type, then Save at once: a refused file shows its lines.
    $this->drupalGet($url);
    $page->fillField('webvtt', "WEBVTT\n\n00:00:01,000 --> 00:00:02,000\nComma\n");
    $page->pressButton('Save');
    $this->assertTrue($session->waitForText('uses a comma before the milliseconds'));
    $this->assertSame('draft.vtt', (string) $this->firstTrack($this->loadMedia($media->id()))->entity?->getFilename());

    // A fixed file saves, and keeps every character typed.
    $page->fillField('webvtt', "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nTyped by a person, last word: zebra");
    $page->pressButton('Save and mark reviewed');
    $this->assertTrue($session->waitForText('It is available to visitors.'));
    $item = $this->firstTrack($this->loadMedia($media->id()));
    $this->assertTrue($item->isReviewed());
    $this->assertStringEndsWith("last word: zebra\n", (string) file_get_contents((string) $item->entity?->getFileUri()));
  }

  /**
   * Setting a media type up takes one press on the confirmation.
   */
  public function testSetup(): void {
    $this->createMediaType('audio_file', ['id' => 'podcast', 'label' => 'Podcast']);
    $this->drupalLogin($this->drupalCreateUser([
      'administer media types',
      'administer media fields',
      'administer media display',
      'administer media form display',
      'access administration pages',
    ]));
    $this->drupalGet('admin/structure/media/manage/podcast/captions');
    $this->getSession()->getPage()->pressButton('Set up captions');
    $this->assertTrue($this->assertSession()->waitForText('Added the Captions and transcripts field.'));
    $this->forgetCaches();
    $this->assertNotNull(FieldConfig::loadByName('media', 'podcast', 'field_media_caption_tracks'));
  }

  /**
   * The field settings keep every box ticked and the kind chosen last.
   */
  public function testFieldSettings(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'administer media fields',
      'access administration pages',
    ]));
    $this->drupalGet('admin/structure/media/manage/video/fields/media.video.field_captions');
    $page = $this->getSession()->getPage();
    $session = $this->assertSession();
    $this->assertNotNull($session->waitForField('settings[default_kind]'));

    $page->uncheckField('settings[reviewed_default]');
    $page->selectFieldOption('settings[default_kind]', 'subtitles');
    $page->pressButton('Save');
    $this->assertTrue($session->waitForText('Saved'));
    $this->forgetCaches();
    $field = FieldConfig::loadByName('media', 'video', 'field_captions');
    $this->assertNotNull($field);
    $this->assertFalse($field->getSetting('reviewed_default'));
    $this->assertSame('subtitles', $field->getSetting('default_kind'));
  }

  /**
   * The transcript display's settings, opened and saved like any formatter.
   */
  public function testFormatterSettings(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'administer media display',
      'access administration pages',
    ]));
    $this->drupalGet('admin/structure/media/manage/video/display');
    $page = $this->getSession()->getPage();
    $session = $this->assertSession();
    // Core 11.4 lists the view modes here and edits each at its own path;
    // 11.3 edits the default display on this page.
    if ($page->find('css', 'input[name="field_captions_settings_edit"]') === NULL) {
      $this->drupalGet('admin/structure/media/manage/video/display/default');
    }

    $gear = $session->waitForElementVisible('css', 'input[name="field_captions_settings_edit"]');
    $this->assertNotNull($gear);
    $gear->click();
    $heading = $session->waitForField('fields[field_captions][settings_edit_form][settings][heading]');
    $this->assertNotNull($heading);
    // Typed, then Update at once.
    $heading->setValue('Read along');
    $page->pressButton('field_captions_plugin_settings_update');
    $this->assertTrue($session->waitForText('Heading: Read along'));
    $page->pressButton('Save');
    $this->assertTrue($session->waitForText('Your settings have been saved.'));
    $this->forgetCaches();
    $component = \Drupal::service('entity_display.repository')->getViewDisplay('media', 'video')->getComponent('field_captions');
    $this->assertIsArray($component);
    $this->assertSame('Read along', $component['settings']['heading']);
  }

}
