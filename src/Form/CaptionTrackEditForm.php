<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Form;

use Drupal\captions_transcripts\CaptionFileLoader;
use Drupal\captions_transcripts\CaptionTrackLocator;
use Drupal\captions_transcripts\CaptionTrackRenderer;
use Drupal\captions_transcripts\ProblemFormatter;
use Drupal\captions_transcripts\WebVtt\WebVttParser;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableEntityBundleInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\file\FileRepositoryInterface;
use Drupal\media\MediaInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Edits the cues of one caption track as WebVTT text.
 *
 * Saving writes a new file and points the track at it, so earlier revisions
 * keep the captions they had. Services are protected, not readonly, so the
 * cached form survives serialization.
 */
class CaptionTrackEditForm extends FormBase {

  /**
   * Finds tracks by file.
   */
  protected CaptionTrackLocator $locator;

  /**
   * Reads caption files.
   */
  protected CaptionFileLoader $loader;

  /**
   * Formats WebVTT problems.
   */
  protected ProblemFormatter $problemFormatter;

  /**
   * Gives tracks their labels.
   */
  protected CaptionTrackRenderer $trackRenderer;

  /**
   * Loads entities.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * Writes the new file.
   */
  protected FileRepositoryInterface $fileRepository;

  /**
   * Prepares the destination directory.
   */
  protected FileSystemInterface $fileSystem;

