<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Functional;

use Drupal\captions_transcripts\Form\CaptionReviewForm;
use Drupal\captions_transcripts\Form\CaptionTrackEditForm;
use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItemList;
use Drupal\content_moderation\Plugin\WorkflowType\ContentModerationInterface;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the review screens on media with a pending draft.
 *
 * Under content moderation an editor's changes wait in a revision newer
 * than the published one. Reviewing captions must work on that draft, as
 * core's edit form does, and never replace it with a copy of the published
 * revision.
 */
#[CoversClass(CaptionReviewForm::class)]
#[CoversClass(CaptionTrackEditForm::class)]
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class ModerationTest extends CaptionsBrowserTestBase {

  use ContentModerationTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['content_moderation', 'workflows'];

  /**
   * The published track.
   */
  private FileInterface $published;

  /**
   * The track added in the pending draft.
   */
  private FileInterface $pending;

  /**
   * The media item, with a published revision and a pending draft.
   */
  private MediaInterface $media;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $workflow = $this->createEditorialWorkflow();
    $moderation = $workflow->getTypePlugin();
    $this->assertInstanceOf(ContentModerationInterface::class, $moderation);
    $moderation->addEntityTypeAndBundle('media', 'video');
    $workflow->save();
    // So the media edit form loads the latest revision, as on a site.
    \Drupal::service('router.builder')->rebuild();

    $this->published = $this->createVttFile(static::captionsVtt(), 'acme-en.vtt', 'private');
    $this->pending = $this->createVttFile(static::captionsVtt(), 'acme-fr.vtt', 'private');
    $this->media = $this->createCaptionedMedia($this->videoType, [static::track($this->published)], ['moderation_state' => 'published']);

    // An editor's pending changes: a new name and a French draft track.
    $draft = $this->loadMedia($this->media->id());
    $draft->setName('Acme rocket tour, second cut');
    $draft->get('field_captions')->appendItem(static::track($this->pending, 'captions', 'fr', FALSE));
    $draft->set('moderation_state', 'draft');
    $draft->setNewRevision(TRUE);
    $draft->save();
    $this->assertSame('Acme rocket tour', $this->loadMedia($this->media->id())->getName());

    $this->drupalLogin($this->drupalCreateUser([
      'view media',
      'view any unpublished content',
      'view all media revisions',
      // Content moderation allows editing only with a transition to use.
      'use editorial transition create_new_draft',
      'update any media',
      'review caption tracks',
      'access content',
    ]));
  }

  /**
   * Gets the latest revision of the media item.
   */
  private function latest(): MediaInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('media');
    $storage->resetCache();
    $latest_id = $storage->getLatestRevisionId((string) $this->media->id());
    $this->assertNotNull($latest_id);
    $latest = $storage->loadRevision($latest_id);
    $this->assertInstanceOf(MediaInterface::class, $latest);
    return $latest;
  }

  /**
   * Gets whether the track holding a file is reviewed, or NULL if none does.
   */
  private function reviewedState(MediaInterface $media, FileInterface $file): ?bool {
    $items = $media->get('field_captions');
    $this->assertInstanceOf(CaptionTrackItemList::class, $items);
    return $items->findByFileId((int) $file->id())?->isReviewed();
  }

  /**
   * Asserts that the editor's pending draft is still the latest revision.
   */
  private function assertDraftKept(): void {
    $latest = $this->latest();
    $this->assertFalse($latest->isDefaultRevision());
    $this->assertSame('Acme rocket tour, second cut', $latest->getName());
    $this->assertNotNull($this->reviewedState($latest, $this->pending));
    // The published revision is untouched until the draft is published.
    $published = $this->loadMedia($this->media->id());
    $this->assertSame('Acme rocket tour', $published->getName());
    $this->assertTrue($this->firstTrack($published)->isReviewed());
  }

  /**
   * The Captions tab lists the draft's tracks, and reviewing keeps the draft.
   */
  public function testReviewingKeepsDraft(): void {
    $this->drupalGet('media/' . $this->media->id() . '/captions');
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    // The track added in the draft is there to review.
    $session->pageTextContains('French captions');
    $session->buttonExists('toggle-field_captions-' . $this->pending->id());

    $this->submitForm([], 'toggle-field_captions-' . $this->published->id());
    $this->assertDraftKept();
    $this->assertFalse($this->reviewedState($this->latest(), $this->published));
    $session->pageTextContains('Visitors keep the published version until that draft is published.');

    $this->submitForm([], 'toggle-field_captions-' . $this->pending->id());
    $this->assertDraftKept();
    $this->assertTrue($this->reviewedState($this->latest(), $this->pending));
  }

  /**
   * An editor can save a draft whose tracks a reviewer approved in it.
   *
   * What was reviewed is judged against the revision being edited, not the
   * published one, which does not have the draft's tracks.
   */
  public function testEditorSavesReviewedDraft(): void {
    $this->drupalGet('media/' . $this->media->id() . '/captions');
    $this->submitForm([], 'toggle-field_captions-' . $this->pending->id());
    $this->assertTrue($this->reviewedState($this->latest(), $this->pending));

    $this->drupalLogin($this->drupalCreateUser([
      'view media',
      'view any unpublished content',
      'view all media revisions',
      'use editorial transition create_new_draft',
      'update any media',
      'access content',
    ]));
    $this->drupalGet('media/' . $this->media->id() . '/edit');
    $this->assertSession()->fieldValueEquals('name[0][value]', 'Acme rocket tour, second cut');
    $this->submitForm(['name[0][value]' => 'Acme rocket tour, third cut'], 'Save');
    $session = $this->assertSession();
    $session->pageTextNotContains('You do not have permission to mark caption tracks as reviewed.');
    $session->pageTextContains('has been updated.');
    $latest = $this->latest();
    $this->assertSame('Acme rocket tour, third cut', $latest->getName());
    $this->assertTrue($this->reviewedState($latest, $this->pending));
  }

  /**
   * Editing cues of a published track keeps the draft too.
   */
  public function testEditingKeepsDraft(): void {
    $this->drupalGet('media/' . $this->media->id() . '/captions/field_captions/' . $this->published->id());
    $this->submitForm(['webvtt' => "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nFixed by a person.\n"], 'Save');
    $this->assertDraftKept();
    $this->assertSession()->pageTextContains('Visitors keep the published version until that draft is published.');
    $edited = $this->firstTrack($this->latest());
    $this->assertNotSame((string) $this->published->id(), (string) $edited->target_id);
  }

}
