<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Functional;

use Drupal\captions_transcripts\Access\TrackAccessCheck;
use Drupal\captions_transcripts\CaptionTrackLocator;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\media\MediaInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a track follows the translation that holds it.
 *
 * Each translation of a media item can be published on its own, and a
 * translatable caption field gives each translation its own tracks.
 */
#[CoversClass(CaptionTrackLocator::class)]
#[CoversClass(TrackAccessCheck::class)]
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class TranslationAccessTest extends CaptionsBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['language', 'content_translation'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    ConfigurableLanguage::createFromLangcode('fr')->save();
    \Drupal::service('content_translation.manager')->setEnabled('media', 'video', TRUE);
    \Drupal::service('entity_type.bundle.info')->clearCachedBundles();
    \Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();
    $this->assertTrue($this->captionFieldConfig()->isTranslatable());
  }

  /**
   * Gets a track's address.
   */
  private function trackUrl(MediaInterface $media, FileInterface $file): Url {
    return Url::fromRoute('captions_transcripts.track', [
      'entity_type' => 'media',
      'entity' => $media->id(),
      'field_name' => 'field_captions',
      'file' => $file->id(),
    ]);
  }

  /**
   * A reviewed track of an unpublished translation stays private.
   */
  public function testUnpublishedTranslation(): void {
    $this->grantAnonymous(['view media', 'access content']);
    $english = $this->createVttFile(static::captionsVtt(), 'acme-en.vtt', 'private');
    $french = $this->createVttFile(static::captionsVtt(), 'acme-fr.vtt', 'private');
    $media = $this->createCaptionedMedia($this->videoType, [static::track($english)]);
    $source_field = $this->videoType->getSource()->getConfiguration()['source_field'];
    $media->addTranslation('fr', [
      'name' => 'Acme rocket tour, French',
      'status' => FALSE,
      $source_field => $media->get($source_field)->getValue(),
      'field_captions' => [static::track($french, 'captions', 'fr')],
    ])->save();
    $media = $this->loadMedia($media->id());
    $this->assertTrue($media->isPublished());
    $this->assertFalse($media->getTranslation('fr')->isPublished());

    // The published translation's track is served as before.
    $this->drupalGet($this->trackUrl($media, $english));
    $this->assertSession()->statusCodeEquals(200);
    // The unpublished translation's track is not, by either address.
    $this->drupalGet($french->createFileUrl(FALSE));
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet($this->trackUrl($media, $french));
    $this->assertSession()->statusCodeEquals(403);

    // Reviewers who may edit the media still get it.
    $this->drupalLogin($this->drupalCreateUser([
      'view media',
      'access content',
      'update any media',
      'review caption tracks',
    ]));
    $this->drupalGet($this->trackUrl($media, $french));
    $this->assertSession()->statusCodeEquals(200);
    $this->drupalGet($french->createFileUrl(FALSE));
    $this->assertSession()->statusCodeEquals(200);

    // Publishing the translation publishes its track, at once.
    $this->drupalLogout();
    $media->getTranslation('fr')->setPublished()->save();
    $this->drupalGet($this->trackUrl($media, $french));
    $this->assertSession()->statusCodeEquals(200);
    $this->drupalGet($french->createFileUrl(FALSE));
    $this->assertSession()->statusCodeEquals(200);
  }

}
