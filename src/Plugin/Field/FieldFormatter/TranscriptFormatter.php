<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Plugin\Field\FieldFormatter;

use Drupal\captions_transcripts\CaptionFileLoader;
use Drupal\captions_transcripts\CaptionTrackRenderer;
use Drupal\captions_transcripts\Event\TranscriptBuildEvent;
use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItem;
use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItemList;
use Drupal\captions_transcripts\TrackKind;
use Drupal\captions_transcripts\TrackSelector;
use Drupal\captions_transcripts\Transcript\TranscriptBuilder;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\file\FileInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * An accessible transcript built from the reviewed caption tracks.
 *
 * @extends \Drupal\Core\Field\FormatterBase<\Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface>>
 */
#[FieldFormatter(
  id: 'captions_transcripts_transcript',
  label: new TranslatableMarkup('Transcript'),
  description: new TranslatableMarkup('A readable transcript of the reviewed captions, with optional descriptions, chapter headings and links into the media.'),
  field_types: [
    'caption_track',
  ],
)]
class TranscriptFormatter extends FormatterBase {

  use TranscriptDisplayTrait;

  /**
   * Constructs a TranscriptFormatter.
   *
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field_definition
   *   The field definition.
   * @param array<string, mixed> $settings
   *   The formatter settings.
   * @param string $label
   *   The label display setting.
   * @param string $view_mode
   *   The view mode.
   * @param array<string, mixed> $third_party_settings
   *   Third party settings.
   * @param \Drupal\captions_transcripts\CaptionFileLoader $loader
   *   Parses caption files.
   * @param \Drupal\captions_transcripts\Transcript\TranscriptBuilder $builder
   *   Builds transcripts from cues.
   * @param \Drupal\captions_transcripts\CaptionTrackRenderer $trackRenderer
   *   Gives tracks their labels and media keys.
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   The event dispatcher.
   */
  public function __construct(
    $plugin_id,
    $plugin_definition,
    FieldDefinitionInterface $field_definition,
    array $settings,
    $label,
    $view_mode,
    array $third_party_settings,
    protected CaptionFileLoader $loader,
    protected TranscriptBuilder $builder,
    protected CaptionTrackRenderer $trackRenderer,
    protected EventDispatcherInterface $eventDispatcher,
  ) {
    parent::__construct($plugin_id, $plugin_definition, $field_definition, $settings, $label, $view_mode, $third_party_settings);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $plugin_id,
      $plugin_definition,
      $configuration['field_definition'],
      $configuration['settings'],
      $configuration['label'],
      $configuration['view_mode'],
      $configuration['third_party_settings'],
      $container->get(CaptionFileLoader::class),
      $container->get(TranscriptBuilder::class),
      $container->get(CaptionTrackRenderer::class),
      $container->get('event_dispatcher'),
    );
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The default settings.
   */
  public static function defaultSettings() {
    return static::transcriptDisplayDefaults() + [
      'link_playback' => TRUE,
      'show_timestamps' => TRUE,
      'include_descriptions' => TRUE,
      'chapter_headings' => TRUE,
      'paragraph_gap' => 2.0,
    ] + parent::defaultSettings();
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
   *   The settings form elements.
   */
  public function settingsForm(array $form, FormStateInterface $form_state) {
    return $this->transcriptDisplayForm() + [
      'show_timestamps' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Show the time at the start of each paragraph'),
        '#default_value' => $this->getSetting('show_timestamps'),
      ],
      'link_playback' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Link the transcript to the player'),
        '#description' => $this->t('Times become buttons that play the media from that point, and the words being spoken are highlighted. Needs a player on the page built by the "Video with captions" or "Audio with captions" display.'),
        '#default_value' => $this->getSetting('link_playback'),
        '#states' => [
          'visible' => [
            ':input[name$="[settings][show_timestamps]"]' => ['checked' => TRUE],
          ],
        ],
      ],
      'include_descriptions' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Include description tracks'),
        '#description' => $this->t('Interleave descriptions of what is on screen, making a descriptive transcript: the media alternative WCAG 1.2.3 accepts.'),
        '#default_value' => $this->getSetting('include_descriptions'),
      ],
      'chapter_headings' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Use chapter tracks as headings'),
        '#default_value' => $this->getSetting('chapter_headings'),
      ],
      'paragraph_gap' => [
        '#type' => 'number',
        '#title' => $this->t('Start a new paragraph after a pause of'),
        '#field_suffix' => $this->t('seconds'),
        '#description' => $this->t('A new paragraph also starts whenever the speaker changes. Use 0 for one paragraph per caption.'),
        '#default_value' => $this->getSetting('paragraph_gap'),
        '#min' => 0,
        '#max' => 60,
        '#step' => 0.5,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function settingsSummary() {
    $summary = $this->transcriptDisplaySummary();
    if ($this->getSetting('show_timestamps')) {
      $summary[] = $this->getSetting('link_playback') ? $this->t('Times play the media from that point') : $this->t('Times shown');
    }
    if ($this->getSetting('include_descriptions')) {
      $summary[] = $this->t('Includes descriptions');
    }
    if ($this->getSetting('chapter_headings')) {
      $summary[] = $this->t('Chapters as headings');
    }
    return $summary;
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface> $items
   *   The items.
   * @param string $langcode
   *   The language of the items.
   *
   * @return array<int, array<int|string, mixed>>
   *   Render arrays keyed by delta.
   */
  public function viewElements(FieldItemListInterface $items, $langcode) {
    $cacheability = new CacheableMetadata();
    // The track chosen follows the language being viewed (see
    // TrackSelector::select()), so the result may not be reused across
    // content languages.
    $cacheability->addCacheContexts(['languages:language_content']);
    $entity = $items->getEntity();
    if (!$items instanceof CaptionTrackItemList) {
      return [];
    }
    // Only reviewed tracks: a transcript is public output like the player.
    $tracks = $items->getTracks();
    $spoken = TrackSelector::select($tracks, [TrackKind::Captions, TrackKind::Subtitles], (string) $langcode);
    if ($spoken === NULL) {
      return [];
    }
    $spoken_cues = $this->cues($spoken, $cacheability);
    if ($spoken_cues === []) {
      return [];
    }
    $language = trim((string) $spoken->get('srclang')->getValue());

    $descriptions = [];
    if ($this->getSetting('include_descriptions') && ($track = TrackSelector::select($tracks, [TrackKind::Descriptions], $language, TRUE))) {
      $descriptions = $this->cues($track, $cacheability);
    }
    $chapters = [];
    if ($this->getSetting('chapter_headings') && ($track = TrackSelector::select($tracks, [TrackKind::Chapters], $language, TRUE))) {
      $chapters = $this->cues($track, $cacheability);
    }

    $level = (int) substr($this->headingLevel(), 1);
    $gap = (int) round(max(0, (float) $this->getSetting('paragraph_gap')) * 1000);
    $transcript = $this->builder->build($spoken_cues, $descriptions, $chapters, $language ?: NULL, $gap, min(6, $level + 1));

    $event = new TranscriptBuildEvent($transcript, $entity, (string) $items->getName(), $language, $cacheability);
    $this->eventDispatcher->dispatch($event);

    $show_timestamps = (bool) $this->getSetting('show_timestamps');
    $link_playback = $show_timestamps && $this->getSetting('link_playback');
    $collapsible = (bool) $this->getSetting('collapsible');
    $element = [
      '#theme' => 'captions_transcripts_transcript',
      '#heading' => $this->headingText(),
      '#heading_level' => $this->headingLevel(),
      '#sections' => $event->transcript['sections'],
      '#collapsible' => $collapsible,
      '#collapsed' => (bool) $this->getSetting('collapsed'),
      '#show_timestamps' => $show_timestamps,
      '#link_playback' => $link_playback,
      '#media_key' => CaptionTrackRenderer::mediaKey($entity),
      '#language' => $language,
      '#attached' => ['library' => [$collapsible || $link_playback ? 'captions_transcripts/transcript.behavior' : 'captions_transcripts/transcript']],
    ];
    $cacheability->applyTo($element);
    return [0 => $element];
  }

  /**
   * Gets the cues of a track, if its file parses.
   *
   * @return list<\Drupal\captions_transcripts\WebVtt\Cue>
   *   The cues, empty when the file is missing or broken.
   */
  protected function cues(CaptionTrackItem $track, CacheableMetadata $cacheability): array {
    $file = $track->entity;
    if (!$file instanceof FileInterface) {
      return [];
    }
    $cacheability->addCacheableDependency($file);
    $result = $this->loader->parse($file);
    // A file that went bad after upload still shows its readable cues, the
    // way a browser would.
    return $result->cues;
  }

  /**
   * {@inheritdoc}
   */
  public static function isApplicable(FieldDefinitionInterface $field_definition) {
    return $field_definition->getType() === 'caption_track';
  }

}
