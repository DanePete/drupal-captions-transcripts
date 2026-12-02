<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Hook;

use Drupal\captions_transcripts\WebVtt\LanguageTag;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Template\Attribute;

/**
 * Theme hooks for players with tracks, and for transcripts.
 */
final class ThemeHooks {

  public function __construct(
    protected LanguageManagerInterface $languageManager,
  ) {}

  /**
   * Implements hook_theme().
   *
   * @return array<string, array<string, mixed>>
   *   Theme hook definitions.
   */
  #[Hook('theme')]
  public function theme(): array {
    $player = [
      'variables' => [
        'files' => [],
        'tracks' => [],
        'attributes' => NULL,
      ],
    ];
    return [
      'captions_transcripts_video' => $player,
      'captions_transcripts_audio' => $player,
      'captions_transcripts_transcript' => [
        'variables' => [
          'heading' => '',
          'heading_level' => 'h2',
          'sections' => [],
          'collapsible' => TRUE,
          'collapsed' => TRUE,
          'show_timestamps' => TRUE,
          'link_playback' => FALSE,
          'media_key' => '',
          'language' => '',
          'direction' => '',
          'interface_language' => '',
          'interface_direction' => '',
          'attributes' => [],
        ],
      ],
      'captions_transcripts_text_transcript' => [
        'variables' => [
          'heading' => '',
          'heading_level' => 'h2',
          'content' => NULL,
          'collapsible' => TRUE,
          'collapsed' => TRUE,
          'language' => '',
          'direction' => '',
          'interface_language' => '',
          'interface_direction' => '',
          'attributes' => [],
        ],
      ],
    ];
  }

  /**
   * Implements hook_preprocess_HOOK() for captions_transcripts_transcript.
   *
   * @param array<string, mixed> $variables
   *   The template variables.
   */
  #[Hook('preprocess_captions_transcripts_transcript')]
  public function preprocessTranscript(array &$variables): void {
    $this->prepareTranscript($variables);
    if (!empty($variables['link_playback']) && $variables['media_key'] !== '') {
      $this->setAttribute($variables, 'data-captions-transcripts-for', (string) $variables['media_key']);
    }
  }

  /**
   * Implements hook_preprocess_HOOK() for captions_transcripts_text_transcript.
   *
   * @param array<string, mixed> $variables
   *   The template variables.
   */
  #[Hook('preprocess_captions_transcripts_text_transcript')]
  public function preprocessTextTranscript(array &$variables): void {
    $this->prepareTranscript($variables);
  }

  /**
   * Sets up what every transcript template needs.
   *
   * @param array<string, mixed> $variables
   *   The template variables.
   */
  protected function prepareTranscript(array &$variables): void {
    // The level is printed as an element name, so only known names pass.
    if (!in_array($variables['heading_level'], ['h2', 'h3', 'h4', 'h5', 'h6'], TRUE)) {
      $variables['heading_level'] = 'h2';
    }
    $language = (string) $variables['language'];
    if (in_array($language, [LanguageInterface::LANGCODE_NOT_SPECIFIED, LanguageInterface::LANGCODE_NOT_APPLICABLE], TRUE)) {
      $language = '';
    }
    $variables['language'] = $language;
    // The transcript may be in another script than the page: an Arabic
    // transcript on an English page must still read right to left.
    $variables['direction'] = $language === '' ? '' : $this->direction($language);
    $interface = $this->languageManager->getCurrentLanguage();
    $variables['interface_language'] = $interface->getId();
    $variables['interface_direction'] = $interface->getDirection();
    $this->setAttribute($variables, 'data-captions-transcripts-transcript', '');
    if (!empty($variables['collapsible'])) {
      $this->setAttribute($variables, 'data-captions-transcripts-collapsible', !empty($variables['collapsed']) ? 'collapsed' : 'expanded');
    }
  }

  /**
   * Gets a language's direction, from the site's languages or from its tag.
   */
  protected function direction(string $langcode): string {
    foreach ($this->languageManager->getLanguages() as $id => $language) {
      if (strtolower((string) $id) === strtolower($langcode)) {
        return $language->getDirection();
      }
    }
    return LanguageTag::direction($langcode);
  }

  /**
   * Sets an attribute whether attributes arrive as an array or an object.
   *
   * @param array<string, mixed> $variables
   *   The template variables.
   * @param string $name
   *   The attribute name.
   * @param string $value
   *   The attribute value.
   */
  protected function setAttribute(array &$variables, string $name, string $value): void {
    if ($variables['attributes'] instanceof Attribute) {
      $variables['attributes']->setAttribute($name, $value);
      return;
    }
    if (!is_array($variables['attributes'])) {
      $variables['attributes'] = [];
    }
    $variables['attributes'][$name] = $value;
  }

}
