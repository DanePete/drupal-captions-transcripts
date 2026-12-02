<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Plugin\Field\FieldType;

use Drupal\captions_transcripts\TrackKind;
use Drupal\Core\Field\Attribute\FieldType;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TypedData\DataDefinition;
use Drupal\file\Plugin\Field\FieldType\FileItem;

/**
 * A WebVTT text track for the media on the same entity.
 *
 * Extends the file field so uploads, file usage and private-file access work
 * as they do for any file, and adds what an HTML track element needs: kind,
 * srclang, label and default. The reviewed flag gates public output: a track
 * is never sent to visitors until someone allowed to has reviewed it.
 *
 * @property int|string|null $target_id
 * @property string|null $kind
 * @property string|null $srclang
 * @property string|null $label
 * @property bool|int|null $is_default
 * @property bool|int|null $reviewed
 */
#[FieldType(
  id: 'caption_track',
  label: new TranslatableMarkup('Caption track'),
  description: [
    new TranslatableMarkup('WebVTT captions, subtitles, descriptions or chapters for video and audio'),
    new TranslatableMarkup('Validates each file on upload and keeps unreviewed tracks off public pages'),
  ],
  category: 'file_upload',
  default_widget: 'caption_track',
  default_formatter: 'captions_transcripts_transcript',
  list_class: CaptionTrackItemList::class,
  constraints: ['ReferenceAccess' => [], 'FileValidation' => [], 'CaptionsTranscriptsTrack' => []],
  column_groups: [
    'file' => [
      'label' => new TranslatableMarkup('Track file'),
      'columns' => ['target_id', 'kind', 'srclang', 'is_default', 'reviewed'],
      'translatable' => TRUE,
    ],
    'label' => [
      'label' => new TranslatableMarkup('Label'),
      'translatable' => TRUE,
    ],
  ],
)]
class CaptionTrackItem extends FileItem {

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The default storage settings.
   */
  public static function defaultStorageSettings() {
    $settings = parent::defaultStorageSettings();
    // Unreviewed drafts must not be downloadable by URL, which only private
    // storage can prevent, so prefer it whenever the site has it.
    if (\Drupal::service('stream_wrapper_manager')->isValidScheme('private')) {
      $settings['uri_scheme'] = 'private';
    }
    $settings['display_field'] = FALSE;
    $settings['display_default'] = TRUE;
    return $settings;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The default field settings.
   */
  public static function defaultFieldSettings() {
    $settings = [
      'file_extensions' => 'vtt',
      'file_directory' => 'captions/[date:custom:Y]-[date:custom:m]',
      'max_filesize' => '2 MB',
      'kinds' => array_map(static fn (TrackKind $kind): string => $kind->value, TrackKind::cases()),
      'default_kind' => TrackKind::Captions->value,
      'reviewed_default' => TRUE,
    ] + parent::defaultFieldSettings();
    unset($settings['description_field']);
    return $settings;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The schema.
   */
  public static function schema(FieldStorageDefinitionInterface $field_definition) {
    return [
      'columns' => [
        'target_id' => [
          'description' => 'The ID of the file entity.',
          'type' => 'int',
          'unsigned' => TRUE,
        ],
        'kind' => [
          'description' => 'The track kind: captions, subtitles, descriptions or chapters.',
          'type' => 'varchar_ascii',
          'length' => 16,
        ],
        'srclang' => [
          'description' => 'The BCP 47 language tag of the track.',
          'type' => 'varchar_ascii',
          // RFC 5646 section 4.4.1 asks for at least 35 characters.
          'length' => 35,
        ],
        'label' => [
          'description' => 'The label shown in the player track menu.',
          'type' => 'varchar',
          'length' => 255,
        ],
        'is_default' => [
          'description' => 'Whether the track is enabled when nothing suits the viewer better.',
          'type' => 'int',
          'size' => 'tiny',
          'unsigned' => TRUE,
          'default' => 0,
        ],
        'reviewed' => [
          'description' => 'Whether a person has reviewed the track, allowing public output.',
          'type' => 'int',
          'size' => 'tiny',
          'unsigned' => TRUE,
          'default' => 0,
        ],
      ],
      'indexes' => [
        'target_id' => ['target_id'],
        'reviewed' => ['reviewed'],
      ],
      'foreign keys' => [
        'target_id' => [
          'table' => 'file_managed',
          'columns' => ['target_id' => 'fid'],
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition) {
    $properties = parent::propertyDefinitions($field_definition);
    unset($properties['display'], $properties['description']);

    $properties['kind'] = DataDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Kind'));
    $properties['srclang'] = DataDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Language'));
    $properties['label'] = DataDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Label'));
    $properties['is_default'] = DataDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Default track'));
    $properties['reviewed'] = DataDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Reviewed'));

    return $properties;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param bool $has_data
   *   Whether the field has data.
   *
   * @return array<string, mixed>
   *   The form elements.
   *
   * @param-out array<mixed> $form
   */
  public function storageSettingsForm(array &$form, FormStateInterface $form_state, $has_data) {
    $element = parent::storageSettingsForm($form, $form_state, $has_data);
    // Every track is output; a per-file display toggle would only confuse.
    unset($element['display_field'], $element['display_default']);
    $element['uri_scheme']['#description'] = $this->t('Use private files so that tracks waiting for review cannot be downloaded by anyone who guesses their address. Reviewed tracks are served to visitors either way.');
    return $element;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form elements.
   */
  public function fieldSettingsForm(array $form, FormStateInterface $form_state) {
    $element = parent::fieldSettingsForm($form, $form_state);
    $settings = $this->getSettings();

    // Only WebVTT is accepted; the extension is not a choice.
    $element['file_extensions'] = [
      '#type' => 'value',
      '#value' => 'vtt',
    ];
    $element['file_extensions_notice'] = [
      '#type' => 'item',
      '#title' => $this->t('Allowed file extensions'),
      '#markup' => $this->t('WebVTT files (.vtt) only. Each file is validated when it is uploaded.'),
      '#weight' => 1,
    ];
    unset($element['description_field']);

    $element['kinds'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Allowed kinds'),
      '#options' => TrackKind::options(),
      '#default_value' => $settings['kinds'],
      '#required' => TRUE,
      '#weight' => 6,
    ];
    foreach (TrackKind::cases() as $kind) {
      $element['kinds'][$kind->value]['#description'] = $kind->description();
    }
    $element['default_kind'] = [
      '#type' => 'select',
      '#title' => $this->t('Kind for new uploads'),
      '#options' => TrackKind::options(),
      '#default_value' => $settings['default_kind'],
      '#weight' => 7,
    ];
    $element['reviewed_default'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Mark uploads by reviewers as reviewed'),
      '#description' => $this->t('When someone with the "Review caption tracks" permission uploads a track, tick Reviewed for them. Uploads by anyone else always start unreviewed and stay off public pages.'),
      '#default_value' => $settings['reviewed_default'],
      '#weight' => 8,
    ];
    $element['#element_validate'][] = [static::class, 'validateFieldSettings'];
    return $element;
  }

  /**
   * Form API callback: stores the allowed kinds as a list of values.
   *
   * @param array<string, mixed> $element
   *   The settings element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function validateFieldSettings(array $element, FormStateInterface $form_state): void {
    $kinds = array_values(array_filter((array) $form_state->getValue(['settings', 'kinds'])));
    $form_state->setValue(['settings', 'kinds'], $kinds);
    $default = $form_state->getValue(['settings', 'default_kind']);
    if ($kinds !== [] && !in_array($default, $kinds, TRUE)) {
      $form_state->setError($element['default_kind'], new TranslatableMarkup('The kind for new uploads must be one of the allowed kinds.'));
    }
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, array<string, mixed>>
   *   Validators keyed by constraint plugin ID.
   */
  public function getUploadValidators() {
    $settings = ['file_extensions' => 'vtt'] + $this->getSettings();
    $settings['file_extensions'] = 'vtt';
    $validators = $this->getFileUploadValidators($settings);
    $validators['CaptionsTranscriptsWebVtt'] = [];
    return $validators;
  }

  /**
   * {@inheritdoc}
   */
  public function preSave(): void {
    parent::preSave();
    $this->set('srclang', trim((string) $this->get('srclang')->getValue()));
    $this->set('label', trim((string) $this->get('label')->getValue()));
    if ((string) $this->get('kind')->getValue() === '') {
      $this->set('kind', $this->getSetting('default_kind') ?: TrackKind::Captions->value);
    }
    $this->set('is_default', (bool) $this->get('is_default')->getValue());
    $this->set('reviewed', (bool) $this->get('reviewed')->getValue());
  }

  /**
   * Gets the track kind, falling back to captions for unknown values.
   */
  public function getKind(): TrackKind {
    return TrackKind::tryFrom((string) $this->get('kind')->getValue()) ?? TrackKind::Captions;
  }

  /**
   * Whether the track may be shown to visitors.
   */
  public function isReviewed(): bool {
    return (bool) $this->get('reviewed')->getValue();
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   A sample value.
   */
  public static function generateSampleValue(FieldDefinitionInterface $field_definition) {
    $settings = $field_definition->getSettings();
    $directory = static::doGetUploadLocation($settings);
    \Drupal::service('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    $destination = rtrim($directory, '/') . '/sample-' . bin2hex(random_bytes(4)) . '.vtt';
    $data = "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nSample caption one.\n\n00:00:02.000 --> 00:00:04.000\nSample caption two.\n";
    $file = \Drupal::service('file.repository')->writeData($data, $destination, FileExists::Rename);
    return [
      'target_id' => $file->id(),
      'kind' => $settings['default_kind'] ?? TrackKind::Captions->value,
      'srclang' => 'en',
      // Unique, as two tracks of one kind and language need different labels.
      'label' => 'English sample ' . substr((string) $file->getFilename(), 7, 8),
      'is_default' => FALSE,
      'reviewed' => FALSE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function getPreconfiguredOptions() {
    return [];
  }

}
