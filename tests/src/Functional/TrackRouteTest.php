<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Functional;

use Drupal\captions_transcripts\Access\TrackAccessCheck;
use Drupal\captions_transcripts\Controller\TrackController;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the route that serves tracks to players.
 */
#[CoversClass(TrackController::class)]
#[CoversClass(TrackAccessCheck::class)]
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class TrackRouteTest extends CaptionsBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['page_cache'];

  /**
   * Gets a track's address.
   *
   * @param \Drupal\media\MediaInterface $media
   *   The media item.
   * @param \Drupal\file\FileInterface $file
   *   The track file.
   * @param string $field
   *   The caption field.
   * @param array<string, mixed> $query
   *   Query string values.
   */
  private function trackUrl(MediaInterface $media, FileInterface $file, string $field = 'field_captions', array $query = []): Url {
    return Url::fromRoute('captions_transcripts.track', [
      'entity_type' => 'media',
      'entity' => $media->id(),
      'field_name' => $field,
      'file' => $file->id(),
    ], ['query' => $query]);
  }

  /**
   * Reviewed tracks are served as WebVTT to anyone who may see the media.
   */
  public function testReviewedTrack(): void {
    $this->grantAnonymous(['view media', 'access content']);
    $file = $this->createVttFile(static::captionsVtt(), 'acme-tour.vtt', 'private');
    $media = $this->createCaptionedMedia($this->videoType, [static::track($file)]);

    $this->drupalGet($this->trackUrl($media, $file));
    $this->assertSession()->statusCodeEquals(200);
    // The browser driver trims the final newline from what it reports.
    $this->assertSame(rtrim(static::captionsVtt()), rtrim($this->getSession()->getPage()->getContent()));
    $this->assertSession()->responseHeaderEquals('Content-Type', 'text/vtt; charset=utf-8');
    $this->assertSession()->responseHeaderEquals('X-Content-Type-Options', 'nosniff');
    $this->assertSession()->responseHeaderEquals('Content-Security-Policy', "default-src 'none'; sandbox");
    $this->assertSession()->responseHeaderEquals('Content-Disposition', 'inline; filename=acme-tour.vtt');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'MISS');
    $this->assertSession()->responseHeaderContains('X-Drupal-Cache-Tags', 'media:' . $media->id());
    $this->assertSession()->responseHeaderContains('X-Drupal-Cache-Tags', 'file:' . $file->id());

    // Cached for anonymous visitors, like the page around it.
    $this->drupalGet($this->trackUrl($media, $file));
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'HIT');

    $this->drupalGet($this->trackUrl($media, $file, query: ['download' => 1]));
    $this->assertSession()->responseHeaderEquals('Content-Disposition', 'attachment; filename=acme-tour.vtt');

    // Taking the track back for review takes it off the site at once.
    $this->firstTrack($media)->set('reviewed', FALSE);
    $media->save();
    $this->drupalGet($this->trackUrl($media, $file));
    $this->assertSession()->statusCodeEquals(403);

    // So does unpublishing the media.
    $this->firstTrack($media)->set('reviewed', TRUE);
    $media->setUnpublished()->save();
    $this->drupalGet($this->trackUrl($media, $file));
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * A reviewed track stays private when its field is hidden from the visitor.
   */
  public function testFieldAccess(): void {
    $this->grantAnonymous(['view media', 'access content']);
    \Drupal::state()->set('captions_transcripts_test.deny_field', 'field_captions');
    \Drupal::service('module_installer')->install(['captions_transcripts_test']);
    $file = $this->createVttFile(static::captionsVtt(), 'acme-tour.vtt', 'private');
    $media = $this->createCaptionedMedia($this->videoType, [static::track($file)]);

    // The page leaves the track out...
    $this->drupalGet($media->toUrl());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementNotExists('css', 'track');
    // ...and its address does not serve it either.
    $this->drupalGet($this->trackUrl($media, $file));
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * The media page is cached for anonymous visitors and updated on review.
   */
  public function testPageCache(): void {
    $this->grantAnonymous(['view media', 'access content']);
    $file = $this->createVttFile(static::captionsVtt(), 'acme-tour.vtt', 'private');
    $media = $this->createCaptionedMedia($this->videoType, [static::track($file, reviewed: FALSE)]);

    $this->drupalGet($media->toUrl());
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'MISS');
    $this->assertSession()->elementNotExists('css', 'video track');
    $this->assertSession()->pageTextNotContains('Welcome to the Acme');
    // A draft adds nothing to the page, so only the media item's tag matters:
    // reviewing saves the media item.
    $this->assertSession()->responseHeaderContains('X-Drupal-Cache-Tags', 'media:' . $media->id());
    $this->drupalGet($media->toUrl());
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'HIT');

    // Reviewing the track reaches the cached page at once.
    $media = $this->loadMedia($media->id());
    $this->firstTrack($media)->set('reviewed', TRUE);
    $media->save();
    $this->drupalGet($media->toUrl());
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'MISS');
    $this->assertSession()->elementsCount('css', 'video track', 1);
    $this->assertSession()->pageTextContains('Welcome to the Acme Rocket tour & demo.');
    // Now the page shows the file's cues, so it depends on the file too.
    $this->assertSession()->responseHeaderContains('X-Drupal-Cache-Tags', 'file:' . $file->id());
  }

  /**
   * Drafts are for reviewers who may edit the media, nobody else.
   */
  public function testDraftTrack(): void {
    $file = $this->createVttFile(static::captionsVtt(), 'draft.vtt', 'private');
    $media = $this->createCaptionedMedia($this->videoType, [static::track($file, reviewed: FALSE)]);
    $accounts = [
      'anonymous' => [NULL, 403],
      'viewer' => [$this->drupalCreateUser(['view media', 'access content']), 403],
      'editor' => [$this->drupalCreateUser(['view media', 'access content', 'update any media']), 403],
      'reviewer without edit' => [
        $this->drupalCreateUser(['view media', 'access content', 'review caption tracks']),
        403,
      ],
      'reviewer' => [
        $this->drupalCreateUser(['view media', 'access content', 'update any media', 'review caption tracks']),
        200,
      ],
    ];
    foreach ($accounts as [$account, $status]) {
      if ($account === NULL) {
        if ($this->loggedInUser) {
          $this->drupalLogout();
        }
      }
      else {
        $this->drupalLogin($account);
      }
      $this->drupalGet($this->trackUrl($media, $file));
      $this->assertSession()->statusCodeEquals($status);
      // The private file address is refused just the same.
      $this->drupalGet($file->createFileUrl(FALSE));
      $this->assertSession()->statusCodeEquals($status);
    }
  }

  /**
   * Only files that really are tracks of that field and entity are served.
   */
  public function testWrongTargets(): void {
    $this->grantAnonymous(['view media', 'access content']);
    $file = $this->createVttFile(static::captionsVtt(), 'one.vtt', 'private');
    $other = $this->createVttFile(static::captionsVtt(), 'other.vtt', 'private');
    $media = $this->createCaptionedMedia($this->videoType, [static::track($file)]);
    $other_media = $this->createCaptionedMedia($this->videoType, [static::track($other)]);

    // Another media item's track.
    $this->drupalGet($this->trackUrl($media, $other));
    $this->assertSession()->statusCodeEquals(403);
    // A field that is not a caption field.
    $this->drupalGet($this->trackUrl($media, $file, 'field_media_video_file'));
    $this->assertSession()->statusCodeEquals(403);
    // A field that does not exist.
    $this->drupalGet($this->trackUrl($media, $file, 'field_nope'));
    $this->assertSession()->statusCodeEquals(403);
    // Media that does not exist.
    $this->drupalGet('/captions-transcripts/track/media/999999/field_captions/' . $file->id());
    $this->assertSession()->statusCodeEquals(404);
    // An entity type that does not exist.
    $this->drupalGet('/captions-transcripts/track/nope/1/field_captions/' . $file->id());
    $this->assertSession()->statusCodeEquals(404);

    // A file swapped on disk for something that is not WebVTT is refused.
    file_put_contents((string) $other->getFileUri(), '<html><script>alert(1)</script></html>');
    $this->drupalGet($this->trackUrl($other_media, $other));
    $this->assertSession()->statusCodeEquals(404);
    $this->assertSession()->responseNotContains('<script>alert(1)');
  }

  /**
   * Tracks that only exist in a newer revision reach reviewers.
   */
  public function testLatestRevision(): void {
    $published = $this->createVttFile(static::captionsVtt(), 'published.vtt', 'private');
    $pending = $this->createVttFile(static::captionsVtt(), 'pending.vtt', 'private');
    $media = $this->createCaptionedMedia($this->videoType, [static::track($published)]);
    $media = $this->loadMedia($media->id());
    $media->get('field_captions')->appendItem(static::track($pending, 'captions', 'fr', FALSE));
    $media->setNewRevision(TRUE);
    $media->isDefaultRevision(FALSE);
    $media->save();

    $this->drupalLogin($this->drupalCreateUser([
      'view media',
      'access content',
      'update any media',
      'review caption tracks',
    ]));
    $this->drupalGet($this->trackUrl($media, $pending));
    $this->assertSession()->statusCodeEquals(200);
    $this->drupalLogin($this->drupalCreateUser(['view media', 'access content']));
    $this->drupalGet($this->trackUrl($media, $pending));
    $this->assertSession()->statusCodeEquals(403);
  }

}
