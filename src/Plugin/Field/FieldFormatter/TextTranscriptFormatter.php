<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Plugin\Field\FieldFormatter;

use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A written transcript from a text field, with the same heading and toggle.
 *
 * For transcripts written by hand, such as a descriptive transcript that
 * describes the visuals as well as the speech.
 *
 * @extends \Drupal\Core\Field\FormatterBase<\Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface>>
 */
#[FieldFormatter(
  id: 'captions_transcripts_text_transcript',
  label: new TranslatableMarkup('Transcript'),
  description: new TranslatableMarkup('Show the text under a transcript heading that visitors can show and hide.'),
  field_types: [
    'text_long',
    'text_with_summary',
    'string_long',
  ],
)]
class TextTranscriptFormatter extends FormatterBase {

  use TranscriptDisplayTrait;

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The default settings.
   */
  public static function defaultSettings() {
    return static::transcriptDisplayDefaults() + parent::defaultSettings();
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
   *   The settings form elements.
   */
  public function settingsForm(array $form, FormStateInterface $form_state) {
    return $this->transcriptDisplayForm();
  }

  /**
   * {@inheritdoc}
   */
  public function settingsSummary() {
    return $this->transcriptDisplaySummary();
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface> $items
   *   The items.
   * @param string $langcode
   *   The language of the items.
   *
   * @return array<int, array<int|string, mixed>>
   *   Render arrays keyed by delta.
   */
  public function viewElements(FieldItemListInterface $items, $langcode) {
    $elements = [];
    foreach ($items as $delta => $item) {
      if ($this->fieldDefinition->getType() === 'string_long') {
        // As core's plain text formatter does: escaped, with line breaks.
        $content = [
          '#type' => 'inline_template',
          '#template' => '{{ value|nl2br }}',
          '#context' => ['value' => (string) $item->get('value')->getValue()],
        ];
      }
      else {
        // Formatted text goes through its text format, which is the
        // security boundary for editor-supplied HTML.
        $content = [
          '#type' => 'processed_text',
          '#text' => (string) $item->get('value')->getValue(),
          '#format' => $item->get('format')->getValue(),
          '#langcode' => $item->getLangcode(),
        ];
      }
      $elements[$delta] = [
        '#theme' => 'captions_transcripts_text_transcript',
        '#heading' => $this->headingText(),
        '#heading_level' => $this->headingLevel(),
        '#content' => $content,
        '#collapsible' => (bool) $this->getSetting('collapsible'),
        '#collapsed' => (bool) $this->getSetting('collapsed'),
        '#language' => $item->getLangcode(),
        '#attached' => ['library' => [$this->getSetting('collapsible') ? 'captions_transcripts/transcript.behavior' : 'captions_transcripts/transcript']],
      ];
    }
    return $elements;
  }

}
