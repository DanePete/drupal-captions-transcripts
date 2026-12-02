<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Hook;

use Drupal\captions_transcripts\CaptionCoverage;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;

/**
 * Status report entries for caption configuration and coverage.
 */
final class RequirementsHooks {

  use StringTranslationTrait;

  public function __construct(
    protected CaptionCoverage $coverage,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   *
   * @return array<string, array<string, mixed>>
   *   Requirements.
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    $requirements = [];
    $types = $this->coverage->timeBasedTypes();
    $problems = $this->coverage->configurationProblems();
    $by_type = ['no_field' => [], 'public_storage' => [], 'not_output' => []];
    foreach ($problems as $problem) {
      $by_type[$problem['type']][] = $problem;
    }

    $missing_file_types = [];
    $missing_remote_types = [];
    foreach ($by_type['no_field'] as $problem) {
      $type = $types[$problem['media_type']];
      if ($type->getSource()->getPluginId() === 'oembed:video') {
        $missing_remote_types[] = $type;
      }
      else {
        $missing_file_types[] = $type;
      }
    }
    if ($missing_file_types !== []) {
      $requirements['captions_transcripts_fields'] = [
        'title' => $this->t('Caption tracks'),
        'value' => $this->t('Media types without a caption field'),
        'description' => [
          'text' => [
            '#markup' => $this->t('These media types hold video or audio but have no caption track field, so their media cannot carry captions (WCAG 1.2.2) or a transcript (WCAG 1.2.1). Set them up in one step:'),
          ],
          'links' => $this->setupLinks($missing_file_types),
        ],
        'severity' => RequirementSeverity::Warning,
      ];
    }
    if ($missing_remote_types !== []) {
      $requirements['captions_transcripts_remote'] = [
        'title' => $this->t('Caption tracks for remote video'),
        'value' => $this->t('Captions are left to the video provider'),
        'description' => [
          'text' => [
            '#markup' => $this->t('These remote video types have no caption track field. Captions in the player are managed at the provider; a caption field adds a transcript on the page:'),
          ],
          'links' => $this->setupLinks($missing_remote_types),
        ],
        'severity' => RequirementSeverity::Info,
      ];
    }
    if ($by_type['public_storage'] !== []) {
      $fields = array_unique(array_map(static fn (array $problem): string => $problem['field'], $by_type['public_storage']));
      $requirements['captions_transcripts_storage'] = [
        'title' => $this->t('Caption track storage'),
        'value' => $this->t('Drafts are in public files'),
        'description' => $this->t('Caption tracks that are waiting for review are not shown on pages, but files in public storage can still be downloaded by anyone who knows their address. Store these fields in private files: %fields.', ['%fields' => implode(', ', $fields)]),
        'severity' => RequirementSeverity::Warning,
      ];
    }
    if ($by_type['not_output'] !== []) {
      $labels = array_map(static fn (array $problem): string => (string) $types[$problem['media_type']]->label(), $by_type['not_output']);
      $requirements['captions_transcripts_display'] = [
        'title' => $this->t('Caption track display'),
        'value' => $this->t('Captions are not shown'),
        'description' => $this->t('The default display of these media types neither gives the player its caption tracks (the "Video with captions" or "Audio with captions" format) nor shows the caption field: %types.', ['%types' => implode(', ', $labels)]),
        'severity' => RequirementSeverity::Warning,
      ];
    }

    if ($this->coverage->captionFieldsByType() !== []) {
      $counts = $this->coverage->counts();
      $requirements['captions_transcripts_coverage'] = [
        'title' => $this->t('Caption coverage'),
        'value' => $this->t('@complete with reviewed captions, @draft waiting for review, @missing without captions', [
          '@complete' => $counts[CaptionCoverage::COMPLETE],
          '@draft' => $counts[CaptionCoverage::DRAFT],
          '@missing' => $counts[CaptionCoverage::MISSING],
        ]),
        'description' => $this->t('See the <a href=":report">caption coverage report</a>.', [
          ':report' => Url::fromRoute('captions_transcripts.report')->toString(),
        ]),
        'severity' => $counts[CaptionCoverage::DRAFT] + $counts[CaptionCoverage::MISSING] > 0 ? RequirementSeverity::Info : RequirementSeverity::OK,
      ];
    }
    return $requirements;
  }

  /**
   * Builds "Set up" links for media types.
   *
   * @param list<\Drupal\media\MediaTypeInterface> $types
   *   The media types.
   *
   * @return array<string, mixed>
   *   An item list render array.
   */
  protected function setupLinks(array $types): array {
    $items = [];
    foreach ($types as $type) {
      $items[] = [
        '#type' => 'link',
        '#title' => $this->t('Set up captions for @type', ['@type' => (string) $type->label()]),
        '#url' => Url::fromRoute('captions_transcripts.setup', ['media_type' => $type->id()]),
      ];
    }
    return ['#theme' => 'item_list', '#items' => $items];
  }

}
