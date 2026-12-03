<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Plugin\Field\FieldWidget;

use Drupal\captions_transcripts\CaptionFileLoader;
use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItem;
use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItemList;
use Drupal\captions_transcripts\ProblemFormatter;
use Drupal\captions_transcripts\TrackKind;
use Drupal\Core\Field\Attribute\FieldWidget;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Render\ElementInfoManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\file\Element\ManagedFile;
use Drupal\file\FileInterface;
use Drupal\file\Plugin\Field\FieldWidget\FileWidget;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\ConstraintViolationInterface;

/**
 * Upload widget for caption tracks, with kind, language, label and review.
 */
#[FieldWidget(
  id: 'caption_track',
  label: new TranslatableMarkup('Caption track'),
  field_types: ['caption_track'],
)]
class CaptionTrackWidget extends FileWidget {

  /**
   * Constructs a CaptionTrackWidget.
   *
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field_definition
   *   The field definition.
   * @param array<string, mixed> $settings
   *   The widget settings.
   * @param array<string, mixed> $third_party_settings
   *   Third party settings.
   * @param \Drupal\Core\Render\ElementInfoManagerInterface $element_info
   *   The element info manager.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The language manager.
   */
  public function __construct(
    $plugin_id,
    $plugin_definition,
    FieldDefinitionInterface $field_definition,
    array $settings,
    array $third_party_settings,
    ElementInfoManagerInterface $element_info,
    protected AccountInterface $currentUser,
    protected LanguageManagerInterface $languageManager,
  ) {
    parent::__construct($plugin_id, $plugin_definition, $field_definition, $settings, $third_party_settings, $element_info);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $plugin_id,
      $plugin_definition,
      $configuration['field_definition'],
      $configuration['settings'],
      $configuration['third_party_settings'],
      $container->get('element_info'),
      $container->get('current_user'),
      $container->get('language_manager'),
    );
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface> $items
   *   The items.
   * @param int $delta
   *   The item delta.
   * @param array<string, mixed> $element
   *   The element.
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The element.
   *
   * @param-out array<mixed> $form
   */
  public function formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state) {
    $element = parent::formElement($items, $delta, $element, $form, $form_state);
    $settings = $this->getFieldSettings();

    $kinds = array_intersect_key(TrackKind::options(), array_flip((array) $settings['kinds']));
    $element['#accept'] = '.vtt,text/vtt';
    $element['#caption_kinds'] = $kinds ?: TrackKind::options();
    $element['#caption_can_review'] = $this->currentUser->hasPermission('review caption tracks');
    $element['#caption_reviewed_default'] = (bool) $settings['reviewed_default'];
    $element['#default_value'] += [
      'kind' => $settings['default_kind'] ?: TrackKind::Captions->value,
      'srclang' => $this->defaultLanguage($items),
      'label' => '',
      'is_default' => FALSE,
      'reviewed' => NULL,
    ];
    return $element;
  }

  /**
   * Gets the language new tracks start with: the entity's, or the site's.
   *
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface> $items
   *   The items.
   */
  protected function defaultLanguage(FieldItemListInterface $items): string {
    $langcode = $items->getEntity()->language()->getId();
    if (in_array($langcode, [LanguageInterface::LANGCODE_NOT_SPECIFIED, LanguageInterface::LANGCODE_NOT_APPLICABLE], TRUE)) {
      $langcode = $this->languageManager->getDefaultLanguage()->getId();
    }
    return $langcode;
  }

  /**
   * Form API callback: adds the track settings to each uploaded file.
   *
   * This is assigned as a #process callback in FileWidget::formElement().
   *
   * @param array<string, mixed> $element
   *   The element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array<string, mixed> $form
   *   The complete form.
   *
   * @return array<string, mixed>
   *   The processed element.
   */
  public static function process($element, FormStateInterface $form_state, $form) {
    $item = $element['#value'];
    $item['fids'] = $element['fids']['#value'];
    $has_file = !empty($item['fids']);
    $defaults = $element['#default_value'];
    $can_review = !empty($element['#caption_can_review']);

    $element['kind'] = [
      '#type' => 'select',
      '#title' => new TranslatableMarkup('Kind'),
      '#options' => $element['#caption_kinds'],
      '#default_value' => $item['kind'] ?? $defaults['kind'],
      '#access' => $has_file,
      '#weight' => -14,
    ];
    $element['srclang'] = [
      '#type' => 'textfield',
      '#title' => new TranslatableMarkup('Language'),
      '#description' => new TranslatableMarkup('A BCP 47 language tag, such as en, en-US, fr-CA or es-419.'),
      '#default_value' => $item['srclang'] ?? $defaults['srclang'],
      '#maxlength' => 35,
      '#size' => 12,
      '#access' => $has_file,
      '#required' => $has_file,
      '#element_validate' => [[static::class, 'validateRequiredFields']],
      '#weight' => -13,
    ];
    $element['label'] = [
      '#type' => 'textfield',
      '#title' => new TranslatableMarkup('Label'),
      '#description' => new TranslatableMarkup('Shown in the player’s captions menu. Leave empty to use the language and kind, such as “English captions”.'),
      '#default_value' => $item['label'] ?? $defaults['label'],
      '#maxlength' => 255,
      '#access' => $has_file,
      '#weight' => -12,
    ];
    $element['is_default'] = [
      '#type' => 'checkbox',
      '#title' => new TranslatableMarkup('Turn this track on by default'),
      '#default_value' => (bool) ($item['is_default'] ?? $defaults['is_default']),
      '#access' => $has_file,
      '#weight' => -11,
    ];

    // A track that has never had a review state is a new upload: reviewers
    // get the field's starting value, everyone else an unreviewed track.
    $reviewed = ($defaults['reviewed'] ?? NULL) === NULL
      ? $can_review && !empty($element['#caption_reviewed_default'])
      : (bool) $defaults['reviewed'];
    $element['reviewed'] = [
      '#type' => 'checkbox',
      '#title' => new TranslatableMarkup('Reviewed: accurate, complete and in sync with the media'),
      '#description' => new TranslatableMarkup('Only reviewed tracks are shown to visitors.'),
      '#default_value' => $reviewed,
      '#access' => $has_file && $can_review,
      '#weight' => -10,
    ];
    // In the request that uploads the file, the new checkbox has no input,
    // which the form system reads as unticked; set the starting value
    // explicitly so it survives into the rebuilt form.
    if ($has_file && empty($defaults['fids'])) {
      $element['reviewed']['#value'] = $reviewed;
    }
    if ($has_file && !$can_review) {
      $element['review_status'] = [
        '#type' => 'item',
        '#title' => new TranslatableMarkup('Review'),
        '#markup' => $reviewed
          ? new TranslatableMarkup('Reviewed. Visitors can use this track. Changing its kind or language sends it back for review.')
          : new TranslatableMarkup('Not reviewed. Visitors will not get this track until someone with permission reviews it.'),
        '#weight' => -10,
      ];
    }

    if ($has_file && !empty($element['#files'])) {
      $file = reset($element['#files']);
      if ($file instanceof FileInterface) {
        $element['problems'] = static::buildProblemSummary($file);
      }
    }

    return parent::process($element, $form_state, $form);
  }

  /**
   * {@inheritdoc}
   *
   * A reviewed track whose kind or language an editor without the review
   * permission changes goes back for review, rather than failing validation
   * on a checkbox that editor cannot see. The list constraint still refuses
   * such a change from any other save path.
   *
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface> $items
   *   The items.
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function extractFormValues(FieldItemListInterface $items, array $form, FormStateInterface $form_state): void {
    parent::extractFormValues($items, $form, $form_state);
    if (!$items instanceof CaptionTrackItemList || $this->currentUser->hasPermission('review caption tracks')) {
      return;
    }
    $saved = NULL;
    foreach ($items as $item) {
      if ($item instanceof CaptionTrackItem && !$item->isEmpty() && $item->isReviewed()) {
        $saved ??= $items->savedReviewKeys();
        if (!in_array(CaptionTrackItemList::reviewKey($item), $saved, TRUE)) {
          $item->set('reviewed', FALSE);
        }
      }
    }
  }

  /**
   * Lists the warnings of an uploaded file, so they can be fixed early.
   *
   * Errors never get this far: the upload validator refuses those files.
   *
   * @return array<string, mixed>
   *   A render array, empty when the file has no warnings.
   */
  protected static function buildProblemSummary(FileInterface $file): array {
    $result = \Drupal::service(CaptionFileLoader::class)->parse($file);
    if ($result->warningCount === 0) {
      return [];
    }
    $messages = \Drupal::service(ProblemFormatter::class)->formatResult($result, 10);
    return [
      '#type' => 'details',
      '#title' => \Drupal::translation()->formatPlural($result->warningCount, '1 warning', '@count warnings'),
      '#description' => new TranslatableMarkup('Browsers still play this file, but these lines do not follow the WebVTT rules.'),
      '#weight' => -9,
      'list' => [
        '#theme' => 'item_list',
        '#items' => $messages,
      ],
    ];
  }

  /**
   * Form API callback: skips required checks while uploading or removing.
   *
   * @param array<string, mixed> $element
   *   The element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function validateRequiredFields(array $element, FormStateInterface $form_state): void {
    $triggering_element = $form_state->getTriggeringElement();
    if (!empty($triggering_element['#submit']) && in_array([ManagedFile::class, 'submit'], $triggering_element['#submit'], TRUE)) {
      $form_state->setLimitValidationErrors([]);
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $element
   *   The element.
   * @param \Symfony\Component\Validator\ConstraintViolationInterface $error
   *   The violation.
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>|false
   *   The element to flag.
   */
  public function errorElement(array $element, ConstraintViolationInterface $error, array $form, FormStateInterface $form_state) {
    $element = parent::errorElement($element, $error, $form, $form_state);
    if ($element === FALSE) {
      return FALSE;
    }
    $path = explode('.', $error->getPropertyPath());
    $property = $path[1] ?? NULL;
    if ($property !== NULL && isset($element[$property]) && is_array($element[$property])) {
      return $element[$property];
    }
    return $element;
  }

}
