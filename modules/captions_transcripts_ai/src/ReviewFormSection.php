<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts_ai;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\captions_transcripts\WebVtt\LanguageTag;
use Drupal\media\MediaInterface;

/**
 * The "Draft with speech recognition" part of the caption review screen.
 *
 * Its submit handlers are named as Class::method strings, which the form
 * system resolves to this service, so nothing here is serialized with the
 * form.
 */
class ReviewFormSection {

  use StringTranslationTrait;

  public function __construct(
    protected AccountInterface $currentUser,
    protected DraftJobStore $jobs,
    protected DraftRunner $runner,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected DateFormatterInterface $dateFormatter,
    protected MessengerInterface $messenger,
  ) {}

  /**
   * Adds the drafting controls to the review form.
   *
   * @param array<string, mixed> $form
   *   The review form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function alter(array &$form, FormStateInterface $form_state): void {
    if (!$this->currentUser->hasPermission('request ai caption drafts')) {
      return;
    }
    $media = $this->entityTypeManager->getStorage('media')->load($form_state->get('media_id'));
    if (!$media instanceof MediaInterface) {
      return;
    }
    $form['#cache']['contexts'][] = 'user.permissions';

    $form['ai'] = [
      '#type' => 'details',
      '#title' => $this->t('Draft captions with speech recognition'),
      '#open' => TRUE,
      '#weight' => 5,
      '#description' => $this->t('A draft is added as a captions track waiting for review. Check it against the media, correct it, then mark it reviewed.'),
    ];
    $job = $this->jobs->get((string) $media->id());
    if ($job !== NULL) {
      $when = $this->dateFormatter->format($job['updated'], 'short');
      $form['ai']['status'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#attributes' => ['role' => 'status'],
        '#value' => match ($job['status']) {
          DraftJobStore::QUEUED => $this->t('Draft requested @when: @message', [
            '@when' => $when,
            '@message' => $job['message'],
          ]),
          DraftJobStore::FAILED => $this->t('The last draft, @when, failed: @message', [
            '@when' => $when,
            '@message' => $job['message'],
          ]),
          default => $this->t('Last draft @when: @message', ['@when' => $when, '@message' => $job['message']]),
        },
      ];
    }
    $form['ai']['langcode'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Spoken language'),
      '#description' => $this->t('A language tag such as en or es-419.'),
      '#default_value' => $media->language()->isLocked() ? '' : $media->language()->getId(),
      '#size' => 12,
      '#maxlength' => 35,
    ];
    $form['ai']['actions'] = ['#type' => 'actions'];
    $form['ai']['actions']['draft_now'] = [
      '#type' => 'submit',
      '#value' => $this->t('Draft now'),
      '#submit' => [static::class . '::draftNow'],
      '#validate' => [static::class . '::validateLanguage'],
      '#limit_validation_errors' => [['langcode']],
    ];
    $form['ai']['actions']['draft_later'] = [
      '#type' => 'submit',
      '#value' => $this->t('Draft at the next cron run'),
      '#submit' => [static::class . '::draftLater'],
      '#validate' => [static::class . '::validateLanguage'],
      '#limit_validation_errors' => [['langcode']],
    ];
  }

  /**
   * Validates the spoken language.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateLanguage(array &$form, FormStateInterface $form_state): void {
    $langcode = trim((string) $form_state->getValue('langcode'));
    if ($langcode !== '' && !LanguageTag::isWellFormed($langcode)) {
      $form_state->setErrorByName('langcode', $this->t('%value is not a valid language tag.', ['%value' => $langcode]));
    }
  }

  /**
   * Submit handler: drafts in a batch, so the browser shows progress.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function draftNow(array &$form, FormStateInterface $form_state): void {
    $batch = (new BatchBuilder())
      ->setTitle($this->t('Drafting captions'))
      ->setInitMessage($this->t('Sending the audio to the speech-to-text provider. This can take a few minutes for long media.'))
      ->setErrorMessage($this->t('Drafting stopped unexpectedly. The site log has the details.'))
      ->addOperation([
        DraftBatch::class,
        'process',
      ], [$form_state->get('media_id'), trim((string) $form_state->getValue('langcode'))])
      ->setFinishCallback([DraftBatch::class, 'finished']);
    batch_set($batch->toArray());
  }

  /**
   * Submit handler: queues a draft for cron.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function draftLater(array &$form, FormStateInterface $form_state): void {
    $media = $this->entityTypeManager->getStorage('media')->load($form_state->get('media_id'));
    if ($media instanceof MediaInterface) {
      if ($this->runner->request($media, trim((string) $form_state->getValue('langcode')))) {
        $this->messenger->addStatus($this->t('A draft will be made at the next cron run.'));
      }
      else {
        $this->messenger->addWarning($this->t('A draft is already waiting for the next cron run.'));
      }
    }
  }

}
