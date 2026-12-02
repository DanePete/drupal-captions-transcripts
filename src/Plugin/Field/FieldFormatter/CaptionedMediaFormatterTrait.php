<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Plugin\Field\FieldFormatter;

use Drupal\captions_transcripts\CaptionTrackRenderer;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\field\FieldConfigInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Adds caption tracks from a sibling field to core's audio and video output.
 *
 * Services are set in create() rather than a constructor because core's
 * video formatter gained constructor arguments in 11.4; adding to whatever
 * the parent builds keeps one class working on 11.3 and later.
 */
trait CaptionedMediaFormatterTrait {

  /**
   * Builds the track elements.
   */
  protected CaptionTrackRenderer $trackRenderer;

  /**
   * Lists the fields of the bundle for the settings form.
   */
  protected EntityFieldManagerInterface $captionFieldManager;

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
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->trackRenderer = $container->get(CaptionTrackRenderer::class);
    $instance->captionFieldManager = $container->get('entity_field.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The default settings.
   */
  public static function defaultSettings() {
    return ['caption_field' => ''] + parent::defaultSettings();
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
    $elements = parent::settingsForm($form, $form_state);
    $options = $this->captionFieldOptions((string) ($form['#entity_type'] ?? ''), (string) ($form['#bundle'] ?? ''));
    $elements['caption_field'] = [
      '#type' => 'select',
      '#title' => $this->t('Caption tracks'),
      '#description' => $options === []
        ? $this->t('Add a "Caption track" field to this bundle to output captions with the player.')
        : $this->t('Tracks from this field are added to the player. Only reviewed tracks are ever output.'),
      '#options' => $options,
      '#empty_option' => $this->t('- None -'),
      '#default_value' => $this->getSetting('caption_field'),
      '#weight' => -10,
    ];
    return $elements;
  }

  /**
   * Gets the caption track fields of a bundle as options.
   *
   * @return array<string, string>
   *   Field labels keyed by field name.
   */
  protected function captionFieldOptions(string $entity_type_id, string $bundle): array {
    if ($entity_type_id === '' || $bundle === '') {
      return [];
    }
    $options = [];
    foreach ($this->captionFieldManager->getFieldDefinitions($entity_type_id, $bundle) as $name => $definition) {
      if ($definition->getType() === 'caption_track') {
        $options[(string) $name] = (string) $definition->getLabel();
      }
    }
    return $options;
  }

  /**
   * {@inheritdoc}
   */
  public function settingsSummary() {
    $summary = parent::settingsSummary();
    $field = $this->getSetting('caption_field');
    $summary[] = $field
      ? $this->t('Caption tracks: %field', ['%field' => $field])
      : $this->t('Caption tracks: none');
    return $summary;
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Field\EntityReferenceFieldItemList<\Drupal\Core\Entity\EntityInterface> $items
   *   The items.
   * @param string $langcode
   *   The language of the items.
   *
   * @return array<int, array<int|string, mixed>>
   *   Render arrays keyed by delta.
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $elements = parent::viewElements($items, $langcode);
    if ($elements === []) {
      return $elements;
    }
    $entity = $items->getEntity();
    $cacheability = new CacheableMetadata();
    $tracks = $this->trackRenderer->buildTracks($entity, (string) $this->getSetting('caption_field'), $cacheability);
    $key = CaptionTrackRenderer::mediaKey($entity);
    foreach ($elements as &$element) {
      $element['#tracks'] = $tracks;
      $element['#attributes']->setAttribute('data-captions-transcripts-media', $key);
      CacheableMetadata::createFromRenderArray($element)->merge($cacheability)->applyTo($element);
    }
    return $elements;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, list<string>>
   *   Dependencies keyed by type.
   */
  public function calculateDependencies(): array {
    $dependencies = parent::calculateDependencies();
    if ($field = $this->captionField()) {
      $dependencies[$field->getConfigDependencyKey()][] = $field->getConfigDependencyName();
    }
    return $dependencies;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, array<string, mixed>> $dependencies
   *   The dependencies being removed.
   */
  public function onDependencyRemoval(array $dependencies): bool {
    $changed = parent::onDependencyRemoval($dependencies);
    $field = $this->captionField();
    if ($field && !empty($dependencies[$field->getConfigDependencyKey()][$field->getConfigDependencyName()])) {
      $this->setSetting('caption_field', '');
      $changed = TRUE;
    }
    return $changed;
  }

  /**
   * Gets the configured caption field's config entity, if it has one.
   */
  protected function captionField(): ?FieldConfigInterface {
    $name = (string) $this->getSetting('caption_field');
    $bundle = $this->fieldDefinition->getTargetBundle();
    if ($name === '' || $bundle === NULL) {
      return NULL;
    }
    $definitions = $this->captionFieldManager->getFieldDefinitions($this->fieldDefinition->getTargetEntityTypeId(), $bundle);
    $definition = $definitions[$name] ?? NULL;
    return $definition instanceof FieldConfigInterface ? $definition : NULL;
  }

}
