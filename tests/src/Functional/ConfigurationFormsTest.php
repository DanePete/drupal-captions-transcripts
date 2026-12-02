<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Functional;

use Drupal\captions_transcripts\Form\CaptionSetupForm;
use Drupal\captions_transcripts\Hook\HelpHooks;
use Drupal\captions_transcripts\Hook\MediaTypeHooks;
use Drupal\captions_transcripts\Hook\RequirementsHooks;
use Drupal\captions_transcripts\Plugin\Field\FieldFormatter\TranscriptDisplayTrait;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the field, widget and display settings forms, help and status.
 */
#[CoversClass(CaptionSetupForm::class)]
#[CoversClass(HelpHooks::class)]
#[CoversClass(MediaTypeHooks::class)]
#[CoversClass(RequirementsHooks::class)]
#[CoversTrait(TranscriptDisplayTrait::class)]
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class ConfigurationFormsTest extends CaptionsBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['field_ui', 'help', 'text'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalLogin($this->drupalCreateUser([
      'administer media',
      'administer media types',
      'administer media fields',
      'administer media display',
      'administer media form display',
      'access help pages',
      'administer site configuration',
      'access site reports',
    ]));
  }

  /**
   * The field settings form fixes the extension and offers the kinds.
   */
  public function testFieldSettings(): void {
    $this->drupalGet('admin/structure/media/manage/video/fields/media.video.field_captions');
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    $session->pageTextContains('WebVTT files (.vtt) only.');
    $session->fieldNotExists('settings[file_extensions]');
    $session->fieldNotExists('field_storage[subform][settings][display_field]');
    $session->pageTextContains('Use private files so that tracks waiting for review cannot be downloaded');

    // The default kind must be allowed.
    $this->submitForm([
      'settings[kinds][captions]' => FALSE,
      'settings[kinds][chapters]' => FALSE,
      'settings[default_kind]' => 'captions',
    ], 'Save');
    $session->pageTextContains('The kind for new uploads must be one of the allowed kinds.');

    $this->submitForm([
      'settings[kinds][captions]' => FALSE,
      'settings[kinds][chapters]' => FALSE,
      'settings[default_kind]' => 'subtitles',
      'settings[reviewed_default]' => FALSE,
    ], 'Save');
    $field = $this->captionFieldConfig();
    $this->assertSame(['subtitles', 'descriptions'], $field->getSetting('kinds'));
    $this->assertSame('subtitles', $field->getSetting('default_kind'));
    $this->assertFalse($field->getSetting('reviewed_default'));
    $this->assertSame('vtt', $field->getSetting('file_extensions'));
  }

  /**
   * The display settings save and summarize.
   */
  public function testDisplaySettings(): void {
    $this->drupalGet('admin/structure/media/manage/video/display/default');
    $session = $this->assertSession();
    $session->pageTextContains('Caption tracks: field_captions');
    $session->pageTextContains('Heading: Transcript (h2)');
    $session->pageTextContains('Can be shown and hidden; starts hidden');

    $this->submitForm([], 'field_media_video_file_settings_edit');
    $session->fieldValueEquals('fields[field_media_video_file][settings_edit_form][settings][caption_field]', 'field_captions');
    $this->submitForm(['fields[field_media_video_file][settings_edit_form][settings][caption_field]' => ''], 'Update');
    $this->submitForm([], 'Save');
    $session->pageTextContains('Caption tracks: none');

    $this->submitForm([], 'field_captions_settings_edit');
    $prefix = 'fields[field_captions][settings_edit_form][settings]';
    $this->submitForm([
      $prefix . '[heading]' => 'Read along',
      $prefix . '[heading_level]' => 'h4',
      $prefix . '[collapsible]' => FALSE,
      $prefix . '[paragraph_gap]' => '0',
      $prefix . '[include_descriptions]' => FALSE,
    ], 'Update');
    $this->submitForm([], 'Save');
    $session->pageTextContains('Heading: Read along (h4)');
    $session->pageTextContains('Always shown');
    $component = \Drupal::service('entity_display.repository')->getViewDisplay('media', 'video')->getComponent('field_captions');
    $this->assertIsArray($component);
    $this->assertSame('h4', $component['settings']['heading_level']);
    $this->assertSame(0.0, $component['settings']['paragraph_gap']);
    $this->assertFalse($component['settings']['include_descriptions']);
  }

  /**
   * The written transcript format has the same settings.
   */
  public function testTextTranscriptSettings(): void {
    FieldStorageConfig::create(['field_name' => 'field_transcript', 'entity_type' => 'media', 'type' => 'text_long'])->save();
    FieldConfig::create([
      'field_name' => 'field_transcript',
      'entity_type' => 'media',
      'bundle' => 'video',
      'label' => 'Transcript',
    ])->save();
    \Drupal::service('entity_display.repository')->getViewDisplay('media', 'video')
      ->setComponent('field_transcript', ['type' => 'captions_transcripts_text_transcript'])
      ->save();
    $this->drupalGet('admin/structure/media/manage/video/display/default');
    $this->submitForm([], 'field_transcript_settings_edit');
    $prefix = 'fields[field_transcript][settings_edit_form][settings]';
    $this->assertSession()->fieldValueEquals($prefix . '[heading]', 'Transcript');
    $this->submitForm([$prefix . '[heading]' => 'Full transcript', $prefix . '[collapsed]' => FALSE], 'Update');
    $this->submitForm([], 'Save');
    $this->assertSession()->pageTextContains('Heading: Full transcript (h2)');
    $this->assertSession()->pageTextContains('Can be shown and hidden; starts shown');
  }

  /**
   * Help and status report explain the module and flag setup gaps.
   */
  public function testHelpAndStatus(): void {
    $this->drupalGet('admin/help/captions_transcripts');
    $session = $this->assertSession();
    $session->pageTextContains('A track is never shown to visitors until someone with the Review caption tracks permission marks it reviewed.');
    $session->linkByHrefExists('admin/reports/captions');

    $this->createMediaType('audio_file', ['id' => 'podcast', 'label' => 'Podcast']);
    $this->drupalGet('admin/reports/status');
    $session->pageTextContains('Media types without a caption field');
    $session->linkByHrefExists('admin/structure/media/manage/podcast/captions');
    $session->pageTextContains('Caption coverage');
  }

  /**
   * A media type is set up from its operations in one confirmation.
   */
  public function testSetup(): void {
    // As the media type form leaves it: the source field shown in a player.
    $type = $this->createMediaType('audio_file', ['id' => 'podcast', 'label' => 'Podcast']);
    $display = \Drupal::service('entity_display.repository')->getViewDisplay('media', 'podcast');
    $type->getSource()->prepareViewDisplay($type, $display);
    $display->save();
    $this->createMediaType('file', ['id' => 'document', 'label' => 'Document']);
    $session = $this->assertSession();

    $this->drupalGet('admin/structure/media');
    $session->linkByHrefExists('admin/structure/media/manage/podcast/captions');
    $session->linkByHrefNotExists('admin/structure/media/manage/document/captions');

    $this->drupalGet('admin/structure/media/manage/podcast/captions');
    $session->pageTextContains('Set up captions and transcripts for Podcast?');
    $session->pageTextContains('Show reviewed caption tracks in the player, keeping its current settings.');
    $this->submitForm([], 'Set up captions');
    $session->addressEquals('admin/structure/media/manage/podcast');
    $session->pageTextContains('Added the Captions and transcripts field.');
    $session->pageTextContains('The player now shows the caption tracks.');
    $session->pageTextContains('Added a transcript below the media.');

    $this->drupalGet('media/add/podcast');
    $session->fieldExists('files[field_media_caption_tracks_0][]');

    $this->drupalGet('admin/structure/media/manage/podcast/captions');
    $this->submitForm([], 'Set up captions');
    $session->pageTextContains('Podcast was already set up for captions.');

    // Only for video and audio, and only for media type administrators.
    $this->drupalGet('admin/structure/media/manage/document/captions');
    $session->statusCodeEquals(403);
    $this->drupalLogin($this->drupalCreateUser(['administer media', 'administer media fields']));
    $this->drupalGet('admin/structure/media/manage/podcast/captions');
    $session->statusCodeEquals(403);
    // Changing fields and displays takes the permissions of those screens too.
    $this->drupalLogin($this->drupalCreateUser(['administer media', 'administer media types']));
    $this->drupalGet('admin/structure/media/manage/podcast/captions');
    $session->statusCodeEquals(403);
    $this->drupalGet('admin/structure/media');
    $session->linkByHrefNotExists('admin/structure/media/manage/podcast/captions');
  }

}