  /**
   * The time service, for revision timestamps.
   */
  protected TimeInterface $time;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = new static();
    $form->locator = $container->get(CaptionTrackLocator::class);
    $form->loader = $container->get(CaptionFileLoader::class);
    $form->problemFormatter = $container->get(ProblemFormatter::class);
    $form->trackRenderer = $container->get(CaptionTrackRenderer::class);
    $form->entityTypeManager = $container->get('entity_type.manager');
    $form->fileRepository = $container->get('file.repository');
    $form->fileSystem = $container->get('file_system');
    $form->time = $container->get('datetime.time');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'captions_transcripts_track_edit';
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
   * @param string $field_name
   *   The caption field.
   * @param \Drupal\file\FileInterface|null $file
   *   The track file.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?MediaInterface $media = NULL, string $field_name = '', ?FileInterface $file = NULL): array {
    if (!$media instanceof MediaInterface || !$file instanceof FileInterface) {
      return $form;
    }
    $form_state->set('target', [
      'media' => $media->id(),
      'field' => $field_name,
      'fid' => $file->id(),
    ]);
    $item = $this->locator->findItem($media, $field_name, $file)
      ?? (($latest = $this->locator->latestRevision($media)) ? $this->locator->findItem($latest, $field_name, $file) : NULL);
    $label = $item !== NULL ? $this->trackRenderer->label($item) : (string) $file->getFilename();

    $form['#title'] = $this->t('Edit cues: %track', ['%track' => $label]);
    $form['help'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Each cue is a timing line such as <code>00:00:01.000 --&gt; 00:00:04.000</code> followed by its text, with a blank line between cues. Where the media type creates revisions, saving keeps the old version in an earlier revision of the media.'),
    ];

    $result = $this->loader->parse($file);
    if ($result->errorCount + $result->warningCount > 0) {
      $form['problems'] = [
        '#type' => 'details',
        '#title' => $this->t('Problems in the saved file. Errors: @errors. Warnings: @warnings.', [
          '@errors' => $result->errorCount,
          '@warnings' => $result->warningCount,
        ]),
        '#open' => $result->errorCount > 0,
        'list' => [
          '#theme' => 'item_list',
          '#items' => $this->problemFormatter->formatResult($result, 50),
        ],
      ];
    }

    if ($item?->isReviewed()) {
      $form['reviewed_note'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#attributes' => ['role' => 'status'],
        '#value' => $this->t('This track is reviewed, so visitors can see it. <strong>Save</strong> keeps it live and your changes reach visitors at once. To check them first, use <strong>Save and mark as waiting for review</strong>.'),
      ];
    }
    $form['webvtt'] = [
      '#type' => 'textarea',
      '#title' => $this->t('WebVTT'),
      '#default_value' => $this->loader->read($file) ?? '',
      '#rows' => 24,
      '#required' => TRUE,
      '#attributes' => [
        'class' => ['captions-transcripts-editor'],
        'spellcheck' => 'true',
        'lang' => (string) ($item?->get('srclang')->getValue() ?? ''),
      ],
    ];

    $form['actions'] = ['#type' => 'actions'];
    // Whether saving keeps the track's review state, sets it, or clears it.
    $form['actions']['save'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save'),
      '#review_state' => 'keep',
    ];
    if ($item?->isReviewed()) {
      $form['actions']['save_draft'] = [
        '#type' => 'submit',
        '#value' => $this->t('Save and mark as waiting for review'),
        '#review_state' => 'draft',
      ];
    }
    else {
      $form['actions']['save_review'] = [
        '#type' => 'submit',
        '#value' => $this->t('Save and mark reviewed'),
        '#review_state' => 'reviewed',
      ];
    }
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Cancel'),
      '#url' => Url::fromRoute('entity.media.captions_review', ['media' => $media->id()]),
      '#attributes' => ['class' => ['button']],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $data = $this->normalize((string) $form_state->getValue('webvtt'));
    $result = (new WebVttParser())->parse($data);
    if ($result->isValid()) {
      return;
    }
    // The first problem marks the text area; the rest are listed with it.
    foreach ($this->problemFormatter->formatResult($result, 10, TRUE) as $index => $message) {
      $form_state->setErrorByName($index === 0 ? 'webvtt' : 'webvtt_problem_' . $index, $message);
    }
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
    $target = $form_state->get('target');
    $media = $this->entityTypeManager->getStorage('media')->load($target['media']);
    $old_file = $this->entityTypeManager->getStorage('file')->load($target['fid']);
    if (!$media instanceof MediaInterface || !$old_file instanceof FileInterface) {
      return;
    }
    // The latest revision, as on the screen: saving a copy of the published
    // revision would put a pending draft's changes out of date.
    $item = $this->locator->findItem($this->locator->latestRevision($media) ?? $media, $target['field'], $old_file);
    if ($item === NULL) {
      $this->messenger()->addError($this->t('That track is no longer on this media item.'));
      return;
    }

    $data = $this->normalize((string) $form_state->getValue('webvtt'));
    $directory = $this->fileSystem->dirname((string) $old_file->getFileUri());
    $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    $name = preg_replace('/\.vtt$/i', '', (string) $old_file->getFilename()) . '.vtt';
    $new_file = $this->fileRepository->writeData($data, $directory . '/' . $name, FileExists::Rename);
    $new_file->setMimeType('text/vtt');
    $new_file->save();

    $item->set('target_id', $new_file->id());
    $state = $form_state->getTriggeringElement()['#review_state'] ?? 'keep';
    $reviewed = match ($state) {
      'reviewed' => TRUE,
      'draft' => FALSE,
      default => $item->isReviewed(),
    };
    $was_reviewed = $item->isReviewed();
    $item->set('reviewed', $reviewed);
    $host = $item->getEntity();
    if ($host instanceof MediaInterface) {
      $label = $this->trackRenderer->label($item);
      $type = $host->bundle->entity;
      if ($type instanceof RevisionableEntityBundleInterface && $type->shouldCreateNewRevision()) {
        $host->setNewRevision(TRUE);
        $host->setRevisionLogMessage((string) $this->t('Caption track %track edited.', ['%track' => $label]));
        $host->setRevisionUserId((int) $this->currentUser()->id());
        $host->setRevisionCreationTime($this->time->getRequestTime());
      }
      $host->save();
      $this->messenger()->addStatus(match (TRUE) {
        !$host->isDefaultRevision() => CaptionReviewForm::pendingDraftMessage($label),
        $reviewed && $was_reviewed => $this->t('Saved %track. It was already reviewed, so visitors see your changes now.', ['%track' => $label]),
        $reviewed => $this->t('Saved %track. It is available to visitors.', ['%track' => $label]),
        default => $this->t('Saved %track. It stays hidden from visitors until it is reviewed.', ['%track' => $label]),
      });
    }
    $form_state->setRedirect('entity.media.captions_review', ['media' => $media->id()]);
  }

  /**
   * Uses one line ending, as a browser textarea may send CRLF.
   */
  protected function normalize(string $data): string {
    $data = str_replace(["\r\n", "\r"], "\n", $data);
    return rtrim($data, "\n") . "\n";
  }

}
