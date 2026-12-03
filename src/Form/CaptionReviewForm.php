<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Form;

use Drupal\captions_transcripts\CaptionFileLoader;
use Drupal\captions_transcripts\CaptionTrackLocator;
use Drupal\captions_transcripts\CaptionTrackRenderer;
use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItem;
use Drupal\captions_transcripts\ProblemFormatter;
use Drupal\captions_transcripts\WebVtt\Timestamp;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableEntityBundleInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Template\Attribute;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists a media item's caption tracks for review, with a draft preview.
 *
 * Services are protected, not readonly: the form is cached between requests
 * and must survive serialization.
 */
class CaptionReviewForm extends FormBase {

  /**
   * Builds tracks and labels.
   */
  protected CaptionTrackRenderer $trackRenderer;

  /**
   * Finds tracks by file.
   */
  protected CaptionTrackLocator $locator;

  /**
   * Parses caption files.
   */
  protected CaptionFileLoader $loader;

  /**
   * Formats WebVTT problems.
   */
  protected ProblemFormatter $problemFormatter;

  /**
   * Loads and saves media.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The time service, for revision timestamps.
   */
  protected TimeInterface $time;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = new static();
    $form->trackRenderer = $container->get(CaptionTrackRenderer::class);
    $form->locator = $container->get(CaptionTrackLocator::class);
    $form->loader = $container->get(CaptionFileLoader::class);
    $form->problemFormatter = $container->get(ProblemFormatter::class);
    $form->entityTypeManager = $container->get('entity_type.manager');
    $form->time = $container->get('datetime.time');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'captions_transcripts_review';
  }

  /**
   * Gets the page title.
   */
  public function title(MediaInterface $media): TranslatableMarkup {
    return $this->t('Captions for %media', ['%media' => (string) $media->label()]);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\media\MediaInterface|null $media
   *   The media item.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?MediaInterface $media = NULL): array {
    if (!$media instanceof MediaInterface) {
      return $form;
    }
    $form_state->set('media_id', $media->id());
    $cacheability = CacheableMetadata::createFromObject($media);
    $form['#attributes']['class'][] = 'captions-transcripts-review';
    $form['#attached']['library'][] = 'captions_transcripts/admin';

    $form['intro'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Visitors only get reviewed tracks. Play the media with each track waiting for review, correct its cues if needed, then mark it reviewed.'),
    ];

    $fields = $this->locator->captionFields($media);
    $tracks = [];
    foreach ($fields as $field_name) {
      foreach ($this->trackRenderer->buildTracks($media, $field_name, $cacheability, TRUE) as $track) {
        $tracks[] = ['field' => $field_name] + $track;
      }
    }

    // With no tracks there is nothing to preview.
    $form['preview'] = $tracks === [] ? [] : $this->preview($media, $tracks, $cacheability);

    if ($tracks === []) {
      $form['empty'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('This media item has no caption tracks yet. Upload one on the <a href=":edit">edit form</a>.', [
          ':edit' => $media->toUrl('edit-form')->toString(),
        ]),
      ];
    }
    else {
      $form['tracks'] = [
        '#type' => 'table',
        '#attributes' => ['class' => ['captions-transcripts-admin-table']],
        '#caption' => $this->t('Caption tracks'),
        '#header' => [
          ['data' => $this->t('Track'), 'scope' => 'col'],
          ['data' => $this->t('Kind'), 'scope' => 'col'],
          ['data' => $this->t('Language'), 'scope' => 'col'],
          ['data' => $this->t('Status'), 'scope' => 'col'],
          ['data' => $this->t('Cues'), 'scope' => 'col'],
          ['data' => $this->t('Problems'), 'scope' => 'col'],
          ['data' => $this->t('Operations'), 'scope' => 'col'],
        ],
      ];
      foreach ($tracks as $index => $track) {
        $form['tracks'][$index] = $this->trackRow($media, $track['field'], $track['item'], $track['file'], $track['label']);
      }
    }

    $cacheability->applyTo($form);
    return $form;
  }

  /**
   * Builds the player preview with every track, drafts included.
   *
   * @param \Drupal\media\MediaInterface $media
   *   The media item.
   * @param list<array<string, mixed>> $tracks
   *   The tracks from CaptionTrackRenderer::buildTracks().
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects what the preview depends on.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function preview(MediaInterface $media, array $tracks, CacheableMetadata $cacheability): array {
    $source = $media->getSource();
    $plugin = $source->getPluginId();
    if (!in_array($plugin, ['video_file', 'audio_file'], TRUE)) {
      return [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('This media plays in its provider’s player, which cannot load tracks from this site. Check each track against the media on the provider’s site.'),
      ];
    }
    $field_name = $source->getConfiguration()['source_field'] ?? '';
    $files = [];
    foreach ($media->get($field_name) as $item) {
      $file = $item->entity ?? NULL;
      if ($file instanceof FileInterface) {
        $cacheability->addCacheableDependency($file);
        $files[] = [
          'file' => $file,
          'source_attributes' => new Attribute([
            'src' => $file->createFileUrl(),
            'type' => $file->getMimeType(),
          ]),
        ];
      }
    }
    if ($files === []) {
      return [];
    }
    $attributes = new Attribute([
      'controls' => 'controls',
      'preload' => 'metadata',
      'data-captions-transcripts-media' => CaptionTrackRenderer::mediaKey($media),
      'class' => ['captions-transcripts-review__player'],
    ]);
    if ($plugin === 'video_file') {
      $attributes->setAttribute('width', '640');
    }
    return [
      '#type' => 'details',
      '#title' => $this->t('Preview with all tracks'),
      '#open' => TRUE,
      'player' => [
        '#theme' => $plugin === 'video_file' ? 'captions_transcripts_video' : 'captions_transcripts_audio',
        '#attributes' => $attributes,
        '#files' => $files,
        '#tracks' => $tracks,
      ],
      'note' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Choose a track from the player’s captions menu. Tracks waiting for review appear here only.'),
      ],
    ];
  }

  /**
   * Builds the table row of one track.
   *
   * @return array<string, mixed>
   *   The row.
   */
  protected function trackRow(MediaInterface $media, string $field_name, CaptionTrackItem $item, FileInterface $file, string $label): array {
    $result = $this->loader->parse($file);
    $span = $result->span();
    $cues = $span === NULL
      ? $this->t('None')
      : $this->formatPlural(count($result->cues), '1 cue, @start to @end', '@count cues, @start to @end', [
        '@start' => Timestamp::formatClock($span[0]),
        // Rounded up, so a cue that ends half a second in does not read "0:00".
        '@end' => Timestamp::formatClock(intdiv($span[1] + 999, 1000) * 1000),
      ]);

    $problems = ['#markup' => $this->t('None')];
    if ($result->errorCount + $result->warningCount > 0) {
      $problems = [
        '#type' => 'details',
        '#title' => $this->t('Errors: @errors. Warnings: @warnings.', [
          '@errors' => $result->errorCount,
          '@warnings' => $result->warningCount,
        ]),
        'list' => [
          '#theme' => 'item_list',
          '#items' => $this->problemFormatter->formatResult($result, 20),
        ],
      ];
    }

    $key = $field_name . '-' . $file->id();
    $reviewed = $item->isReviewed();
    $row = [
      'track' => ['#plain_text' => $label],
      'kind' => ['#markup' => $item->getKind()->label()],
      'language' => [
        '#plain_text' => $this->t('@language (@tag)', [
          '@language' => $this->trackRenderer->languageName((string) $item->get('srclang')->getValue()),
          '@tag' => (string) $item->get('srclang')->getValue(),
        ]),
      ],
      'status' => [
        '#markup' => $reviewed ? $this->t('Reviewed: shown to visitors') : $this->t('Waiting for review: hidden from visitors'),
      ],
      'cues' => ['#markup' => $cues],
      'problems' => $problems,
      'operations' => [
        'toggle' => [
          '#type' => 'submit',
          '#name' => 'toggle-' . $key,
          '#value' => $reviewed ? $this->t('Mark as waiting for review') : $this->t('Mark as reviewed'),
          '#caption_track' => ['field' => $field_name, 'fid' => (int) $file->id(), 'reviewed' => !$reviewed],
          '#submit' => ['::toggleReviewed'],
          '#limit_validation_errors' => [],
          '#attributes' => [
            // The visible text comes first, so voice control users can say
            // what they see (WCAG 2.5.3).
            'aria-label' => $reviewed
              ? $this->t('Mark as waiting for review: @track', ['@track' => $label])
              : $this->t('Mark as reviewed: @track', ['@track' => $label]),
          ],
        ],
        // A block of its own, so a narrow column never breaks the link
        // in two beside the button.
        'edit' => [
          '#type' => 'container',
          '#weight' => 2,
          'link' => Link::fromTextAndUrl(
            $this->t('Edit cues'),
            Url::fromRoute('entity.media.captions_edit', [
              'media' => $media->id(),
              'field_name' => $field_name,
              'file' => $file->id(),
            ], [
              'attributes' => ['aria-label' => $this->t('Edit cues: @track', ['@track' => $label])],
            ]),
          )->toRenderable(),
        ],
      ],
    ];
    if (!$reviewed && !$result->isValid()) {
      // A track with errors would play with cues missing; fix it first.
      $row['operations']['toggle']['#disabled'] = TRUE;
      $row['operations']['toggle_note'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#weight' => 1,
        '#value' => $this->t('Fix the errors before marking this track reviewed.'),
      ];
    }
    return $row;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Every action has its own submit handler.
  }

  /**
   * Submit handler: marks a track reviewed or waiting for review.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function toggleReviewed(array &$form, FormStateInterface $form_state): void {
    $trigger = $form_state->getTriggeringElement();
    $target = $trigger['#caption_track'] ?? NULL;
    $media = $this->entityTypeManager->getStorage('media')->load($form_state->get('media_id'));
    if (!is_array($target) || !$media instanceof MediaInterface) {
      return;
    }
    $file = $this->entityTypeManager->getStorage('file')->load($target['fid']);
    if (!$file instanceof FileInterface) {
      return;
    }
    // The latest revision, as on the screen: saving a copy of the published
    // revision would put a pending draft's changes out of date.
    $latest = $this->locator->latestRevision($media);
    $host = $latest instanceof MediaInterface ? $latest : $media;
    $item = $this->locator->findItem($host, $target['field'], $file);
    if ($item === NULL) {
      $this->messenger()->addError($this->t('That track is no longer on this media item.'));
      return;
    }
    if ($target['reviewed'] && !$this->loader->parse($file)->isValid()) {
      $this->messenger()->addError($this->t('Fix the errors in this track before marking it reviewed.'));
      return;
    }

    $item->set('reviewed', (bool) $target['reviewed']);
    $label = $this->trackRenderer->label($item);
    $translation = $item->getEntity();
    if ($translation instanceof MediaInterface) {
      $host = $translation;
    }
    $message = $target['reviewed']
      ? $this->t('Caption track %track marked reviewed.', ['%track' => $label])
      : $this->t('Caption track %track marked as waiting for review.', ['%track' => $label]);
    $this->saveWithRevision($host, (string) $message);

    if (!$host->isDefaultRevision()) {
      $this->messenger()->addStatus(static::pendingDraftMessage($label));
      return;
    }
    $this->messenger()->addStatus($target['reviewed']
      ? $this->t('%track is now available to visitors.', ['%track' => $label])
      : $this->t('%track is hidden from visitors until it is reviewed again.', ['%track' => $label]));
  }

  /**
   * Gets the message for a change saved in a pending draft.
   *
   * Under content moderation the change waits with the rest of the draft,
   * so telling the reviewer that visitors now see it would be wrong.
   */
  public static function pendingDraftMessage(string $label): TranslatableMarkup {
    return new TranslatableMarkup('Saved %track in the latest draft of this media item. Visitors keep the published version until that draft is published.', ['%track' => $label]);
  }

  /**
   * Saves media, in a new revision when its type asks for one.
   */
  protected function saveWithRevision(MediaInterface $media, string $log): void {
    $type = $media->bundle->entity;
    if ($type instanceof RevisionableEntityBundleInterface && $type->shouldCreateNewRevision()) {
      $media->setNewRevision(TRUE);
      $media->setRevisionLogMessage($log);
      $media->setRevisionUserId((int) $this->currentUser()->id());
      $media->setRevisionCreationTime($this->time->getRequestTime());
    }
    $media->save();
  }

}
