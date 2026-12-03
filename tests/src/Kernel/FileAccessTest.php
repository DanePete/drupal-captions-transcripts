<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Kernel;

use Drupal\captions_transcripts\CaptionTrackLocator;
use Drupal\captions_transcripts\Hook\FileHooks;
use Drupal\Core\Access\AccessResult;
use Drupal\file\Entity\File;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that draft caption files are only for reviewers.
 */
#[CoversClass(CaptionTrackLocator::class)]
#[CoversClass(FileHooks::class)]
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class FileAccessTest extends CaptionsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    // Before the container is built, so the private stream wrapper exists.
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
  }

  /**
   * Draft files are refused to viewers and editors, allowed to reviewers.
   */
  public function testDraftAccess(): void {
    $draft = $this->createVttFile(static::captionsVtt(), 'draft.vtt', 'private');
    $reviewed = $this->createVttFile(static::captionsVtt(), 'reviewed.vtt', 'private');
    $media = $this->createCaptionedMedia($this->videoType, [
      static::track($draft, 'captions', 'en', FALSE),
      static::track($reviewed, 'captions', 'fr', TRUE),
    ]);
    $this->assertTrue($media->isPublished());

    $viewer = $this->createUser(['access content', 'view media']);
    $editor = $this->createUser(['access content', 'view media', 'update any media']);
    $reviewer_without_edit = $this->createUser(['access content', 'view media', 'review caption tracks']);
    $reviewer = $this->createUser(['access content', 'view media', 'update any media', 'review caption tracks']);

    foreach (['view', 'download'] as $operation) {
      $this->assertFalse($draft->access($operation, $viewer), "$operation by a viewer");
      $this->assertFalse($draft->access($operation, $editor), "$operation by an editor without the review permission");
      $this->assertFalse($draft->access($operation, $reviewer_without_edit), "$operation by a reviewer who cannot edit the media");
      $this->assertTrue($draft->access($operation, $reviewer), "$operation by a reviewer");
      // Reviewed tracks follow the file module's rules: viewers of the
      // media may download them.
      $this->assertTrue($reviewed->access($operation, $viewer), "$operation of a reviewed track by a viewer");
    }

    // The refusal depends on the media, so it changes when the media does.
    $result = $draft->access('download', $viewer, TRUE);
    $this->assertInstanceOf(AccessResult::class, $result);
    $this->assertTrue($result->isForbidden());
    $this->assertContains('media:' . $media->id(), $result->getCacheTags());

    // Once reviewed, the file is available.
    $this->firstTrack($media)->set('reviewed', TRUE);
    $media->save();
    \Drupal::service('entity_type.manager')->getAccessControlHandler('file')->resetCache();
    $reloaded = File::load($draft->id());
    $this->assertNotNull($reloaded);
    $this->assertTrue($reloaded->access('download', $viewer));
  }

  /**
   * A draft that exists only in a forward revision is only for reviewers.
   *
   * Since Drupal 11.4 core finds files referenced by revisions other than the
   * default one and lets anyone who may view that revision download them, so
   * the review gate has to look at those revisions too.
   */
  public function testDraftInForwardRevision(): void {
    $reviewed = $this->createVttFile(static::captionsVtt(), 'reviewed.vtt', 'private');
    $pending = $this->createVttFile(static::captionsVtt(), 'pending.vtt', 'private');
    $media = $this->createCaptionedMedia($this->videoType, [static::track($reviewed)]);
    $storage = \Drupal::service('entity_type.manager')->getStorage('media');
    $forward = $storage->createRevision($media, FALSE);
    $forward->get('field_captions')->appendItem(static::track($pending, 'captions', 'fr', FALSE));
    $forward->save();
    $this->assertFalse($this->loadMedia($media->id())->get('field_captions')->count() > 1, 'The default revision is unchanged.');

    $viewer = $this->createUser(['access content', 'view media']);
    $editor = $this->createUser(['access content', 'view media', 'update any media']);
    $revision_viewer = $this->createUser(['access content', 'view media', 'view all media revisions']);
    // Reviewers are left to core, which wants the revision permission here.
    $reviewer = $this->createUser([
      'access content',
      'view media',
      'view all media revisions',
      'update any media',
      'review caption tracks',
    ]);
    foreach (['view', 'download'] as $operation) {
      $this->assertFalse($pending->access($operation, $viewer), "$operation by a viewer");
      $this->assertFalse($pending->access($operation, $editor), "$operation by an editor");
      $this->assertFalse($pending->access($operation, $revision_viewer), "$operation by someone who may view revisions");
      $this->assertTrue($pending->access($operation, $reviewer), "$operation by a reviewer");
    }
  }

  /**
   * A draft removed from the media stays private in the revisions keeping it.
   *
   * A rejected draft, or the first version of one whose cues were edited,
   * is kept by the earlier revision that held it.
   */
  public function testDraftInEarlierRevision(): void {
    $draft = $this->createVttFile(static::captionsVtt(), 'rejected.vtt', 'private');
    $media = $this->createCaptionedMedia($this->videoType, [static::track($draft, reviewed: FALSE)]);
    $media->get('field_captions')->setValue([]);
    $media->setNewRevision(TRUE);
    $media->save();
    $this->assertTrue($this->loadMedia($media->id())->get('field_captions')->isEmpty());

    $revision_viewer = $this->createUser(['access content', 'view media', 'view all media revisions']);
    $reviewer = $this->createUser([
      'access content',
      'view media',
      'view all media revisions',
      'update any media',
      'review caption tracks',
    ]);
    foreach (['view', 'download'] as $operation) {
      $this->assertFalse($draft->access($operation, $revision_viewer), "$operation by someone who may view revisions");
      $this->assertTrue($draft->access($operation, $reviewer), "$operation by a reviewer");
    }

    // A track that was reviewed in that revision follows core's rules.
    $reviewed = $this->createVttFile(static::captionsVtt(), 'retired.vtt', 'private');
    $other = $this->createCaptionedMedia($this->videoType, [static::track($reviewed)]);
    $other->get('field_captions')->setValue([]);
    $other->setNewRevision(TRUE);
    $other->save();
    $this->assertTrue($reviewed->access('download', $revision_viewer));
  }

  /**
   * The private file download hook refuses drafts too.
   */
  public function testFileDownloadHook(): void {
    $draft = $this->createVttFile(static::captionsVtt(), 'draft.vtt', 'private');
    $this->createCaptionedMedia($this->videoType, [static::track($draft, reviewed: FALSE)]);
    $this->setCurrentUser($this->createUser(['access content', 'view media']));
    $headers = \Drupal::service('module_handler')->invokeAll('file_download', [$draft->getFileUri()]);
    $this->assertContains(-1, $headers);
  }

  /**
   * Other files are left alone, without even a lookup.
   */
  public function testOtherFiles(): void {
    $image = \Drupal::service('file.repository')->writeData('not really a png', 'public://acme.png');
    $viewer = $this->createUser(['access content']);
    $result = \Drupal::service(CaptionTrackLocator::class)->fileAccess($image, 'view', $viewer);
    $this->assertInstanceOf(AccessResult::class, $result);
    $this->assertTrue($result->isNeutral());
    $this->assertSame([], $result->getCacheTags());

    // A WebVTT file that no caption field holds is not this module's concern.
    $loose = $this->createVttFile(static::captionsVtt(), 'loose.vtt');
    $this->assertTrue(\Drupal::service(CaptionTrackLocator::class)->fileAccess($loose, 'download', $viewer)->isNeutral());
    // Update and delete are never touched.
    $this->assertTrue(\Drupal::service(CaptionTrackLocator::class)->fileAccess($loose, 'delete', $viewer)->isNeutral());
  }

  /**
   * Caption files are always stored as text/vtt.
   */
  public function testMimeType(): void {
    $file = File::create([
      'uri' => 'public://captions/odd.vtt',
      'filename' => 'odd.vtt',
      'filemime' => 'application/octet-stream',
    ]);
    $file->save();
    $this->assertSame('text/vtt', File::load($file->id())?->getMimeType());
  }

}
