<?php

/**
 * @file
 * Events provided by Captions and Transcripts AI.
 *
 * The submodule has no hooks. It dispatches one event; see
 * captions_transcripts.api.php for an example subscriber.
 */

declare(strict_types=1);

/**
 * @addtogroup captions_transcripts_events
 * @{
 * \Drupal\captions_transcripts_ai\Event\CaptionDraftEvent is dispatched after
 * a speech-to-text provider answers and the built-in conversion has run. Set
 * $event->webVtt to convert a response shape the module does not know, or to
 * correct the draft. The result is validated, then saved unreviewed.
 * @}
 */
