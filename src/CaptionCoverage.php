<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts;

use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItemList;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\AlterableInterface;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Session\AccountInterface;
use Drupal\media\MediaInterface;
use Drupal\media\MediaTypeInterface;

/**
 * Works out which media have reviewed captions, drafts, or nothing.
 *
 * "Complete" means at least one reviewed captions or subtitles track, which
 * is what WCAG 1.2.2 needs for video and what a transcript is built from for
 * audio. Queries run in SQL so the report pages through any number of media.
 */
class CaptionCoverage {

  /**
   * A media item with at least one reviewed captions or subtitles track.
   */
  public const COMPLETE = 'complete';

  /**
   * A media item with tracks, none of them reviewed captions or subtitles.
   */
  public const DRAFT = 'draft';

  /**
   * A media item without any track.
   */
  public const MISSING = 'missing';

  /**
   * The query tag that QueryHooks alters.
   */
  public const QUERY_TAG = 'captions_transcripts_coverage';

  /**
   * Media sources whose media need captions or a transcript.
   */
  public const TIME_BASED_SOURCES = ['video_file', 'audio_file', 'oembed:video'];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected EntityDisplayRepositoryInterface $displayRepository,
    protected Connection $database,
    protected AccountInterface $currentUser,
  ) {}

  /**
   * Gets the caption track fields of each media type.
   *
   * @return array<string, list<string>>
   *   Field names keyed by media type ID; types without one are left out.
   */
  public function captionFieldsByType(): array {
    $fields = [];
    foreach ($this->entityFieldManager->getFieldMapByFieldType('caption_track')['media'] ?? [] as $field_name => $info) {
      foreach ($info['bundles'] as $bundle) {
        $fields[$bundle][] = (string) $field_name;
      }
    }
    ksort($fields);
    return $fields;
  }

  /**
   * Gets the media types whose media are time-based.
   *
   * @return array<string, \Drupal\media\MediaTypeInterface>
   *   Media types keyed by ID.
   */
  public function timeBasedTypes(): array {
    $types = [];
    foreach ($this->entityTypeManager->getStorage('media_type')->loadMultiple() as $id => $type) {
      if (in_array($type->getSource()->getPluginId(), self::TIME_BASED_SOURCES, TRUE)) {
        $types[(string) $id] = $type;
      }
    }
    return $types;
  }

  /**
   * Gets the status of one media item.
   */
  public function status(MediaInterface $media): string {
    $has_tracks = FALSE;
    foreach ($this->captionFieldsByType()[$media->bundle()] ?? [] as $field_name) {
      foreach ($media->getTranslationLanguages() as $langcode => $language) {
        $items = $media->getTranslation($langcode)->get($field_name);
        if (!$items instanceof CaptionTrackItemList) {
          continue;
        }
        foreach ($items->getTracks(TRUE) as $track) {
          $has_tracks = TRUE;
          if ($track->isReviewed() && $track->getKind()->isSpoken()) {
            return self::COMPLETE;
          }
        }
      }
    }
    return $has_tracks ? self::DRAFT : self::MISSING;
  }

  /**
   * Builds an entity query over the media of types that have caption fields.
   *
   * @param string|null $status
   *   One of the status constants, or NULL for every status.
   * @param list<string> $types
   *   Media type IDs to limit to; empty for every type with a caption field.
   * @param bool $access_check
   *   Whether to limit to media the current user may view. Only command-line
   *   tools, which run as nobody in particular, pass FALSE.
   */
  public function query(?string $status = NULL, array $types = [], bool $access_check = TRUE): ?QueryInterface {
    $fields = $this->captionFieldsByType();
    $types = $types === [] ? array_keys($fields) : array_values(array_intersect($types, array_keys($fields)));
    if ($types === []) {
      return NULL;
    }
    $query = $this->entityTypeManager->getStorage('media')->getQuery()
      ->accessCheck($access_check)
      ->condition('bundle', $types, 'IN')
      ->sort('changed', 'DESC')
      ->sort('mid', 'DESC');
    if ($access_check) {
      $this->restrictToViewable($query);
    }
    if ($status !== NULL) {
      $query->addTag(self::QUERY_TAG)->addMetaData(self::QUERY_TAG, $status);
    }
    return $query;
  }

  /**
   * Limits a media query to what the current user may view.
   *
   * Media has no query access of its own, so the rules of its access
   * handler are repeated here: published media need "view media", and
   * unpublished media "view own unpublished media" and ownership, unless
   * the user administers media.
   */
  protected function restrictToViewable(QueryInterface $query): void {
    if ($this->currentUser->hasPermission('administer media')) {
      return;
    }
    $viewable = $query->orConditionGroup();
    if ($this->currentUser->hasPermission('view media')) {
      $viewable->condition('status', 1);
    }
    if ($this->currentUser->isAuthenticated() && $this->currentUser->hasPermission('view own unpublished media')) {
      $viewable->condition($query->andConditionGroup()
        ->condition('status', 0)
        ->condition('uid', $this->currentUser->id()));
    }
    if ($viewable->count() === 0) {
      // Nothing is viewable; no media ID is below zero.
      $query->condition('mid', 0, '<');
      return;
    }
    $query->condition($viewable);
  }

  /**
   * Counts the media in each status.
   *
   * @param bool $access_check
   *   Whether to count only media the current user may view.
   *
   * @return array<string, int>
   *   Counts keyed by status.
   */
  public function counts(bool $access_check = TRUE): array {
    $counts = [];
    foreach ([self::COMPLETE, self::DRAFT, self::MISSING] as $status) {
      $query = $this->query($status, [], $access_check);
      $counts[$status] = $query === NULL ? 0 : (int) $query->count()->execute();
    }
    return $counts;
  }

  /**
   * Counts media of time-based types that have no caption field at all.
   *
   * Such media can never have captions, so they belong in no status of
   * counts(); a deploy gate that ignored them would pass a site whose video
   * type was never set up.
   */
  public function unconfiguredCount(): int {
    $fields = $this->captionFieldsByType();
    $bundles = array_values(array_diff(array_keys($this->timeBasedTypes()), array_keys($fields)));
    if ($bundles === []) {
      return 0;
    }
    return (int) $this->entityTypeManager->getStorage('media')->getQuery()
      ->accessCheck(FALSE)
      ->condition('bundle', $bundles, 'IN')
      ->count()
      ->execute();
  }

  /**
   * Narrows a tagged media query to one status.
   *
   * Called from hook_query_TAG_alter() with the SQL behind query(). Each
   * caption field has its own table, so the status is an EXISTS test per
   * field, OR-ed together.
   */
  public function alterQuery(AlterableInterface $query): void {
    if (!$query instanceof SelectInterface) {
      return;
    }
    $status = $query->getMetaData(self::QUERY_TAG);
    $storage = $this->entityTypeManager->getStorage('media');
    $mapping = $storage->getTableMapping();
    if (!$mapping instanceof DefaultTableMapping) {
      return;
    }
    $definitions = $this->entityFieldManager->getFieldStorageDefinitions('media');
    $id_key = (string) $storage->getEntityType()->getKey('id');
    $tables = [];
    foreach (array_keys($this->entityFieldManager->getFieldMapByFieldType('caption_track')['media'] ?? []) as $field_name) {
      if (isset($definitions[$field_name])) {
        $definition = $definitions[$field_name];
        $tables[] = [
          $mapping->getDedicatedDataTableName($definition),
          $mapping->getFieldColumnName($definition, 'kind'),
          $mapping->getFieldColumnName($definition, 'reviewed'),
        ];
      }
    }
    if ($tables === []) {
      return;
    }

    if ($status === self::COMPLETE) {
      $group = $query->orConditionGroup();
      foreach ($tables as $table) {
        $group->exists($this->trackSubquery($table, $id_key, TRUE));
      }
      $query->condition($group);
    }
    elseif ($status === self::DRAFT) {
      $has_tracks = $query->orConditionGroup();
      foreach ($tables as $table) {
        $has_tracks->exists($this->trackSubquery($table, $id_key, FALSE));
        $query->notExists($this->trackSubquery($table, $id_key, TRUE));
      }
      $query->condition($has_tracks);
    }
    elseif ($status === self::MISSING) {
      foreach ($tables as $table) {
        $query->notExists($this->trackSubquery($table, $id_key, FALSE));
      }
    }
  }

  /**
   * Builds "this media item has a track" as a correlated subquery.
   *
   * @param array{0: string, 1: string, 2: string} $table
   *   The field table, its kind column and its reviewed column.
   * @param string $id_key
   *   The media ID column of the base table.
   * @param bool $reviewed_spoken
   *   Whether only reviewed captions or subtitles tracks count.
   */
  protected function trackSubquery(array $table, string $id_key, bool $reviewed_spoken): SelectInterface {
    [$name, $kind, $reviewed] = $table;
    $subquery = $this->database->select($name, 't')
      ->condition('t.deleted', 0);
    $subquery->where('[t].[entity_id] = [base_table].[' . $id_key . ']');
    if ($reviewed_spoken) {
      $subquery->condition('t.' . $reviewed, 1)
        ->condition('t.' . $kind, [TrackKind::Captions->value, TrackKind::Subtitles->value], 'IN');
    }
    $subquery->addExpression('1');
    return $subquery;
  }

  /**
   * Finds configuration that stops captions reaching people.
   *
   * @return list<array{type: string, media_type: string, field: string}>
   *   Problems: "no_field" (a time-based media type with no caption field),
   *   "public_storage" (a caption field storing drafts in public files) and
   *   "not_output" (a caption field the default display never outputs).
   */
  public function configurationProblems(): array {
    $problems = [];
    $fields = $this->captionFieldsByType();
    $storages = $this->entityFieldManager->getFieldStorageDefinitions('media');
    foreach ($this->timeBasedTypes() as $id => $type) {
      if (!isset($fields[$id])) {
        $problems[] = ['type' => 'no_field', 'media_type' => $id, 'field' => ''];
        continue;
      }
      foreach ($fields[$id] as $field_name) {
        if (isset($storages[$field_name]) && $storages[$field_name]->getSetting('uri_scheme') === 'public') {
          $problems[] = ['type' => 'public_storage', 'media_type' => $id, 'field' => $field_name];
        }
      }
      if (!$this->displayOutputsCaptions($type, $fields[$id])) {
        $problems[] = ['type' => 'not_output', 'media_type' => $id, 'field' => $fields[$id][0]];
      }
    }
    return $problems;
  }

  /**
   * Whether a media type's default display outputs its captions somehow.
   *
   * File sources need the captioned player formatter pointing at a caption
   * field. Remote video cannot take tracks, so there the caption field
   * itself must be shown, as a transcript or as file links.
   *
   * @param \Drupal\media\MediaTypeInterface $type
   *   The media type.
   * @param list<string> $caption_fields
   *   Its caption fields.
   */
  protected function displayOutputsCaptions(MediaTypeInterface $type, array $caption_fields): bool {
    $display = $this->displayRepository->getViewDisplay('media', (string) $type->id());
    foreach ($caption_fields as $field_name) {
      if ($display->getComponent($field_name) !== NULL) {
        return TRUE;
      }
    }
    $source_field = $type->getSource()->getConfiguration()['source_field'] ?? '';
    $component = $source_field !== '' ? $display->getComponent($source_field) : NULL;
    return is_array($component)
      && in_array($component['type'] ?? '', ['captions_transcripts_video', 'captions_transcripts_audio'], TRUE)
      && in_array($component['settings']['caption_field'] ?? '', $caption_fields, TRUE);
  }

}
