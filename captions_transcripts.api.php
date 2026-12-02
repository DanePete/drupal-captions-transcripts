<?php

/**
 * @file
 * Hooks and events provided by Captions and Transcripts.
 *
 * The module has no hooks of its own; it is extended through events and
 * services. This file documents them.
 */

declare(strict_types=1);

/**
 * @defgroup captions_transcripts_events Captions and Transcripts events
 * @{
 * Events dispatched by Captions and Transcripts and its AI submodule.
 *
 * \Drupal\captions_transcripts\Event\TranscriptBuildEvent is dispatched
 * after a transcript is built from caption cues and before it is rendered.
 * Subscribers may change $event->transcript: rename speakers, drop or add
 * paragraphs or chapter headings. Text nodes hold plain text that the
 * template escapes, so never put markup in them, and add cacheability for
 * anything a change depends on to $event->cacheability.
 *
 * @code
 * final class SpeakerNames implements EventSubscriberInterface {
 *
 *   public static function getSubscribedEvents(): array {
 *     return [TranscriptBuildEvent::class => 'rename'];
 *   }
 *
 *   public function rename(TranscriptBuildEvent $event): void {
 *     foreach ($event->transcript['sections'] as &$section) {
 *       foreach ($section['paragraphs'] as &$paragraph) {
 *         if ($paragraph['speaker'] === 'Host') {
 *           $paragraph['speaker'] = 'Ada Lovelace';
 *         }
 *       }
 *     }
 *   }
 *
 * }
 * @endcode
 *
 * \Drupal\captions_transcripts_ai\Event\CaptionDraftEvent is dispatched by
 * the AI submodule after a speech-to-text provider answers and the built-in
 * conversion has run. $event->webVtt holds the draft, or NULL when the
 * provider's output had no timing the module understands. Subscribers may
 * set WebVTT from $event->output->getRawOutput() for providers with their
 * own response shape, or correct the text, for example against a glossary.
 * Whatever is set is validated, then saved as an unreviewed track.
 *
 * @code
 * final class ProductNames implements EventSubscriberInterface {
 *
 *   public static function getSubscribedEvents(): array {
 *     return [CaptionDraftEvent::class => 'fix'];
 *   }
 *
 *   public function fix(CaptionDraftEvent $event): void {
 *     if ($event->webVtt !== NULL) {
 *       $event->webVtt = str_replace('Acne', 'Acme', $event->webVtt);
 *     }
 *   }
 *
 * }
 * @endcode
 * @}
 */

/**
 * @defgroup captions_transcripts_services Captions and Transcripts services
 * @{
 * Services other modules can use.
 *
 * - \Drupal\captions_transcripts\WebVtt\WebVttParser: parses and validates
 *   WebVTT without Drupal; new WebVttParser() is all it needs.
 * - \Drupal\captions_transcripts\CaptionFileLoader: parses a file entity,
 *   cached per file.
 * - \Drupal\captions_transcripts\CaptionTrackLocator: finds the tracks that
 *   hold a file, and decides track and file access, review gate included.
 * - \Drupal\captions_transcripts\CaptionTrackRenderer: builds track element
 *   attributes, labels and track URLs.
 * - \Drupal\captions_transcripts\Transcript\TranscriptBuilder: turns cues
 *   into a transcript, or plain text.
 * - \Drupal\captions_transcripts\CaptionCoverage: counts and lists media by
 *   caption status, and finds configuration problems.
 * - \Drupal\captions_transcripts\CaptionSetup: sets a video or audio media
 *   type up for captions (field, widget, player, transcript), for install
 *   profiles and recipes that create media types in code.
 * - \Drupal\captions_transcripts_ai\CaptionDrafter: drafts a track for a
 *   media item now; \Drupal\captions_transcripts_ai\DraftRunner queues one.
 * @}
 */
