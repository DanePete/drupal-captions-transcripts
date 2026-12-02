<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts_ai\Hook;

use Drupal\ai\AiProviderPluginManager;
use Drupal\captions_transcripts\CaptionCoverage;
use Drupal\captions_transcripts\CaptionTrackLocator;
use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItemList;
use Drupal\captions_transcripts_ai\DraftJobStore;
use Drupal\captions_transcripts_ai\DraftRunner;
use Drupal\captions_transcripts_ai\ReviewFormSection;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\media\MediaInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hooks for drafting captions with speech recognition.
 */
final class AiHooks {

  use StringTranslationTrait;

  public function __construct(
    protected ReviewFormSection $reviewSection,
    protected DraftRunner $runner,
    protected DraftJobStore $jobs,
    protected CaptionTrackLocator $locator,
    protected CaptionCoverage $coverage,
    protected ConfigFactoryInterface $configFactory,
    #[Autowire(service: 'ai.provider')]
    protected AiProviderPluginManager $providers,
  ) {}

  /**
   * Implements hook_form_FORM_ID_alter() for the caption review form.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  #[Hook('form_captions_transcripts_review_alter')]
  public function reviewFormAlter(array &$form, FormStateInterface $form_state): void {
    $this->reviewSection->alter($form, $form_state);
  }

  /**
   * Implements hook_ENTITY_TYPE_insert() for media.
   *
   * Queues a draft for new video and audio media without tracks, when the
   * site has asked for that.
   */
  #[Hook('media_insert')]
  public function mediaInsert(MediaInterface $media): void {
    if (!$this->configFactory->get('captions_transcripts_ai.settings')->get('auto_draft')) {
      return;
    }
    if (!in_array($media->getSource()->getPluginId(), ['video_file', 'audio_file'], TRUE)) {
      return;
    }
    $fields = $this->locator->captionFields($media);
    if ($fields === []) {
      return;
    }
    foreach ($fields as $field_name) {
      $items = $media->get($field_name);
      if ($items instanceof CaptionTrackItemList && $items->getTracks(TRUE) !== []) {
        return;
      }
    }
    $this->runner->request($media);
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for media.
   */
  #[Hook('media_delete')]
  public function mediaDelete(MediaInterface $media): void {
    $this->jobs->delete((string) $media->id());
  }

  /**
   * Implements hook_runtime_requirements().
   *
   * @return array<string, array<string, mixed>>
   *   Requirements.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $configured = (string) $this->configFactory->get('captions_transcripts_ai.settings')->get('provider');
    $default = $this->providers->getDefaultProviderForOperationType('speech_to_text');
    if ($configured !== '' || !empty($default['provider_id'])) {
      return [];
    }
    return [
      'captions_transcripts_ai_provider' => [
        'title' => $this->t('AI caption drafting'),
        'value' => $this->t('No speech-to-text provider'),
        'description' => $this->t('Captions cannot be drafted until a speech-to-text provider is set up. Choose one in the <a href=":url">AI caption drafting settings</a>.', [
          ':url' => Url::fromRoute('captions_transcripts_ai.settings')->toString(),
        ]),
        'severity' => RequirementSeverity::Warning,
      ],
    ];
  }

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name !== 'help.page.captions_transcripts_ai') {
      return NULL;
    }
    $output = '<h2>' . $this->t('About') . '</h2>';
    $output .= '<p>' . $this->t('Captions and Transcripts AI drafts captions from the audio of video and audio media, using whichever speech-to-text provider the AI module is set up with. Drafts are added as tracks waiting for review: they are never shown to visitors until a reviewer has checked and approved them.') . '</p>';
    $output .= '<h2>' . $this->t('Uses') . '</h2>';
    $output .= '<dl>';
    $output .= '<dt>' . $this->t('Drafting') . '</dt>';
    $output .= '<dd>' . $this->t('On the <em>Captions</em> tab of a media item, choose <em>Draft now</em> or <em>Draft at the next cron run</em>. Operators can run <code>drush captions-transcripts:ai-draft</code>.') . '</dd>';
    $output .= '<dt>' . $this->t('Large files') . '</dt>';
    $output .= '<dd>' . $this->t('Providers limit upload size. Files over the limit set in the <a href=":settings">settings</a> are not sent; the editor is asked for a smaller audio-only version, which a media type can keep in its own file field.', [
      ':settings' => Url::fromRoute('captions_transcripts_ai.settings')->toString(),
    ]) . '</dd>';
    $output .= '<dt>' . $this->t('Timing') . '</dt>';
    $output .= '<dd>' . $this->t('Captions need timing. The module asks the provider for WebVTT, timed segments or SRT when its model offers them, and refuses plain text with a clear message.') . '</dd>';
    $output .= '</dl>';
    return $output;
  }

}
