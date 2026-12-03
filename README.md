# Captions and Transcripts

Captions, subtitles, audio descriptions and transcripts for Drupal video and
audio media, with a review step so nothing reaches visitors before a person has
checked it.

Core's video and audio formatters print no `<track>` element, so a Drupal site
cannot show captions in its own player without custom code. This module adds a
**Caption track** field for WebVTT files, puts the tracks into core's `<video>`
and `<audio>` output, and turns them into an accessible **transcript** that
keyboard and screen reader users can read, search and use to move through the
media. An optional submodule drafts captions with any speech-to-text provider
supported by the [AI module](https://www.drupal.org/project/ai), for review.

- [Introduction](#introduction)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Usage](#usage)
- [Accessibility and the law](#accessibility-and-the-law)
- [Architecture](#architecture)
- [API](#api)
- [Troubleshooting](#troubleshooting)
- [FAQ](#faq)
- [Maintainers](#maintainers)

## Introduction

What it does:

- **Caption track field.** Upload WebVTT files and give each a kind (captions,
  subtitles, descriptions or chapters), a language and an optional label. Every
  upload is parsed with the same rules browsers use and refused, with line
  numbers, when a browser would drop or misplay cues. Warnings list what is
  non-conforming but harmless.
- **Players with tracks.** The *Video with captions* and *Audio with captions*
  formats are core's video and audio formats plus `<track>` elements. Tracks
  are served by the site itself as `text/vtt`, so they work whatever the web
  server's MIME map says, and from the page's own origin, so they work when
  files live on a CDN or object storage (track elements do not fetch across
  origins without CORS).
- **Transcripts.** The *Transcript* format joins captions into paragraphs by
  speaker and pause, names speakers from WebVTT voice tags, interleaves
  description tracks (a descriptive transcript), uses chapter tracks as
  headings, and can link each paragraph's time to the player and mark the
  words being spoken. It is collapsible with a real button, and without
  JavaScript it is simply shown. A second *Transcript* format wraps a text
  field, for transcripts written by hand.
- **Review gate.** A track is public only once someone with the *Review
  caption tracks* permission marks it reviewed. Drafts never appear in the
  player, the transcript, the download links, the track route, private file
  downloads, or file entity access (so not in JSON:API or REST either).
- **Review screen.** A *Captions* tab on each media item previews the drafts
  in the player, lists each track's cues, span and problems, edits cues as
  WebVTT text and marks tracks reviewed.
- **Coverage report.** *Reports > Caption coverage* lists media with reviewed
  captions, with drafts, and with none, with counts.
- **One-step setup.** *Set up captions* on a video or audio media type adds
  the field, the upload widget, the captioned player and a transcript, keeping
  the player's settings; `drush captions-transcripts:setup --all` does the
  same for every type.
- **Any language and script.** Tracks take any BCP 47 language tag. The
  transcript carries the track's `lang` and its writing direction, so Arabic,
  Hebrew, Persian or Urdu transcripts read right to left inside a left-to-right
  page and the other way round.
- **Status report and Drush.** Warnings for media types with no caption field
  (with a setup link), caption files in public storage, and displays that never
  output the captions; `drush captions-transcripts:validate` and
  `drush captions-transcripts:report` for CI and deploy checks.
- **AI drafts (submodule).** *Captions and Transcripts AI* sends a media item's
  audio to a speech-to-text provider and saves the result as an unreviewed
  track, with clear messages when a file is too large for the provider or the
  provider returns text without timing.

## Requirements

- Drupal 11.3 or later, or Drupal 12.
- Core Media and File modules.
- Any database Drupal supports (MySQL or MariaDB, PostgreSQL, SQLite): all
  storage and queries go through the database API.
- PHP 8.3 or later, with the extensions Drupal itself requires. The
  `mbstring` extension is recommended, as it is for Drupal, but not required.
- A private file system is strongly recommended (see
  [Configuration](#configuration)).
- For the `drush` commands: Drush 13 or later.
- For the AI submodule: the [AI module](https://www.drupal.org/project/ai)
  (tested with 1.5; the submodule does not enforce a version) with a
  speech-to-text provider, for example OpenAI's Whisper through the OpenAI
  provider module. The submodule declares Drupal 12 support, but the AI
  module does not install on Drupal 12 yet.

## Installation

Install as you would any contributed module:

```bash
composer require drupal/captions_transcripts
drush pm:install captions_transcripts
# Optional, for AI drafts:
drush pm:install captions_transcripts_ai
```

See [Installing Drupal modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules).

## Configuration

**Quick start.** Under *Structure > Media types*, choose *Set up captions* from
a video, audio or remote video type's operations (or run
`drush captions-transcripts:setup --all`). That adds a *Captions and
transcripts* field stored in private files when the site has them, its upload
widget, the captioned player for file sources and a transcript below the
media. Steps already done are skipped, so it is safe to run again; everything
it does can be changed under *Manage fields* and *Manage display*. A type whose
media file is hidden on its display keeps it hidden, and the setup says which
format would give the player its tracks. Then grant the permissions in step 5.

To set things up by hand:

1. **Set up private files** (`$settings['file_private_path']` in
   `settings.php`). Tracks waiting for review are never linked from pages, but
   files in public storage can be downloaded by anyone who knows their
   address. The field uses private storage by default when it exists.
2. **Add a Caption track field** to each video and audio media type:
   *Structure > Media types > Video > Manage fields > Create a new field >
   File upload > Caption track*. Allow unlimited values so a media item can
   hold captions in several languages plus descriptions and chapters. In the
   field settings choose the allowed kinds, the kind new uploads start with,
   and whether uploads by reviewers start reviewed.
3. **Show the tracks in the player.** Under *Manage display*, set the media
   file field to *Video with captions* (or *Audio with captions*) and pick the
   caption field in its settings.
4. **Show a transcript.** Under *Manage display*, show the caption field with
   the *Transcript* format and set its label to *Hidden* (the transcript has
   its own heading). Choose the heading text and level so it fits the page
   outline, whether it starts hidden, whether times play the media, and the
   pause that starts a new paragraph.
5. **Grant permissions.**
   - *Review caption tracks*: see drafts, edit cues, mark tracks reviewed.
     Reviewers also need edit access to the media.
   - Editors without it can upload tracks; their uploads wait for review.
   - *Access media overview* gives the coverage report.
   - AI submodule: *Administer AI caption drafting* (restricted: it chooses a
     paid provider) and *Request AI caption drafts*.
6. **AI drafting (optional).** *Configuration > Media > AI caption drafting*:
   choose the speech-to-text provider and model (or use the AI module's
   default), set the largest file the provider accepts (25 MB for OpenAI's
   transcription API), optionally pick a smaller audio-only field per media
   type, and set the caption line length and lines per caption. *Draft
   captions for new media that have none* (off by default) queues a draft
   whenever video or audio media without caption tracks is created; each
   draft is a paid provider call.

Then check *Reports > Status report*: the module lists anything that would
stop captions reaching people.

## Usage

**Uploading.** On the media form, upload a `.vtt` file into the caption field.
Set its kind, language (a BCP 47 tag such as `en`, `fr-CA` or `es-419`) and,
if you like, a label for the player's menu; without one the label is made from
the language and kind ("English captions"). Tick *Turn this track on by
default* for at most one captions or subtitles track.

**Reviewing.** Open the media item's *Captions* tab. Play the media with each
draft from the player's captions menu. Use *Edit cues* to correct text or
timing; the editor refuses changes browsers would drop cues for. Then *Mark as
reviewed*. A track with errors cannot be marked reviewed until it is fixed.
Like the edit form, the tab works on the latest revision: under content
moderation, changes made there join the pending draft and reach visitors when
it is published.

**Drafting with AI.** On the *Captions* tab, choose *Draft now* (a progress
page while the provider works) or *Draft at the next cron run*. The draft is a
new captions track waiting for review, with a `NOTE` at the top saying it was
made by speech recognition. Operators can run
`drush captions-transcripts:ai-draft 12,14` or queue with `--queue`.

**Languages and scripts.** Give each track the language of its text, not of
the media: Spanish subtitles on an English video are `es`. The transcript
takes the track's language and writing direction (from the language's
settings on a multilingual site, otherwise from the language or a script
subtag such as `az-Arab` or `ku-Latn`), while its interface words, such as
"Description", stay in the page's language and direction. The transcript
uses the track in the page's language when there is one; the player offers
every reviewed track in its captions menu.

**Storage.** Caption files can be on any file system Drupal has a stream
wrapper for: public, private, or object storage modules such as S3 File System
or Flysystem. Files are read through the stream wrapper, never by local path,
and players load tracks through the site's own route, so object storage needs
no CORS rules for captions. Prefer private (or private object) storage so
drafts cannot be downloaded by address.

**Remote video.** YouTube and Vimeo play in the provider's iframe, which cannot
load tracks from this site; captions in that player are managed at the
provider. A caption field on remote video still gives a transcript and, with
the *Caption file links* format, downloadable caption files.

**Checking coverage.** *Reports > Caption coverage* filters media by status.
`drush captions-transcripts:report --fail-on=missing,draft,unconfigured` exits
non-zero while any media lacks reviewed captions, or sits on a video, audio
or remote video media type that has no caption field, for a deploy pipeline.
A status it does not know is an error, so a typo cannot pass the gate.

**Setting up from the command line.**
`drush captions-transcripts:setup video,audio` sets up the named media types;
`--all` sets up every video, audio and remote video type.

**Validating files before upload.**
`drush captions-transcripts:validate path/to/file.vtt` (or a managed file ID)
prints the problems with their lines (up to 200 for a file and 50 for a
single cue; the totals count them all) and exits non-zero on errors;
`--format=json` and `--chapters` are available.

## Accessibility and the law

The success criteria of [WCAG 2.2](https://www.w3.org/TR/WCAG22/) (unchanged
from 2.1) that this module helps with:

| Criterion | Level | How |
|---|---|---|
| 1.2.1 Audio-only and Video-only (Prerecorded) | A | A transcript from the captions of audio, or a written transcript in a text field. |
| 1.2.2 Captions (Prerecorded) | A | Captions tracks in the video player. |
| 1.2.3 Audio Description or Media Alternative (Prerecorded) | A | A descriptive transcript: captions with description cues interleaved. |
| 1.2.5 Audio Description (Prerecorded) | AA | Partly: description tracks are offered to players and screen readers, but browsers do not speak them, so a narrated audio description track in the video itself is still needed. |
| 1.2.4 Captions (Live) | AA | Not covered: this module is for recorded media. |

The US Department of Justice's ADA Title II rule (28 CFR 35, Subpart H;
89 FR 31320) requires state and local government web content to meet WCAG 2.1
Level AA. The interim final rule of 20 April 2026 (91 FR 20902) moved the
compliance dates to **26 April 2027** for public entities with a population of
50,000 or more, and **26 April 2028** for smaller entities and special district
governments. This module is a tool for meeting those criteria; it does not
make a site compliant by itself, and captions must be accurate, which is why
nothing is published unreviewed.

The module's own interface aims at WCAG 2.2 AA: the transcript toggle is a
native button with `aria-expanded`, times are buttons whose accessible names
start with their visible time ("0:10, play from here"), the words being spoken
are marked with `aria-current="time"` (styled with an underline as well as a
highlight, and never announced), the transcript body carries the track's
`lang`, and hidden transcripts use `hidden="until-found"` so find-in-page
still reaches them.

## Architecture

**WebVTT parsing** (`src/WebVtt`) is plain PHP with no Drupal dependency,
written from the [W3C WebVTT specification](https://www.w3.org/TR/webvtt1/).
`WebVttParser` follows the spec's block-collection algorithm (section 6.1), so
the cues it returns are the ones a browser keeps; `CueTextParser` follows the
cue text tokenizer and tree construction (section 6.4), including HTML
character references and the legacy entities browsers decode without a
semicolon. Validation sits on top, with one rule for what is an error:

- **Errors** are content a browser drops or misplays: an unreadable timing line
  (with the reason, such as an SRT-style comma), text outside any cue, a `<`
  that swallows the words after it, a cue that ends before it starts, invalid
  UTF-8, no cues at all. Two more are policy: cues out of start order (the
  spec's "must", and transcripts depend on it), and STYLE blocks that load
  anything (`url()`, `@import`, CSS escapes), because a caption file is an
  upload whose CSS runs on every page that plays the media.
- **Warnings** are non-conforming syntax browsers still render: header lines,
  missing blank lines, unknown tags and settings, duplicate identifiers.

Problems carry codes and line numbers; `ProblemFormatter` turns them into
translatable messages. Files over 4 MB are refused unparsed. Parse results are
cached per file, keyed by size and change time and tagged with the file;
entries are compressed (94 KB for 5,000 cues) and never written above 1 MB, so
they fit MySQL's smallest packet size and memcached's default item size.

**The field** (`CaptionTrackItem`) extends core's file field, so uploads, file
usage, private-file handling and revisions work as for any file, and adds
`kind`, `srclang`, `label`, `is_default` and `reviewed` columns. Upload
validators always include the WebVTT check and force the `vtt` extension.
Constraints check each track (allowed kind, BCP 47 language, label length) and
the list (one default per HTML default group, no two tracks a player could not
tell apart). Marking a track reviewed needs the permission, checked in a
constraint so it holds for the form, JSON:API and REST alike: a track stays
reviewed only while its file, kind and language are the ones that were
reviewed. On the media form, an editor without the permission who changes a
reviewed track's kind or language sends it back for review.

**Access** is decided in one place, `CaptionTrackLocator`, used by the track
route, by `hook_file_access()` (which also covers private file downloads,
JSON:API and REST) and by the review screens. Reviewed tracks follow the view
access of the translation that holds them (each translation is published on
its own) and the caption field's view access; drafts need the review
permission and edit access to the host. The track route serves only
files that really are tracks of that field and entity, checks the content
still starts with the WebVTT signature, and sends
`Content-Type: text/vtt; charset=utf-8`, `X-Content-Type-Options: nosniff` and
a sandboxing `Content-Security-Policy`. Responses carry the entity's and file's
cache tags, so the page cache holds reviewed tracks and drops them the moment
the media changes.

**Rendering.** The player formatters extend core's, adding tracks from a sibling
caption field (with that field's view access checked) and a data attribute that
ties the player to its transcript. `TranscriptBuilder` turns cues into
sections and paragraphs of plain data: decoded text and a closed set of node
types (`i`, `b`, `u`, `ruby`, `rt`, `lang` with a validated tag). The Twig
template maps those onto fixed elements and escapes all text, so cue text can
never inject markup, attributes or scripts. `transcript.js` adds the toggle and
player links; nothing depends on it. Each cue is its own element so the
player can mark the words being spoken; above 10,000 cues (around eight hours of
typical captions), or 50,000 pieces of cue formatting, each paragraph's cues
are joined into one element of plain text instead, which keeps the largest
file the parser accepts to about 300 KB of HTML and under 80 MB of memory
rather than 17 MB and over 300 MB. The
stylesheet and the script are separate libraries, and the script loads only
when the transcript is collapsible or
links to the player. Nothing needs the stylesheet either: without it the
transcript is a heading and paragraphs in the theme's own styles, and every
template can be overridden. Headless front ends get the track's kind, language,
label, default and reviewed values from the field, with drafts' files refused
by file access.

**Coverage** queries run in SQL with an `EXISTS` test per caption field table
through a tagged entity query, and repeat the media access handler's view rules
(media has no query access of its own), so the report pages through any number
of media and never lists one the user cannot see.

**AI drafting.** `CaptionDrafter` checks the file size against the configured
limit before sending anything, asks the provider for timed output using only
options its model declares (WebVTT, then verbose JSON segments, then SRT, plus
the language), calls it through the AI module's provider proxy so the AI
module's events, logging and guardrails apply, converts the answer with
`TranscriptionConverter`, lets `CaptionDraftEvent` subscribers adjust it,
validates it, and saves it as an unreviewed track on the latest revision (in
a new revision where the media type creates revisions), so a pending draft is
kept. Long segments are split to the configured
line limits, at word timings when the provider gives them. `DraftRunner`
keeps each media item's last request state in key-value storage for the
review screen; the queue worker suspends the queue when the provider rate
limits and drops items that would fail the same way again.

## API

See `captions_transcripts.api.php`. In short:

- `TranscriptBuildEvent` alters a transcript before rendering.
- `CaptionDraftEvent` (AI submodule) converts or corrects a draft.
- `WebVttParser` is a plain class with no Drupal dependency:
  `new WebVttParser()` parses and validates a string.
- `CaptionFileLoader`, `CaptionTrackLocator`, `CaptionTrackRenderer`,
  `TranscriptBuilder`, `CaptionCoverage`, `CaptionSetup` and, in the AI
  submodule, `CaptionDrafter` and `DraftRunner` are services, registered
  under their class names.
- Templates `captions-transcripts-video`, `-audio`, `-transcript` and
  `-text-transcript` can be overridden in a theme.
- The JavaScript behavior is `Drupal.behaviors.captionsTranscripts`; the
  transcript, its heading and body, times and cues are found by
  `data-captions-transcripts-*` attributes.

## Troubleshooting

**Captions do not appear in the player.** Check that the media file field uses
*Video with captions* with the caption field selected, that the track is
reviewed, and that visitors may view the caption field. The status report flags
displays that never output their captions. Browsers show captions only when the
viewer turns them on, unless a track is marked default.

**An upload is refused.** The message names each line to fix. For SubRip
(`.srt`) files, convert to WebVTT: put `WEBVTT` and a blank line first and
write times with a period (`00:00:01.000`). `drush
captions-transcripts:validate` prints the same report for a local file.

**The transcript marks whole paragraphs, not single captions, during
playback.** The track has more than 10,000 cues, or more than 50,000 pieces
of formatting, so each paragraph's cues are joined to keep the page small;
italics and other cue formatting are left out for the same reason.

**A transcript is missing.** It is built from a reviewed captions or subtitles
track; descriptions and chapters alone make none.

**Times in the transcript are not buttons.** They become buttons only when the
same page shows the media with the *Video with captions* or *Audio with
captions* format; remote video cannot be controlled.

**AI drafts fail.** The review screen and the site log say why: no provider, a
file over the size limit (add a smaller audio-only file and pick it in the
settings), a provider that returned text without timing (choose a model that
returns WebVTT, SRT or timed segments, such as Whisper), or a provider error.

**Drafting again does nothing.** A draft in a language waits for review before
another is made (each is a paid provider call), and a request already waiting
for cron is not queued twice. Review or remove the draft, or pick another
language.

**Setting up captions only changed the default display.** View modes that have
their own display settings, such as Teaser, are left as they are; add the
transcript or the captioned player to them under *Manage display*.

**The coverage report or status report counts look low.** Counts only include
media the current user may view; Drush counts everything.

## FAQ

**Does this replace a video player library?** No. It uses the browser's own
player, which is accessible and reads tracks natively. Libraries that read
`<track>` elements from the markup work on top of it.

**Can I edit captions in the browser?** Yes, as WebVTT text on the review
screen, validated on save. A cue-by-cue editor with waveform is out of scope.

**Is a reviewed track re-validated?** Every validated save (the media form,
JSON:API, REST) checks its caption files again, and the track route refuses
anything that is no longer WebVTT. Code that saves media without validating
skips that check, as it skips every other constraint.

**Why private files?** Drafts are never linked, but public files are
downloadable by address. With private files, a draft's address is refused to
everyone but reviewers.

**Which providers work for AI drafts?** Any AI module provider with the speech
to text operation whose model returns WebVTT, SRT, or timed segments (the
Whisper family does). Others can be supported with a `CaptionDraftEvent`
subscriber.

**Does it work on S3 or other object storage?** Yes. Files are read through
their stream wrapper and served from the site's track route, so nothing needs
a local path or CORS. The tests run on a stream wrapper with no local path.

**Does it work on Drupal 12?** The main module does. The AI submodule waits on
the AI module.

## Maintainers

- Dane Petersen - [deadnorth](https://www.drupal.org/u/deadnorth)
