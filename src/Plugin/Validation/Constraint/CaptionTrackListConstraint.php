<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Checks the rules that span all tracks of one media item.
 *
 * HTML allows one default track per group and forbids two tracks a player
 * could not tell apart. Marking a track reviewed needs a permission, checked
 * here so that it holds for every way of saving, not just the form.
 */
#[Constraint(
  id: 'CaptionsTranscriptsTrackList',
  label: new TranslatableMarkup('Caption track list', [], ['context' => 'Validation']),
  type: FALSE,
)]
class CaptionTrackListConstraint extends SymfonyConstraint {

  /**
   * Message when a group has more than one default track.
   */
  public string $defaultMessage = 'Only one @group track can be the default.';

  /**
   * Message when two tracks look the same to a player.
   */
  public string $duplicateMessage = 'Two @kind tracks in %language have the same label. Give each a different label so viewers can tell them apart.';

  /**
   * Message when someone without permission marks a track reviewed.
   */
  public string $reviewMessage = 'You do not have permission to mark caption tracks as reviewed.';

}
