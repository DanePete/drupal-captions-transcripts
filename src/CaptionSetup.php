<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts;

use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\media\MediaTypeInterface;

/**
 * Sets a media type up for captions in one step.
 *
 * Adds a caption track field, its widget, the captioned player for file
 * sources and a transcript, so a small site needs no field or display
 * configuration for the common case. Every step is skipped when it is
 * already done, so running it again changes nothing.
 */
class CaptionSetup {

  use StringTranslationTrait;

  /**
   * The field the setup creates, shared by all media types.
   */
  public const FIELD_NAME = 'field_media_caption_tracks';

  public function __construct(
    protected EntityFieldManagerInterface $entityFieldManager,
    protected EntityDisplayRepositoryInterface $displayRepository,
    protected StreamWrapperManagerInterface $streamWrapperManager,
    protected ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Gets the permissions needed to run the setup from the user interface.
   *
   * The setup adds a field and changes the form and view displays, so it asks
   * for what those screens ask for, not only for media type administration.
   * The field and display permissions exist only while Field UI is enabled;
   * without it the setup is for Drush.
   *
   * @return list<string>
   *   Permission names, all of which are needed.
   */
  public function requiredPermissions(): array {
    $permissions = ['administer media types'];
    if ($this->moduleHandler->moduleExists('field_ui')) {
      array_push($permissions, 'administer media fields', 'administer media display', 'administer media form display');
    }
    return $permissions;
  }

  /**
   * Whether a media type holds video or audio and so can carry captions.
   */
  public function applies(MediaTypeInterface $type): bool {
    return in_array($type->getSource()->getPluginId(), CaptionCoverage::TIME_BASED_SOURCES, TRUE);
  }

  /**
   * Sets a media type up.
   *
   * @return list<\Drupal\Core\StringTranslation\TranslatableMarkup>
   *   What was done, for messages; empty when everything was in place.
   */
  public function setUp(MediaTypeInterface $type): array {
    if (!$this->applies($type)) {
      return [];
    }
    $done = [];
    $bundle = (string) $type->id();
    $field_name = $this->existingField($bundle) ?? self::FIELD_NAME;

    if (FieldStorageConfig::loadByName('media', $field_name) === NULL) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'media',
        'type' => 'caption_track',
        'cardinality' => FieldStorageConfig::CARDINALITY_UNLIMITED,
        'settings' => [
          // Drafts must not be downloadable by address.
          'uri_scheme' => $this->streamWrapperManager->isValidScheme('private') ? 'private' : 'public',
        ],
      ])->save();
    }
    if (FieldConfig::loadByName('media', $bundle, $field_name) === NULL) {
      FieldConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'media',
        'bundle' => $bundle,
        'label' => (string) $this->t('Captions and transcripts'),
        'description' => $type->getSource()->getPluginId() === 'audio_file'
          ? (string) $this->t('WebVTT files with the words of the audio, for people who cannot hear it; the transcript is made from them. One file per language.')
          : (string) $this->t('WebVTT files. Captions are for people who cannot hear the audio; descriptions are for people who cannot see the video. One file per language and kind.'),
      ])->save();
      $this->entityFieldManager->clearCachedFieldDefinitions();
      $done[] = $this->t('Added the %field field.', ['%field' => (string) $this->t('Captions and transcripts')]);
    }

    $source_field = (string) ($type->getSource()->getConfiguration()['source_field'] ?? '');
    $form_display = $this->displayRepository->getFormDisplay('media', $bundle);
    if ($form_display->getComponent($field_name) === NULL) {
      $source = $form_display->getComponent($source_field);
      $form_display->setComponent($field_name, [
        'type' => 'caption_track',
        'weight' => (int) ($source['weight'] ?? 0) + 1,
      ])->save();
      $done[] = $this->t('Added the caption upload to the edit form.');
    }

    $view_display = $this->displayRepository->getViewDisplay('media', $bundle);
    $source = $view_display->getComponent($source_field);
    $player = match ($type->getSource()->getPluginId()) {
      'video_file' => 'captions_transcripts_video',
      'audio_file' => 'captions_transcripts_audio',
      default => NULL,
    };
    if ($player !== NULL && is_array($source) && ($source['type'] ?? '') !== $player) {
      // Core's player settings carry over: the captioned one extends it.
      $source['type'] = $player;
      $source['settings'] = ['caption_field' => $field_name] + ($source['settings'] ?? []);
      $view_display->setComponent($source_field, $source);
      $done[] = $this->t('The player now shows the caption tracks.');
    }
    elseif ($player !== NULL && is_array($source) && ($source['settings']['caption_field'] ?? '') === '') {
      $source['settings']['caption_field'] = $field_name;
      $view_display->setComponent($source_field, $source);
      $done[] = $this->t('The player now shows the caption tracks.');
    }
    elseif ($player !== NULL && !is_array($source) && $done !== []) {
      // The site shows the media some other way; showing the file here
      // would change the page, so say what is left to do instead. Only on
      // the first run, so that a second run still reports nothing to do.
      $done[] = $this->t('The media file is hidden on the default display, so no player was changed. Show it with the %format format to give the player its caption tracks.', [
        '%format' => $player === 'captions_transcripts_video' ? (string) $this->t('Video with captions') : (string) $this->t('Audio with captions'),
      ]);
    }
    if ($view_display->getComponent($field_name) === NULL) {
      $view_display->setComponent($field_name, [
        'type' => 'captions_transcripts_transcript',
        'label' => 'hidden',
        'weight' => (int) ($source['weight'] ?? 0) + 1,
      ]);
      $done[] = $this->t('Added a transcript below the media.');
    }
    $view_display->save();
    return $done;
  }

  /**
   * Gets the caption field a media type already has, if any.
   */
  protected function existingField(string $bundle): ?string {
    foreach ($this->entityFieldManager->getFieldDefinitions('media', $bundle) as $name => $definition) {
      if ($definition->getType() === 'caption_track') {
        return (string) $name;
      }
    }
    return NULL;
  }

  /**
   * Describes what setting up a media type does, for the confirm form.
   *
   * @return list<\Drupal\Core\StringTranslation\TranslatableMarkup>
   *   The steps.
   */
  public function describe(MediaTypeInterface $type): array {
    $steps = [
      new TranslatableMarkup('Add a "Captions and transcripts" field for WebVTT files, stored in private files when the site has them.'),
      new TranslatableMarkup('Add the caption upload to the edit form, after the media file.'),
    ];
    if (in_array($type->getSource()->getPluginId(), ['video_file', 'audio_file'], TRUE)) {
      $steps[] = new TranslatableMarkup('Show reviewed caption tracks in the player, keeping its current settings.');
    }
    $steps[] = new TranslatableMarkup('Show a transcript of the reviewed captions below the media.');
    $steps[] = new TranslatableMarkup('Change the default display only. View modes with their own settings, such as Teaser, are left as they are.');
    return $steps;
  }

}
