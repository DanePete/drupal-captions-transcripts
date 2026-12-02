<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Functional;

use Drupal\media\MediaTypeInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\captions_transcripts\Traits\CaptionsTestTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;

/**
 * Sets up a video media type with captions for browser tests.
 */
abstract class CaptionsBrowserTestBase extends BrowserTestBase {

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
    // Media pages are reachable on their own, as on most sites that link
    // to them.
    $this->config('media.settings')->set('standalone_url', TRUE)->save();
    \Drupal::service('router.builder')->rebuild();
  }

}
