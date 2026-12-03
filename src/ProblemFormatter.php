<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts;

use Drupal\captions_transcripts\WebVtt\ParseResult;
use Drupal\captions_transcripts\WebVtt\Problem;
use Drupal\captions_transcripts\WebVtt\ProblemCode;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;

/**
 * Turns WebVTT problems into messages an editor can act on.
 *
 * Every message is a literal string so translators can find it. Messages are
 * markup: literal angle brackets are written as entities, and file content
 * only ever enters through escaping placeholders.
 */
final class ProblemFormatter {

  use StringTranslationTrait;

  public function __construct(TranslationInterface $string_translation) {
    $this->stringTranslation = $string_translation;
  }

  /**
   * Formats one problem.
   */
  public function format(Problem $problem): TranslatableMarkup {
    $args = ['@line' => $problem->line];
    foreach ($problem->args as $key => $value) {
      $args['%' . $key] = (string) $value;
      $args['@' . $key] = (string) $value;
    }
    $text_context = ($problem->args['context'] ?? '') === 'text';

    return match ($problem->code) {
      ProblemCode::FileTooLarge => $this->t('The file is @size, larger than the @max a caption file may be.', [
        '@size' => ByteSizeMarkup::create((int) $problem->args['size']),
        '@max' => ByteSizeMarkup::create((int) $problem->args['max']),
      ]),
      ProblemCode::FileUnreadable => $this->t('The file could not be read.'),
      ProblemCode::InvalidUtf8 => $this->t('Line @line: the file is not valid UTF-8 text. Save it with UTF-8 encoding and upload it again.', $args),
      ProblemCode::NulCharacter => $this->t('Line @line: the file contains NUL characters, which usually means it is not a text file.', $args),
      ProblemCode::MissingSignature => $this->t('A WebVTT file must start with the word WEBVTT on its first line; this one starts with %text.', $args),
      ProblemCode::LooksLikeSrt => $this->t('This looks like a SubRip (.srt) file, not WebVTT. Convert it: put WEBVTT on the first line, followed by a blank line, and write times with a period before the milliseconds, such as 00:00:01.000.'),
      ProblemCode::TimingMalformed => $text_context
        ? $this->t('Line @line: %text contains "--&gt;", which cue text may not contain. Browsers end the cue there and drop what follows.', $args)
        : $this->t('Line @line: %text is not a valid cue timing line, so browsers drop the cue. A timing line looks like 00:00:01.000 --&gt; 00:00:04.000.', $args),
      ProblemCode::TimingCommaDecimal => $this->t('Line @line: %text uses a comma before the milliseconds. WebVTT needs a period, such as 00:00:01.000.', $args),
      ProblemCode::TimingFieldOutOfRange => $this->t('Line @line: %text has minutes or seconds above 59.', $args),
      ProblemCode::CueEndNotAfterStart => $this->t('Line @line: the cue ends at @end, which is not after its start at @start, so it never shows.', $args),
      ProblemCode::CueOutOfOrder => $this->t('Line @line: this cue starts at @start, before a cue above it that starts at @previous. Cues must be in order of start time.', $args),
      ProblemCode::OrphanText => $this->t('Line @line: %text is not part of any cue, so browsers ignore it. Is a timing line missing above it?', $args),
      ProblemCode::TextDropped => $this->t('Line @line: %text starts a tag, so browsers drop the text after the "&lt;". Write a literal less-than sign as &amp;lt;.', $args),
      ProblemCode::InvalidCueTimestamp => $this->t('Line @line: %text is read as a timestamp tag and dropped. Write a literal less-than sign as &amp;lt;, or correct the timestamp.', $args),
      ProblemCode::StyleExternalResource => $this->t('Line @line: a STYLE block may not load anything, but it contains %text. Remove url(), @import and CSS escapes from it.', $args),
      ProblemCode::CueTooComplex => $this->t('Line @line: the cue has more than @max pieces of text and tags, which no caption needs. The rest is ignored; split it into several cues.', $args),
      ProblemCode::NoCues => $this->t('The file has no cues.'),
      ProblemCode::HeaderTextIgnored => $this->t('Line @line: browsers ignore text directly under the WEBVTT line. Leave a blank line after the first line.', $args),
      ProblemCode::MissingBlankLine => $this->t('Line @line: put a blank line before each cue.', $args),
      ProblemCode::DuplicateCueId => $this->t('Line @line: the cue identifier %id is used more than once.', $args),
      ProblemCode::UnknownCueSetting => $this->t('Line @line: %name is not a WebVTT cue setting, so browsers ignore it.', $args),
      ProblemCode::InvalidCueSetting => $this->t('Line @line: the cue setting %name has a value browsers ignore (%value).', $args),
      ProblemCode::DuplicateCueSetting => $this->t('Line @line: the cue setting %name is given more than once.', $args),
      ProblemCode::UnknownRegion => $this->t('Line @line: no region with the id %id is defined before the cues.', $args),
      ProblemCode::EmptyCue => $this->t('Line @line: the cue has no text.', $args),
      ProblemCode::UnknownTag => $this->t('Line @line: &lt;@tag&gt; is not a WebVTT tag. Browsers ignore the tag and show the text inside it.', $args),
      ProblemCode::UnclosedTag => $this->t('Line @line: &lt;@tag&gt; is never closed.', $args),
      ProblemCode::UnmatchedEndTag => $this->t('Line @line: &lt;/@tag&gt; does not close an open tag, so browsers ignore it.', $args),
      ProblemCode::MisplacedRubyText => $this->t('Line @line: &lt;rt&gt; is only allowed directly inside &lt;ruby&gt;, so browsers ignore it.', $args),
      ProblemCode::NestingTooDeep => $this->t('Line @line: tags are nested more than @max deep, so the innermost are ignored.', $args),
      ProblemCode::MissingAnnotation => $this->t('Line @line: &lt;@tag&gt; needs a value, such as &lt;v Speaker name&gt; or &lt;lang fr&gt;.', $args),
      ProblemCode::InvalidLanguageTag => $this->t('Line @line: %value is not a valid language tag, such as en or fr-CA.', $args),
      ProblemCode::CueTimestampOutOfRange => $this->t('Line @line: the inline timestamp @time is outside the cue or earlier than the one before it.', $args),
      ProblemCode::UnescapedAmpersand => $this->t('Line @line: write a literal ampersand as &amp;amp;.', $args),
      ProblemCode::StyleAfterCues => $this->t('Line @line: browsers ignore STYLE blocks that come after the first cue.', $args),
      ProblemCode::RegionAfterCues => $this->t('Line @line: browsers ignore REGION blocks that come after the first cue.', $args),
      ProblemCode::RegionWithoutId => $this->t('Line @line: the region has no id setting, so no cue can use it.', $args),
      ProblemCode::InvalidRegionSetting => $this->t('Line @line: the region setting %name has a value browsers ignore (%value).', $args),
      ProblemCode::NonCanonicalTimestamp => $this->t('Line @line: browsers accept this timing line, but the standard form has two-digit hours (if any) and a space on each side of the arrow.', $args),
      ProblemCode::ChapterMarkup => $this->t('Line @line: chapter titles should be plain text; browsers drop the markup.', $args),
      ProblemCode::NoteContainsArrow => $this->t('Line @line: %text contains "--&gt;", which a comment (NOTE) may not contain. Browsers end the comment there and ignore the rest of its lines.', $args),
      ProblemCode::ChaptersNotNested => $this->t('Line @line: this chapter overlaps the chapter at line @other without sitting inside it.', $args),
    };
  }

  /**
   * Formats the problems of a result, most serious first.
   *
   * @param \Drupal\captions_transcripts\WebVtt\ParseResult $result
   *   The parse result.
   * @param int $limit
   *   The most messages to return; a summary line covers the rest.
   * @param bool $errors_only
   *   Whether to leave out warnings.
   *
   * @return list<\Drupal\Core\StringTranslation\TranslatableMarkup>
   *   The messages.
   */
  public function formatResult(ParseResult $result, int $limit = 10, bool $errors_only = FALSE): array {
    $problems = $errors_only ? $result->errors() : [...$result->errors(), ...$result->warnings()];
    $messages = [];
    foreach (array_slice($problems, 0, $limit) as $problem) {
      $messages[] = $this->format($problem);
    }
    $total = $errors_only ? $result->errorCount : $result->errorCount + $result->warningCount;
    if ($total > count($messages)) {
      $messages[] = $this->formatPlural($total - count($messages), 'There is 1 more problem.', 'There are @count more problems.');
    }
    return $messages;
  }

}
