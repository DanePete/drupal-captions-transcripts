<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Functional;

use Drupal\captions_transcripts\Access\ReviewAccessCheck;
use Drupal\captions_transcripts\Form\CaptionReviewForm;
use Drupal\captions_transcripts\Form\CaptionTrackEditForm;
use Drupal\file\FileInterface;
use Drupal\media\Entity\Media;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the caption review screen and the cue editor.
 */
#[CoversClass(CaptionReviewForm::class)]
#[CoversClass(CaptionTrackEditForm::class)]
#[CoversClass(ReviewAccessCheck::class)]
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class ReviewTest extends CaptionsBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['block'];

  /**
   * Who may open the review screen and the cue editor.
   */
  public function testAccess(): void {
    $file = $this->createVttFile(static::captionsVtt(), 'draft.vtt', 'private');
    $media = $this->createCaptionedMedia($this->videoType, [static::track($file, reviewed: FALSE)]);
    $other = $this->createVttFile(static::captionsVtt(), 'other.vtt', 'private');
    $image_type = $this->createMediaType('image', ['id' => 'picture', 'label' => 'Picture']);
    $image_file = \Drupal::service('file.repository')->writeData((string) file_get_contents(\Drupal::root() . '/core/misc/druplicon.png'), 'public://acme.png');
    $image = Media::create([
      'bundle' => $image_type->id(),
      'name' => 'Acme logo',
      'field_media_image' => ['target_id' => $image_file->id(), 'alt' => 'Acme logo'],
    ]);
    $image->save();

    $review = 'media/' . $media->id() . '/captions';
    $edit = $review . '/field_captions/' . $file->id();

    $this->drupalGet($review);
    $this->assertSession()->statusCodeEquals(403);
    foreach ([
      ['view media', 'access content'],
      ['view media', 'update any media'],
      ['view media', 'review caption tracks'],
    ] as $permissions) {
      $this->drupalLogin($this->drupalCreateUser($permissions));
      $this->drupalGet($review);
      $this->assertSession()->statusCodeEquals(403);
      $this->drupalGet($edit);
      $this->assertSession()->statusCodeEquals(403);
    }

    $this->drupalPlaceBlock('local_tasks_block');
    $this->drupalLogin($this->drupalCreateUser(['view media', 'update any media', 'review caption tracks']));
    $this->drupalGet('media/' . $media->id() . '/edit');
    $this->assertSession()->linkByHrefExists($review);
    $this->drupalGet($review);
    $this->assertSession()->statusCodeEquals(200);
    $this->drupalGet($edit);
    $this->assertSession()->statusCodeEquals(200);
    // A file that is not a track of this media.
    $this->drupalGet($review . '/field_captions/' . $other->id());
    $this->assertSession()->statusCodeEquals(403);
    // A media type without captions has no review screen.
    $this->drupalGet('media/' . $image->id() . '/captions');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Reviewers see drafts in the preview and approve them.
   */
  public function testReviewing(): void {
    $draft = $this->createVttFile(static::captionsVtt(), 'draft.vtt', 'private');
    $broken = $this->createVttFile("WEBVTT\n\n00:00.000 --> 00:01.000\nOk\n", 'later.vtt', 'private');
    $media = $this->createCaptionedMedia($this->videoType, [
      static::track($draft, 'captions', 'en', FALSE),
      static::track($broken, 'subtitles', 'fr', FALSE, 'Français'),
    ]);
    // Break the second file after it was accepted.
    file_put_contents((string) $broken->getFileUri(), "WEBVTT\n\n00:00:01,000 --> 00:00:02,000\nComma\n");
    \Drupal::service('cache_tags.invalidator')->invalidateTags($broken->getCacheTags());

    $this->drupalLogin($this->drupalCreateUser([
      'view media',
      'update any media',
      'review caption tracks',
      'access content',
    ]));
    $this->drupalGet('media/' . $media->id() . '/captions');
    $session = $this->assertSession();
    $session->pageTextContains('Captions for Acme rocket tour');
    // The preview player carries the drafts; the public page does not.
    $session->elementsCount('css', 'video track', 2);
    $session->elementAttributeContains('css', 'video track[srclang="en"]', 'label', 'English captions');
    $session->pageTextContains('4 cues, 0:00 to 0:12');
    $session->pageTextContains('Waiting for review: hidden from visitors');
    $session->pageTextContains('Errors: 2. Warnings: 0.');
    $session->pageTextContains('Fix the errors before marking this track reviewed.');
    $session->elementAttributeExists('css', 'input[name="toggle-field_captions-' . $broken->id() . '"]', 'disabled');
    $session->elementAttributeContains('css', 'input[name="toggle-field_captions-' . $draft->id() . '"]', 'aria-label', 'Mark as reviewed: English captions');

    $this->submitForm([], 'toggle-field_captions-' . $draft->id());
    $session->pageTextContains('English captions is now available to visitors.');
    $session->pageTextContains('Reviewed: shown to visitors');
    $media = $this->loadMedia($media->id());
    $this->assertTrue($this->firstTrack($media)->isReviewed());

    $this->submitForm([], 'toggle-field_captions-' . $draft->id());
    $session->pageTextContains('English captions is hidden from visitors until it is reviewed again.');
    $this->assertFalse($this->firstTrack($this->loadMedia($media->id()))->isReviewed());

    // An empty media item says how to start.
    $empty = $this->createCaptionedMedia($this->videoType, []);
    $this->drupalGet('media/' . $empty->id() . '/captions');
    $session->pageTextContains('This media item has no caption tracks yet.');
    $session->pageTextNotContains('Preview with all tracks');
  }

  /**
   * Cues are fixed in the editor; saving keeps the old file in history.
   */
  public function testEditingCues(): void {
    $draft = $this->createVttFile(static::captionsVtt(), 'acme-en.vtt', 'private');
    $media = $this->createCaptionedMedia($this->videoType, [static::track($draft, reviewed: FALSE)]);
    $this->drupalLogin($this->drupalCreateUser([
      'view media',
      'update any media',
      'review caption tracks',
      'access content',
    ]));
    $this->drupalGet('media/' . $media->id() . '/captions/field_captions/' . $draft->id());
    $session = $this->assertSession();
    $session->pageTextContains('Edit cues: English captions');
    $session->fieldValueEquals('webvtt', static::captionsVtt());
    $session->elementAttributeContains('css', 'textarea[name="webvtt"]', 'lang', 'en');

    // Errors are refused, line by line.
    $this->submitForm(['webvtt' => "WEBVTT\r\n\r\n00:00:01,000 --> 00:00:02,000\r\nComma\r\n\r\nStray\r\n"], 'Save');
    $session->pageTextContains('Line 3: 00:00:01,000 --> 00:00:02,000 uses a comma before the milliseconds.');
    $session->pageTextContains('Line 6: Stray is not part of any cue');

    $fixed = "WEBVTT\r\n\r\n00:00:01.000 --> 00:00:02.000\r\nFixed by a person.\r\n";
    $this->submitForm(['webvtt' => $fixed], 'Save');
    $session->addressEquals('media/' . $media->id() . '/captions');
    $session->pageTextContains('Saved English captions. It stays hidden from visitors until it is reviewed.');
    $media = $this->loadMedia($media->id());
    $item = $this->firstTrack($media);
    $this->assertNotSame((string) $draft->id(), (string) $item->target_id);
    $new_file = $item->entity;
    $this->assertInstanceOf(FileInterface::class, $new_file);
    $this->assertSame("WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nFixed by a person.\n", file_get_contents((string) $new_file->getFileUri()));
    $this->assertSame('text/vtt', $new_file->getMimeType());
    $this->assertFalse($item->isReviewed());
    // The old file is kept.
    $this->assertFileExists((string) $draft->getFileUri());

    $this->drupalGet('media/' . $media->id() . '/captions/field_captions/' . $item->target_id);
    $this->submitForm([], 'Save and mark reviewed');
    $session->pageTextContains('It is available to visitors.');
    $this->assertTrue($this->firstTrack($this->loadMedia($media->id()))->isReviewed());

    // Saving a reviewed track keeps it live, and says so.
    $item = $this->firstTrack($this->loadMedia($media->id()));
    $this->drupalGet('media/' . $media->id() . '/captions/field_captions/' . $item->target_id);
    $session->pageTextContains('This track is reviewed, so visitors can see it.');
    $session->buttonNotExists('Save and mark reviewed');
    $this->submitForm([], 'Save');
    $session->pageTextContains('It was already reviewed, so visitors see your changes now.');
    $this->assertTrue($this->firstTrack($this->loadMedia($media->id()))->isReviewed());

    // And it can go back to waiting for review in the same step.
    $item = $this->firstTrack($this->loadMedia($media->id()));
    $this->drupalGet('media/' . $media->id() . '/captions/field_captions/' . $item->target_id);
    $this->submitForm([], 'Save and mark as waiting for review');
    $session->pageTextContains('It stays hidden from visitors until it is reviewed.');
    $this->assertFalse($this->firstTrack($this->loadMedia($media->id()))->isReviewed());
  }

}
