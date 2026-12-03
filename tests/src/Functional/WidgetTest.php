<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Functional;

use Drupal\captions_transcripts\Plugin\Field\FieldWidget\CaptionTrackWidget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests uploading caption tracks through the media form, without JavaScript.
 */
#[CoversClass(CaptionTrackWidget::class)]
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class WidgetTest extends CaptionsBrowserTestBase {

  /**
   * Writes a temporary file to upload.
   */
  private function localFile(string $contents, string $name): string {
    $path = $this->tempFilesDirectory . '/' . $name;
    file_put_contents($path, $contents);
    return $path;
  }

  /**
   * Uploads a file into the next empty caption slot.
   */
  private function upload(string $path, int $delta = 0): void {
    $this->submitForm(['files[field_captions_' . $delta . '][]' => $path], 'field_captions_' . $delta . '_upload_button');
  }

  /**
   * A reviewer uploads a track, sets it up, and it is saved reviewed.
   */
  public function testReviewerUpload(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'create video media',
      'update any media',
      'view media',
      'access content',
      'review caption tracks',
    ]));
    $this->drupalGet('media/add/video');
    $video = $this->localFile('acme video bytes', 'acme.mp4');
    $this->submitForm(['files[field_media_video_file_0]' => $video], 'field_media_video_file_0_upload_button');
    $this->upload($this->localFile(static::captionsVtt(), 'acme-en.vtt'));

    $session = $this->assertSession();
    $session->fieldExists('field_captions[0][kind]');
    $session->fieldValueEquals('field_captions[0][kind]', 'captions');
    // New tracks start in the media item's language.
    $session->fieldValueEquals('field_captions[0][srclang]', 'en');
    $session->checkboxChecked('field_captions[0][reviewed]');
    $session->elementAttributeContains('css', 'input[name="files[field_captions_1][]"]', 'accept', '.vtt');

    $this->submitForm([
      'name[0][value]' => 'Acme rocket tour',
      'field_captions[0][kind]' => 'subtitles',
      'field_captions[0][srclang]' => 'fr-CA',
      'field_captions[0][label]' => 'Français (Canada)',
      'field_captions[0][is_default]' => TRUE,
    ], 'Save');
    $session->pageTextContains('Acme rocket tour has been created.');

    $media = $this->loadMedia(1);
    $item = $this->firstTrack($media);
    $this->assertSame('subtitles', $item->get('kind')->getValue());
    $this->assertSame('fr-CA', $item->get('srclang')->getValue());
    $this->assertSame('Français (Canada)', $item->get('label')->getValue());
    $this->assertTrue((bool) $item->get('is_default')->getValue());
    $this->assertTrue($item->isReviewed());
    $this->assertStringStartsWith('private://captions/', (string) $item->entity?->getFileUri());
  }

  /**
   * An editor without the permission adds drafts only.
   */
  public function testEditorUpload(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'create video media',
      'update any media',
      'view media',
      'access content',
    ]));
    $this->drupalGet('media/add/video');
    $this->submitForm(['files[field_media_video_file_0]' => $this->localFile('acme video bytes', 'acme.mp4')], 'field_media_video_file_0_upload_button');
    $this->upload($this->localFile(static::captionsVtt(), 'acme-en.vtt'));
    $this->assertSession()->fieldNotExists('field_captions[0][reviewed]');
    $this->assertSession()->pageTextContains('Not reviewed. Visitors will not get this track until someone with permission reviews it.');
    $this->submitForm(['name[0][value]' => 'Acme draft'], 'Save');
    $this->assertFalse($this->firstTrack($this->loadMedia(1))->isReviewed());
  }

  /**
   * An editor who replaces a reviewed track's file gets a draft.
   *
   * The new file is a new, unreviewed upload. The editor cannot see the
   * Reviewed checkbox, so the form must not ask them to untick it, and the old
   * reviewed state must not carry over to the new file.
   */
  public function testEditorReplacesReviewedTrack(): void {
    $old = $this->createVttFile(static::captionsVtt(), 'old.vtt', 'private');
    $media = $this->createCaptionedMedia($this->videoType, [static::track($old, 'captions', 'en', TRUE)]);
    $this->assertTrue($this->firstTrack($media)->isReviewed());

    $this->drupalLogin($this->drupalCreateUser([
      'update any media',
      'view media',
      'access content',
    ]));
    $this->drupalGet('media/' . $media->id() . '/edit');
    $session = $this->assertSession();
    $session->fieldNotExists('field_captions[0][reviewed]');
    $this->submitForm([], 'field_captions_0_remove_button');
    $this->upload($this->localFile(static::captionsVtt(), 'new-en.vtt'));
    $this->submitForm([], 'Save');
    $session->pageTextNotContains('You do not have permission to mark caption tracks as reviewed.');
    $session->pageTextContains('has been updated.');

    $saved = $this->loadMedia((int) $media->id());
    $track = $this->firstTrack($saved);
    $this->assertSame('new-en.vtt', $track->entity?->getFilename());
    $this->assertFalse($track->isReviewed(), 'The replacement file starts as a draft.');
  }

  /**
   * An editor who changes a reviewed track's language sends it for review.
   *
   * The reviewer approved English captions; the same file offered as
   * Spanish subtitles is not what they approved. A new label is fine.
   */
  public function testEditorChangesReviewedTrack(): void {
    $file = $this->createVttFile(static::captionsVtt(), 'acme-en.vtt', 'private');
    $media = $this->createCaptionedMedia($this->videoType, [static::track($file, 'captions', 'en', TRUE)]);
    $this->drupalLogin($this->drupalCreateUser([
      'update any media',
      'view media',
      'access content',
    ]));

    $this->drupalGet('media/' . $media->id() . '/edit');
    $session = $this->assertSession();
    $session->pageTextContains('Changing its kind or language sends it back for review.');
    $this->submitForm(['field_captions[0][label]' => 'English (Acme)'], 'Save');
    $session->pageTextContains('has been updated.');
    $this->assertTrue($this->firstTrack($this->loadMedia($media->id()))->isReviewed());

    $this->drupalGet('media/' . $media->id() . '/edit');
    $this->submitForm([
      'field_captions[0][kind]' => 'subtitles',
      'field_captions[0][srclang]' => 'es',
    ], 'Save');
    $session->pageTextNotContains('You do not have permission to mark caption tracks as reviewed.');
    $session->pageTextContains('has been updated.');
    $track = $this->firstTrack($this->loadMedia($media->id()));
    $this->assertSame('es', $track->get('srclang')->getValue());
    $this->assertFalse($track->isReviewed());
  }

  /**
   * Broken files are refused with the lines to fix; warnings are listed.
   */
  public function testValidationMessages(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'create video media',
      'update any media',
      'view media',
      'access content',
      'review caption tracks',
    ]));
    $this->drupalGet('media/add/video');
    $this->upload($this->localFile("WEBVTT\n\n00:00:01,000 --> 00:00:02,000\nComma\n\n00:00:05.000 --> 00:00:03.000\nBackwards\n", 'broken.vtt'));
    $session = $this->assertSession();
    $session->pageTextContains('The specified file broken.vtt could not be uploaded.');
    $session->pageTextContains('Line 3: 00:00:01,000 --> 00:00:02,000 uses a comma before the milliseconds.');
    $session->pageTextContains('Line 6: the cue ends at 00:00:03.000, which is not after its start at 00:00:05.000, so it never shows.');
    $session->fieldNotExists('field_captions[0][kind]');

    // Other extensions are refused by name, whatever their contents.
    $this->upload($this->localFile(static::captionsVtt(), 'captions.srt'));
    $session->pageTextContains('Only files with the following extensions are allowed: vtt.');

    // Warnings do not block the upload, but are shown.
    $this->upload($this->localFile("WEBVTT\nKind: captions\n\n00:00.000 --> 00:01.000\n<font>Old</font>\n", 'warnings.vtt'));
    $session->fieldExists('field_captions[0][kind]');
    $session->pageTextContains('2 warnings');
    $session->pageTextContains('Line 2: browsers ignore text directly under the WEBVTT line.');

    // A missing language is caught on save, at the field.
    $this->submitForm([
      'name[0][value]' => 'Acme',
      'files[field_media_video_file_0]' => $this->localFile('acme video bytes', 'acme.mp4'),
      'field_captions[0][srclang]' => 'not a tag',
    ], 'Save');
    $session->pageTextContains('not a tag is not a valid language tag.');
  }

}
