<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts;

use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItem;
use Drupal\captions_transcripts\WebVtt\LanguageTag;

/**
 * Picks the track a transcript is built from.
 */
final class TrackSelector {

  /**
   * Picks the best track of the given kinds for a language.
   *
   * An exact language match beats a match on the main language ("en" for
   * "en-GB"), which beats the default track, which beats the first. Among
   * equals, the kind listed first wins, so captions are preferred to
   * subtitles: they also carry sound and speaker information.
   *
   * @param list<\Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItem> $tracks
   *   The candidate tracks.
   * @param list<\Drupal\captions_transcripts\TrackKind> $kinds
   *   The acceptable kinds, most wanted first.
   * @param string $langcode
   *   The language wanted.
   * @param bool $require_language
   *   Whether to refuse tracks whose main language differs.
   */
  public static function select(array $tracks, array $kinds, string $langcode, bool $require_language = FALSE): ?CaptionTrackItem {
    $best = NULL;
    $best_score = -1;
    $langcode = strtolower(trim($langcode));
    foreach ($tracks as $track) {
      $rank = array_search($track->getKind(), $kinds, TRUE);
      if ($rank === FALSE) {
        continue;
      }
      $srclang = strtolower(trim((string) $track->get('srclang')->getValue()));
      $language = 0;
      if ($langcode !== '' && $srclang === $langcode) {
        $language = 2;
      }
      elseif ($langcode !== '' && $srclang !== '' && LanguageTag::primary($srclang) === LanguageTag::primary($langcode)) {
        $language = 1;
      }
      if ($require_language && $language === 0) {
        continue;
      }
      $score = $language * 1000 + ($track->get('is_default')->getValue() ? 100 : 0) + (10 - min(9, (int) $rank));
      // Earlier deltas win ties because the comparison is strict.
      if ($score > $best_score) {
        $best = $track;
        $best_score = $score;
      }
    }
    return $best;
  }

}
