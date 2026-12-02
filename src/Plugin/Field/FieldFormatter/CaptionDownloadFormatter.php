<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Plugin\Field\FieldFormatter;

use Drupal\captions_transcripts\CaptionTrackRenderer;
use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItemList;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Download links for the reviewed caption files.
 *
 * Useful where a player cannot take the tracks, such as a remote video in a
 * provider's iframe, and for people who read captions in their own software.
 *
 * @extends \Drupal\Core\Field\FormatterBase<\Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface>>
 */
#[FieldFormatter(
  id: 'captions_transcripts_download',
  label: new TranslatableMarkup('Caption file links'),
  description: new TranslatableMarkup('Links to download each reviewed caption file.'),
  field_types: [
    'caption_track',
  ],
)]
class CaptionDownloadFormatter extends FormatterBase {

  /**
   * Builds track labels and addresses.
   */
  protected CaptionTrackRenderer $trackRenderer;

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
    return $instance;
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
    $entity = $items->getEntity();
    $field_name = (string) $items->getName();
    if (!$items instanceof CaptionTrackItemList) {
      return [];
    }
    $cacheability = new CacheableMetadata();
    $links = [];
    foreach ($this->trackRenderer->buildTracks($entity, $field_name, $cacheability) as $track) {
      $links[] = [
        '#type' => 'link',
        '#title' => $this->t('@label (WebVTT, @size)', [
          '@label' => $track['label'],
          '@size' => ByteSizeMarkup::create((int) $track['file']->getSize()),
        ]),
        '#url' => $this->trackRenderer->trackRoute($entity, $field_name, $track['file'], TRUE),
        '#attributes' => [
          'hreflang' => (string) $track['item']->get('srclang')->getValue(),
          'type' => 'text/vtt',
        ],
      ];
    }
    if ($links === []) {
      return [];
    }
    $element = [
      '#theme' => 'item_list',
      '#items' => $links,
      '#attributes' => ['class' => ['captions-transcripts-downloads']],
    ];
    $cacheability->applyTo($element);
    return [0 => $element];
  }

  /**
   * {@inheritdoc}
   */
  public static function isApplicable(FieldDefinitionInterface $field_definition) {
    return $field_definition->getType() === 'caption_track';
  }

}
