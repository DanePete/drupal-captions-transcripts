<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Form;

use Drupal\captions_transcripts\CaptionSetup;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\media\MediaTypeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sets a media type up for captions after confirmation.
 *
 * The service is protected, not readonly, so the cached form survives
 * serialization.
 */
class CaptionSetupForm extends ConfirmFormBase {

  /**
   * Does the setup.
   */
  protected CaptionSetup $setup;

  /**
   * The media type being set up.
   */
  protected ?MediaTypeInterface $mediaType = NULL;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = new static();
    $form->setup = $container->get(CaptionSetup::class);
    return $form;
  }

  /**
   * Checks access: media type administrators, video and audio types only.
   *
   * Reads the media type from the route match, as the parameter is only
   * upcast for this route.
   */
  public function access(RouteMatchInterface $route_match, AccountInterface $account): AccessResultInterface {
    $type = $route_match->getParameter('media_type');
    if (!$type instanceof MediaTypeInterface) {
      return AccessResult::neutral();
    }
    return AccessResult::allowedIfHasPermissions($account, $this->setup->requiredPermissions())
      ->andIf(AccessResult::allowedIf($this->setup->applies($type))->addCacheableDependency($type));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'captions_transcripts_setup';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Set up captions and transcripts for %type?', ['%type' => (string) $this->mediaType?->label()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('Steps already done are skipped. Everything can be changed afterwards under Manage fields and Manage display.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Set up captions');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return $this->mediaType ? $this->mediaType->toUrl('edit-form') : Url::fromRoute('entity.media_type.collection');
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\media\MediaTypeInterface|null $media_type
   *   The media type.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?MediaTypeInterface $media_type = NULL): array {
    $this->mediaType = $media_type;
    $form = parent::buildForm($form, $form_state);
    $form['steps'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('This will:'),
      '#items' => $media_type ? $this->setup->describe($media_type) : [],
      '#weight' => -10,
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
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if (!$this->mediaType instanceof MediaTypeInterface) {
      return;
    }
    $done = $this->setup->setUp($this->mediaType);
    if ($done === []) {
      $this->messenger()->addStatus($this->t('%type was already set up for captions.', ['%type' => (string) $this->mediaType->label()]));
    }
    foreach ($done as $message) {
      $this->messenger()->addStatus($message);
    }
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
