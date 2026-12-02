<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Plugin\Field\FieldFormatter;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The heading and expand-and-collapse settings every transcript shares.
 */
trait TranscriptDisplayTrait {

  /**
   * Gets the shared transcript settings and their defaults.
   *
   * @return array<string, mixed>
   *   Default settings.
   */
  protected static function transcriptDisplayDefaults(): array {
    return [
      'heading' => 'Transcript',
      'heading_level' => 'h2',
      'collapsible' => TRUE,
      'collapsed' => TRUE,
    ];
  }

  /**
   * Builds the form elements for the shared settings.
   *
   * @return array<string, mixed>
   *   Form elements.
   */
  protected function transcriptDisplayForm(): array {
    $levels = [];
    foreach (range(2, 6) as $level) {
      $levels['h' . $level] = $this->t('Heading level @level', ['@level' => $level]);
    }
    return [
      'heading' => [
        '#type' => 'textfield',
        '#title' => $this->t('Heading'),
        '#default_value' => $this->getSetting('heading'),
        '#required' => TRUE,
        '#maxlength' => 128,
      ],
      'heading_level' => [
        '#type' => 'select',
        '#title' => $this->t('Heading level'),
        '#description' => $this->t('Choose the level that fits the page outline, so screen reader users can find the transcript by heading.'),
        '#options' => $levels,
        '#default_value' => $this->getSetting('heading_level'),
      ],
      'collapsible' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Let visitors show and hide the transcript'),
        '#description' => $this->t('The heading becomes a button. Without JavaScript the transcript is always shown.'),
        '#default_value' => $this->getSetting('collapsible'),
      ],
      'collapsed' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Start hidden'),
        '#description' => $this->t('Browser find-in-page still searches a hidden transcript where the browser supports it, and opens it on a match.'),
        '#default_value' => $this->getSetting('collapsed'),
        '#states' => [
          'visible' => [
            ':input[name$="[settings][collapsible]"]' => ['checked' => TRUE],
          ],
        ],
      ],
    ];
  }

  /**
   * Summarizes the shared settings.
   *
   * @return list<\Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Summary lines.
   */
  protected function transcriptDisplaySummary(): array {
    $summary = [
      $this->t('Heading: @heading (@level)', [
        '@heading' => $this->headingText(),
        '@level' => $this->headingLevel(),
      ]),
    ];
    if ($this->getSetting('collapsible')) {
      $summary[] = $this->getSetting('collapsed') ? $this->t('Can be shown and hidden; starts hidden') : $this->t('Can be shown and hidden; starts shown');
    }
    else {
      $summary[] = $this->t('Always shown');
    }
    return $summary;
  }

  /**
   * Gets the heading text, falling back to "Transcript".
   */
  protected function headingText(): string {
    $heading = trim((string) $this->getSetting('heading'));
    return $heading !== '' ? $heading : (string) new TranslatableMarkup('Transcript');
  }

  /**
   * Gets the heading element name, limited to h2 to h6.
   */
  protected function headingLevel(): string {
    $level = (string) $this->getSetting('heading_level');
    return in_array($level, ['h2', 'h3', 'h4', 'h5', 'h6'], TRUE) ? $level : 'h2';
  }

}
