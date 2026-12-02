<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts;

use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItem;
use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItemList;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Template\Attribute;
use Drupal\Core\Url;
use Drupal\file\FileInterface;

/**
 * Builds the track elements and links for a caption track field.
 *
 * Shared by the player formatters, the download formatter and the review
 * screen, so that the review gate and the default-track rules live in one
 * place.
 */
class CaptionTrackRenderer {

  use StringTranslationTrait;

  public function __construct(
    protected LanguageManagerInterface $languageManager,
    protected AccountInterface $currentUser,
    TranslationInterface $string_translation,
  ) {
    $this->stringTranslation = $string_translation;
  }

  /**
   * Builds the track elements for a media element.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity, in the translation being shown.
   * @param string $field_name
   *   The caption track field.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects the cacheability of the result.
   * @param bool $include_unreviewed
   *   Whether to include unreviewed tracks. Only for the review screen, which
   *   checks the review permission first; public output never passes TRUE.
   *
   * @return list<array{attributes: \Drupal\Core\Template\Attribute, item: \Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItem, file: \Drupal\file\FileInterface, label: string, url: string}>
   *   The tracks, in field order.
   */
  public function buildTracks(FieldableEntityInterface $entity, string $field_name, CacheableMetadata $cacheability, bool $include_unreviewed = FALSE): array {
    $tracks = [];
    $items = $this->visibleItems($entity, $field_name, $cacheability);
    if ($items === NULL) {
      return [];
    }
    $defaults = [];
    foreach ($items->getTracks($include_unreviewed) as $item) {
      $file = $item->entity;
      if (!$file instanceof FileInterface || $file->getMimeType() !== 'text/vtt') {
        continue;
      }
      $cacheability->addCacheableDependency($file);
      $kind = $item->getKind();
      $label = $this->label($item);
      $url = $this->trackUrl($entity, $field_name, $file, FALSE, $cacheability);

      $values = [
        'kind' => $kind->value,
        'src' => $url,
        'label' => $label,
      ];
      $srclang = trim((string) $item->get('srclang')->getValue());
      if ($srclang !== '') {
        $values['srclang'] = $srclang;
      }
      // HTML allows one default per group; the first one marked wins. TRUE
      // renders as a bare boolean attribute.
      if ($item->get('is_default')->getValue() && !isset($defaults[$kind->defaultGroup()])) {
        $defaults[$kind->defaultGroup()] = TRUE;
        $values['default'] = TRUE;
      }
      $attributes = new Attribute($values);
      $tracks[] = [
        'attributes' => $attributes,
        'item' => $item,
        'file' => $file,
        'label' => $label,
        'url' => $url,
      ];
    }
    return $tracks;
  }

  /**
   * Gets a caption field's items when the current user may see them.
   *
   * The player formatters read this field from beside the media field they
   * render, so the caption field's own view access has to be checked here.
   */
  public function visibleItems(FieldableEntityInterface $entity, string $field_name, CacheableMetadata $cacheability): ?CaptionTrackItemList {
    if ($field_name === '' || !$entity->hasField($field_name)) {
      return NULL;
    }
    $items = $entity->get($field_name);
    if (!$items instanceof CaptionTrackItemList) {
      return NULL;
    }
    $access = $items->access('view', $this->currentUser, TRUE);
    $cacheability->addCacheableDependency($access);
    return $access->isAllowed() ? $items : NULL;
  }

  /**
   * Gets the address of a track, served with the right type and access.
   */
  public function trackUrl(FieldableEntityInterface $entity, string $field_name, FileInterface $file, bool $download, CacheableMetadata $cacheability): string {
    $generated = $this->trackRoute($entity, $field_name, $file, $download)->toString(TRUE);
    $cacheability->addCacheableDependency($generated);
    return $generated->getGeneratedUrl();
  }

  /**
   * Gets the route of a track, for links.
   */
  public function trackRoute(FieldableEntityInterface $entity, string $field_name, FileInterface $file, bool $download = FALSE): Url {
    return Url::fromRoute('captions_transcripts.track', [
      'entity_type' => $entity->getEntityTypeId(),
      'entity' => $entity->id(),
      'field_name' => $field_name,
      'file' => $file->id(),
    ], $download ? ['query' => ['download' => 1]] : []);
  }

  /**
   * Gets the label players show for a track.
   *
   * A track without its own label is named from its language and kind, so a
   * player's menu never lists two unnamed "English" entries.
   */
  public function label(CaptionTrackItem $item): string {
    $label = trim((string) $item->get('label')->getValue());
    if ($label !== '') {
      return $label;
    }
    $language = $this->languageName((string) $item->get('srclang')->getValue());
    return (string) match ($item->getKind()) {
      TrackKind::Captions => $this->t('@language captions', ['@language' => $language]),
      TrackKind::Subtitles => $this->t('@language subtitles', ['@language' => $language]),
      TrackKind::Descriptions => $this->t('@language descriptions', ['@language' => $language]),
      TrackKind::Chapters => $this->t('@language chapters', ['@language' => $language]),
    };
  }

  /**
   * Gets a language's name from its tag, falling back to the tag itself.
   */
  public function languageName(string $tag): string {
    $tag = trim($tag);
    if ($tag === '') {
      return (string) $this->t('Unknown language');
    }
    $lower = strtolower($tag);
    foreach ($this->languageManager->getLanguages() as $langcode => $language) {
      if (strtolower((string) $langcode) === $lower) {
        return $language->getName();
      }
    }
    $standard = $this->languageManager::getStandardLanguageList();
    if (isset($standard[$lower][0])) {
      return (string) $standard[$lower][0];
    }
    $primary = strtolower(explode('-', $lower, 2)[0]);
    if (isset($standard[$primary][0])) {
      return $standard[$primary][0] . ' (' . $tag . ')';
    }
    return $tag;
  }

  /**
   * Gets a key that ties a transcript to its media element on the page.
   */
  public static function mediaKey(FieldableEntityInterface $entity): string {
    return $entity->getEntityTypeId() . '-' . $entity->id();
  }

}
