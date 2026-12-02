<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Controller;

use Drupal\captions_transcripts\CaptionCoverage;
use Drupal\captions_transcripts\CaptionTrackRenderer;
use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItemList;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Link;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\media\MediaInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Lists media by caption status: reviewed, waiting for review, or none.
 */
final class CoverageReportController implements ContainerInjectionInterface {

  use AutowireTrait;
  use StringTranslationTrait;

  /**
   * Rows per page.
   */
  private const PAGE_SIZE = 50;

  public function __construct(
    protected CaptionCoverage $coverage,
    protected CaptionTrackRenderer $trackRenderer,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * Builds the report.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function report(Request $request): array {
    $build = [
      '#attached' => ['library' => ['captions_transcripts/admin']],
      '#cache' => [
        'tags' => ['media_list', 'config:field_config_list', 'config:media_type_list'],
        'contexts' => ['url.query_args:status', 'url.query_args.pagers:0', 'user.permissions'],
      ],
    ];
    $fields = $this->coverage->captionFieldsByType();
    if ($fields === []) {
      $build['empty'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('No media type has a caption track field yet. Add a "Caption track" field to your video and audio media types to start.'),
      ];
      return $build;
    }

    $statuses = $this->statusLabels();
    $status = (string) $request->query->get('status', '');
    if (!isset($statuses[$status])) {
      $status = '';
    }
    $counts = $this->coverage->counts();

    $build['filters'] = $this->filters($status, $counts);

    $query = $this->coverage->query($status === '' ? NULL : $status);
    $ids = $query === NULL ? [] : $query->pager(self::PAGE_SIZE)->execute();
    $ids = is_array($ids) ? $ids : [];
    $media = $this->entityTypeManager->getStorage('media')->loadMultiple($ids);

    $cacheability = CacheableMetadata::createFromRenderArray($build);
    $rows = [];
    foreach ($media as $item) {
      $cacheability->addCacheableDependency($item);
      $rows[] = $this->row($item, $fields[$item->bundle()] ?? [], $cacheability);
    }
    $build['table'] = [
      '#type' => 'table',
      '#attributes' => ['class' => ['captions-transcripts-admin-table']],
      '#caption' => $status === ''
        ? $this->t('All media with a caption field, most recently changed first')
        : $this->t('Media: @status', ['@status' => $statuses[$status]]),
      '#header' => [
        ['data' => $this->t('Media'), 'scope' => 'col'],
        ['data' => $this->t('Type'), 'scope' => 'col'],
        ['data' => $this->t('Captions'), 'scope' => 'col'],
        ['data' => $this->t('Tracks'), 'scope' => 'col'],
        ['data' => $this->t('Updated'), 'scope' => 'col'],
        ['data' => $this->t('Operations'), 'scope' => 'col'],
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No media in this list.'),
    ];
    $build['pager'] = ['#type' => 'pager'];
    $cacheability->applyTo($build);
    return $build;
  }

  /**
   * Gets the human-readable status names.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Labels keyed by status; the empty key is "all".
   */
  protected function statusLabels(): array {
    return [
      '' => $this->t('All'),
      CaptionCoverage::MISSING => $this->t('No captions'),
      CaptionCoverage::DRAFT => $this->t('Waiting for review'),
      CaptionCoverage::COMPLETE => $this->t('Reviewed captions'),
    ];
  }

  /**
   * Builds the status filter links, with counts.
   *
   * @param string $active
   *   The status being shown.
   * @param array<string, int> $counts
   *   Media counts by status.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function filters(string $active, array $counts): array {
    $links = [];
    $total = array_sum($counts);
    foreach ($this->statusLabels() as $status => $label) {
      $count = $status === '' ? $total : $counts[$status];
      $options = $status === '' ? [] : ['query' => ['status' => $status]];
      $attributes = [];
      if ($status === $active) {
        $attributes['aria-current'] = 'page';
        $attributes['class'][] = 'is-active';
      }
      $links[] = Link::fromTextAndUrl(
        $this->t('@label (@count)', ['@label' => $label, '@count' => $count]),
        Url::fromRoute('captions_transcripts.report', [], $options + ['attributes' => $attributes]),
      )->toRenderable();
    }
    return [
      '#type' => 'html_tag',
      '#tag' => 'nav',
      '#attributes' => ['aria-label' => $this->t('Caption status')],
      'list' => [
        '#theme' => 'item_list',
        '#items' => $links,
        '#attributes' => ['class' => ['captions-transcripts-report__filters', 'inline']],
      ],
    ];
  }

  /**
   * Builds one table row.
   *
   * @param \Drupal\media\MediaInterface $media
   *   The media item.
   * @param list<string> $fields
   *   Its caption fields.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects what the row depends on.
   *
   * @return array<int, mixed>
   *   The row cells.
   */
  protected function row(MediaInterface $media, array $fields, CacheableMetadata $cacheability): array {
    // The query applies core's view rules. A module that restricts media
    // further in hook_media_access() cannot be seen from SQL, so each row
    // is checked too; a row the user may not view keeps its place in the
    // counts and the pager, but shows nothing about the media item.
    $view = $media->access('view', NULL, TRUE);
    $cacheability->addCacheableDependency($view);
    if (!$view->isAllowed()) {
      return [
        ['data' => ['#markup' => $this->t('Media item you cannot view')]],
        $media->bundle->entity?->label() ?? $media->bundle(),
        $this->statusLabels()[$this->coverage->status($media)],
        '',
        '',
        '',
      ];
    }

    $review = Url::fromRoute('entity.media.captions_review', ['media' => $media->id()]);
    $review_access = $review->access(NULL, TRUE);
    $cacheability->addCacheableDependency($review_access);

    // A draft's label belongs to the people who review drafts; anyone else
    // who may open this report sees only how many are waiting.
    $tracks = [];
    $waiting = 0;
    foreach ($fields as $field_name) {
      $items = $media->get($field_name);
      if (!$items instanceof CaptionTrackItemList) {
        continue;
      }
      foreach ($items->getTracks(TRUE) as $track) {
        if ($track->isReviewed()) {
          $tracks[] = $this->t('@label (reviewed)', ['@label' => $this->trackRenderer->label($track)]);
        }
        elseif ($review_access->isAllowed()) {
          $tracks[] = $this->t('@label (waiting for review)', ['@label' => $this->trackRenderer->label($track)]);
        }
        else {
          $waiting++;
        }
      }
    }
    if ($waiting > 0) {
      $tracks[] = $this->formatPlural($waiting, '1 track waiting for review', '@count tracks waiting for review');
    }
    $status = $this->coverage->status($media);
    $update = $media->access('update', NULL, TRUE);
    $cacheability->addCacheableDependency($update);
    $name = $update->isAllowed()
      ? Link::fromTextAndUrl($media->label() ?? '', $media->toUrl('edit-form'))->toRenderable()
      : ['#plain_text' => $media->label() ?? ''];

    $operations = [];
    if ($review_access->isAllowed()) {
      $operations['review'] = ['title' => $this->t('Review captions'), 'url' => $review];
    }

    return [
      ['data' => $name],
      $media->bundle->entity?->label() ?? $media->bundle(),
      $this->statusLabels()[$status],
      ['data' => $tracks === [] ? ['#markup' => $this->t('None')] : ['#theme' => 'item_list', '#items' => $tracks]],
      $this->dateFormatter->format((int) $media->getChangedTime(), 'short'),
      ['data' => ['#type' => 'operations', '#links' => $operations]],
    ];
  }

}
