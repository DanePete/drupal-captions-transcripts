<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Traits;

use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItem;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\FileInterface;
use Drupal\media\Entity\Media;
use Drupal\media\MediaInterface;
use Drupal\media\MediaTypeInterface;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;

/**
 * Builds caption fields, caption files and media for tests.
 *
 * All content is made up: an Acme product video narrated by Ada and Bram.
 */
trait CaptionsTestTrait {

  /**
   * Grants permissions to anonymous visitors.
   *
   * The procedural helper is deprecated on 11.5 and gone on 13.
   *
   * @param list<string> $permissions
   *   The permissions.
   */
  protected function grantAnonymous(array $permissions): void {
    $role = Role::load(RoleInterface::ANONYMOUS_ID);
    $this->assertInstanceOf(RoleInterface::class, $role);
    $this->grantPermissions($role, $permissions);
  }

  /**
   * A valid caption file: two speakers, markup, an entity and a pause.
   */
  protected static function captionsVtt(): string {
    return <<<'VTT'
WEBVTT

intro
00:00:00.500 --> 00:00:02.000
<v Ada>Welcome to the Acme <i>Rocket</i> tour &amp; demo.

00:00:02.000 --> 00:00:04.000
It launches in three seconds.

00:00:04.000 --> 00:00:06.500
<v Bram>Thanks, Ada.

00:00:10.000 --> 00:00:12.000
<v Bram>After the pause, a new paragraph.

VTT;
  }

  /**
   * A valid descriptions file.
   */
  protected static function descriptionsVtt(): string {
    return <<<'VTT'
WEBVTT

00:00:00.000 --> 00:00:00.500
A red rocket stands on a launch pad.

VTT;
  }

  /**
   * A valid chapters file.
   */
  protected static function chaptersVtt(): string {
    return <<<'VTT'
WEBVTT

00:00:00.000 --> 00:00:08.000
Welcome

00:00:08.000 --> 00:00:20.000
Launch

VTT;
  }

  /**
   * Creates a caption track field on a media type.
   */
  protected function createCaptionField(string $bundle, string $field_name = 'field_captions', string $scheme = 'public'): FieldConfig {
    $storage = FieldStorageConfig::loadByName('media', $field_name);
    if ($storage === NULL) {
      $storage = FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'media',
        'type' => 'caption_track',
        'cardinality' => FieldStorageConfig::CARDINALITY_UNLIMITED,
        'settings' => ['uri_scheme' => $scheme],
      ]);
      $storage->save();
    }
    $field = FieldConfig::create([
      'field_storage' => $storage,
      'bundle' => $bundle,
      'label' => 'Captions',
    ]);
    $field->save();
    return $field;
  }

  /**
   * Writes a caption file.
   */
  protected function createVttFile(string $data, string $name = 'captions.vtt', string $scheme = 'public'): FileInterface {
    $directory = $scheme . '://captions';
    \Drupal::service('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    $file = \Drupal::service('file.repository')->writeData($data, $directory . '/' . $name, FileExists::Rename);
    $this->assertSame('text/vtt', $file->getMimeType());
    return $file;
  }

  /**
   * Creates a media item with caption tracks.
   *
   * @param \Drupal\media\MediaTypeInterface $type
   *   The media type.
   * @param list<array<string, mixed>> $tracks
   *   Track values: target_id plus kind, srclang, label, is_default and
   *   reviewed.
   * @param array<string, mixed> $values
   *   Other media values.
   */
  protected function createCaptionedMedia(MediaTypeInterface $type, array $tracks, array $values = []): MediaInterface {
    $media = Media::create($values + $this->mediaValues($type, $tracks));
    $media->save();
    return $media;
  }

  /**
   * Gets the values of a media item with a source file and tracks.
   *
   * @param \Drupal\media\MediaTypeInterface $type
   *   The media type.
   * @param list<array<string, mixed>> $tracks
   *   Track values.
   *
   * @return array<string, mixed>
   *   Media values.
   */
  protected function mediaValues(MediaTypeInterface $type, array $tracks): array {
    $source_field = $type->getSource()->getConfiguration()['source_field'];
    $values = [
      'bundle' => $type->id(),
      'name' => 'Acme rocket tour',
      'status' => TRUE,
      'field_captions' => $tracks,
    ];
    if ($type->getSource()->getPluginId() !== 'oembed:video') {
      $values[$source_field] = ['target_id' => $this->createMediaFile($type->getSource()->getPluginId() === 'audio_file' ? 'mp3' : 'mp4')->id()];
    }
    else {
      $values[$source_field] = 'https://www.youtube.com/watch?v=acme000tour';
    }
    return $values;
  }

  /**
   * Writes a stand-in media file. The bytes are not real video.
   */
  protected function createMediaFile(string $extension = 'mp4'): FileInterface {
    $directory = 'public://media';
    \Drupal::service('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    return \Drupal::service('file.repository')->writeData('acme media bytes', 'public://media/acme-tour.' . $extension, FileExists::Rename);
  }

  /**
   * Loads a media item, failing the test if it is gone.
   */
  protected function loadMedia(int|string|null $id): MediaInterface {
    \Drupal::entityTypeManager()->getStorage('media')->resetCache();
    $media = Media::load((string) $id);
    $this->assertInstanceOf(MediaInterface::class, $media);
    return $media;
  }

  /**
   * Gets the first caption track of a media item.
   */
  protected function firstTrack(MediaInterface $media, string $field_name = 'field_captions'): CaptionTrackItem {
    $item = $media->get($field_name)->first();
    $this->assertInstanceOf(CaptionTrackItem::class, $item);
    return $item;
  }

  /**
   * Gets the caption field of a media type.
   */
  protected function captionFieldConfig(string $bundle = 'video', string $field_name = 'field_captions'): FieldConfig {
    $field = FieldConfig::loadByName('media', $bundle, $field_name);
    $this->assertInstanceOf(FieldConfig::class, $field);
    return $field;
  }

  /**
   * Builds the values of one track.
   *
   * @return array<string, mixed>
   *   Track values.
   */
  protected static function track(FileInterface $file, string $kind = 'captions', string $srclang = 'en', bool $reviewed = TRUE, string $label = '', bool $default = FALSE): array {
    return [
      'target_id' => $file->id(),
      'kind' => $kind,
      'srclang' => $srclang,
      'label' => $label,
      'is_default' => $default,
      'reviewed' => $reviewed,
    ];
  }

}
