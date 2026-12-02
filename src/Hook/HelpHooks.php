<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;

/**
 * Help for Captions and Transcripts.
 */
final class HelpHooks {

  use StringTranslationTrait;

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name === 'help.page.captions_transcripts') {
      $report = Url::fromRoute('captions_transcripts.report')->toString();
      $output = '<h2>' . $this->t('About') . '</h2>';
      $output .= '<p>' . $this->t('Captions and Transcripts adds WebVTT caption tracks to video and audio media, shows them in the player, and turns them into a transcript that keyboard and screen reader users can read, search and use to move through the media. A track is never shown to visitors until someone with the <em>Review caption tracks</em> permission marks it reviewed.') . '</p>';
      $output .= '<h2>' . $this->t('Uses') . '</h2>';
      $output .= '<dl>';
      $output .= '<dt>' . $this->t('Adding caption tracks') . '</dt>';
      $output .= '<dd>' . $this->t('Add a <em>Caption track</em> field to a media type. Each upload is checked against the WebVTT format, and rejected with the line numbers of anything a browser would drop. Choose the kind (captions, subtitles, descriptions or chapters), the language and, optionally, the label shown in the player.') . '</dd>';
      $output .= '<dt>' . $this->t('Showing captions in the player') . '</dt>';
      $output .= '<dd>' . $this->t("On the media type's display, set the video or audio field to <em>Video with captions</em> or <em>Audio with captions</em> and pick the caption field. Tracks are served from the site with the text/vtt type, so they work whatever the web server knows about .vtt files.") . '</dd>';
      $output .= '<dt>' . $this->t('Showing a transcript') . '</dt>';
      $output .= '<dd>' . $this->t('Display the caption field with the <em>Transcript</em> format. It joins captions into paragraphs, names speakers, can include description tracks and chapter headings, and can link each paragraph to the moment in the media. A text field can show a hand-written transcript with the same heading and show-and-hide button.') . '</dd>';
      $output .= '<dt>' . $this->t('Reviewing') . '</dt>';
      $output .= '<dd>' . $this->t('The <em>Captions</em> tab of a media item lists its tracks, previews drafts in the player, lets reviewers fix cues and marks tracks reviewed. The <a href=":report">caption coverage report</a> lists media with reviewed captions, with drafts, and with none.', [':report' => $report]) . '</dd>';
      $output .= '<dt>' . $this->t('Remote video') . '</dt>';
      $output .= '<dd>' . $this->t('Captions inside a YouTube or Vimeo player are managed at the provider. Uploaded tracks on remote video still give a transcript and caption file links.') . '</dd>';
      $output .= '</dl>';
      return $output;
    }
    return NULL;
  }

}
