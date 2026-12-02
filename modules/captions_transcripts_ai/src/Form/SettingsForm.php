<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts_ai\Form;

use Drupal\ai\AiProviderPluginManager;
use Drupal\captions_transcripts\CaptionCoverage;
use Drupal\Component\Utility\Bytes;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Settings for drafting captions with a speech-to-text provider.
 *
 * Services are protected, not readonly, so the cached form can be
 * serialized.
 */
class SettingsForm extends ConfigFormBase {

  /**
   * Lists speech-to-text providers.
   */
  protected AiProviderPluginManager $providers;

  /**
   * Lists media types that have caption fields.
   */
  protected CaptionCoverage $coverage;

  /**
   * Lists the file fields of each media type.
   */
  protected EntityFieldManagerInterface $entityFieldManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->providers = $container->get('ai.provider');
    $form->coverage = $container->get(CaptionCoverage::class);
    $form->entityFieldManager = $container->get('entity_field.manager');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'captions_transcripts_ai_settings';
  }

  /**
   * {@inheritdoc}
   *
   * @return list<string>
   *   Config names.
   */
  protected function getEditableConfigNames(): array {
    return ['captions_transcripts_ai.settings'];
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
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('captions_transcripts_ai.settings');

    $options = $this->providers->getSimpleProviderModelOptions('speech_to_text', FALSE);
    $default = $this->providers->getSimpleDefaultProviderOptions('speech_to_text');
    $form['provider'] = [
      '#type' => 'select',
      '#title' => $this->t('Speech-to-text provider and model'),
      '#options' => [
        '' => $default !== '' && isset($options[$default])
          ? $this->t('Site default: @default', ['@default' => $options[$default]])
          : $this->t('Site default (none set)'),
      ] + $options,
      '#default_value' => $config->get('provider'),
      '#description' => $options === []
        ? $this->t('No speech-to-text provider is set up yet. Add one in the <a href=":url">AI settings</a>.', [':url' => Url::fromRoute('ai.settings_form')->toString()])
        : $this->t('Captions need timing, so pick a model that can return WebVTT, SRT or timed segments, such as Whisper.'),
    ];
    $form['max_file_size'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Largest file sent to the provider'),
      '#default_value' => $config->get('max_file_size'),
      '#size' => 10,
      '#required' => TRUE,
      '#description' => $this->t('Match your provider’s limit; for example OpenAI’s transcription API accepts up to 25 MB. Larger media get a clear message asking for a smaller audio file instead of a failed upload.'),
    ];

    $form['audio_fields'] = [
      '#type' => 'details',
      '#title' => $this->t('Audio to transcribe'),
      '#open' => TRUE,
      '#tree' => TRUE,
      '#description' => $this->t('By default the media file itself is sent. Choose another file field to send a smaller audio-only version of long videos.'),
    ];
    $audio_fields = (array) $config->get('audio_fields');
    $types = $this->coverage->timeBasedTypes();
    foreach (array_keys($this->coverage->captionFieldsByType()) as $type_id) {
      if (!isset($types[$type_id])) {
        continue;
      }
      $field_options = [];
      foreach ($this->entityFieldManager->getFieldDefinitions('media', $type_id) as $name => $definition) {
        if ($definition->getType() === 'file') {
          $field_options[(string) $name] = (string) $definition->getLabel();
        }
      }
      $form['audio_fields'][$type_id] = [
        '#type' => 'select',
        '#title' => $types[$type_id]->label(),
        '#options' => $field_options,
        '#empty_option' => $this->t('- The media file -'),
        '#default_value' => $audio_fields[$type_id] ?? '',
      ];
    }

    $form['max_line_length'] = [
      '#type' => 'number',
      '#title' => $this->t('Characters per caption line'),
      '#min' => 20,
      '#max' => 80,
      '#default_value' => $config->get('max_line_length'),
      '#description' => $this->t('Long transcribed sentences are split into captions that fit. 32 to 42 is usual.'),
    ];
    $form['max_lines'] = [
      '#type' => 'number',
      '#title' => $this->t('Lines per caption'),
      '#min' => 1,
      '#max' => 3,
      '#default_value' => $config->get('max_lines'),
    ];
    $form['auto_draft'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Draft captions for new media that have none'),
      '#description' => $this->t('Queues a draft when video or audio media without caption tracks is created. Each draft is a paid provider call.'),
      '#default_value' => $config->get('auto_draft'),
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @param-out array<mixed> $form
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $size = trim((string) $form_state->getValue('max_file_size'));
    if (!Bytes::validate($size) || Bytes::toNumber($size) <= 0) {
      $form_state->setErrorByName('max_file_size', $this->t('Enter a size such as 25 MB.'));
    }
    $provider = (string) $form_state->getValue('provider');
    if ($provider !== '' && !array_key_exists($provider, $this->providers->getSimpleProviderModelOptions('speech_to_text', FALSE))) {
      $form_state->setErrorByName('provider', $this->t('Choose one of the listed providers.'));
    }
    parent::validateForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @param-out array<mixed> $form
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $audio_fields = array_filter(array_map('strval', (array) $form_state->getValue('audio_fields')));
    $this->config('captions_transcripts_ai.settings')
      ->set('provider', (string) $form_state->getValue('provider'))
      ->set('max_file_size', trim((string) $form_state->getValue('max_file_size')))
      ->set('audio_fields', $audio_fields)
      ->set('max_line_length', (int) $form_state->getValue('max_line_length'))
      ->set('max_lines', (int) $form_state->getValue('max_lines'))
      ->set('auto_draft', (bool) $form_state->getValue('auto_draft'))
      ->save();
    parent::submitForm($form, $form_state);
  }

}
