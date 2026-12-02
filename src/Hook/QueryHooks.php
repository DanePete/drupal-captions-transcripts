<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Hook;

use Drupal\captions_transcripts\CaptionCoverage;
use Drupal\Core\Database\Query\AlterableInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Narrows coverage report queries to one caption status.
 */
final class QueryHooks {

  public function __construct(
    protected CaptionCoverage $coverage,
  ) {}

  /**
   * Implements hook_query_TAG_alter() for captions_transcripts_coverage.
   */
  #[Hook('query_captions_transcripts_coverage_alter')]
  public function coverageAlter(AlterableInterface $query): void {
    $this->coverage->alterQuery($query);
  }

}
