<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\WebVtt;

/**
 * Every problem the WebVTT validator can report.
 *
 * The parser stays free of Drupal so it can be unit tested and reused; the
 * human-readable, translatable messages live in ProblemFormatter.
 *
 * @see \Drupal\captions_transcripts\ProblemFormatter
 */
enum ProblemCode: string {

  // Errors: browsers drop or misplay the content, or module policy forbids it.
  case FileTooLarge = 'file_too_large';
  case FileUnreadable = 'file_unreadable';
  case InvalidUtf8 = 'invalid_utf8';
  case NulCharacter = 'nul_character';
  case MissingSignature = 'missing_signature';
  case LooksLikeSrt = 'looks_like_srt';
  case TimingMalformed = 'timing_malformed';
  case TimingCommaDecimal = 'timing_comma_decimal';
  case TimingFieldOutOfRange = 'timing_field_out_of_range';
  case CueEndNotAfterStart = 'cue_end_not_after_start';
  case CueOutOfOrder = 'cue_out_of_order';
  case OrphanText = 'orphan_text';
  case TextDropped = 'text_dropped';
  case InvalidCueTimestamp = 'invalid_cue_timestamp';
  case StyleExternalResource = 'style_external_resource';
  case CueTooComplex = 'cue_too_complex';
  case NoCues = 'no_cues';

  // Warnings: not conforming, but browsers still show the cue.
  case HeaderTextIgnored = 'header_text_ignored';
  case MissingBlankLine = 'missing_blank_line';
  case DuplicateCueId = 'duplicate_cue_id';
  case UnknownCueSetting = 'unknown_cue_setting';
  case InvalidCueSetting = 'invalid_cue_setting';
  case DuplicateCueSetting = 'duplicate_cue_setting';
  case UnknownRegion = 'unknown_region';
  case EmptyCue = 'empty_cue';
  case UnknownTag = 'unknown_tag';
  case UnclosedTag = 'unclosed_tag';
  case UnmatchedEndTag = 'unmatched_end_tag';
  case MisplacedRubyText = 'misplaced_ruby_text';
  case NestingTooDeep = 'nesting_too_deep';
  case MissingAnnotation = 'missing_annotation';
  case InvalidLanguageTag = 'invalid_language_tag';
  case CueTimestampOutOfRange = 'cue_timestamp_out_of_range';
  case UnescapedAmpersand = 'unescaped_ampersand';
  case StyleAfterCues = 'style_after_cues';
  case RegionAfterCues = 'region_after_cues';
  case RegionWithoutId = 'region_without_id';
  case InvalidRegionSetting = 'invalid_region_setting';
  case NonCanonicalTimestamp = 'non_canonical_timestamp';
  case ChapterMarkup = 'chapter_markup';
  case ChaptersNotNested = 'chapters_not_nested';
  case NoteContainsArrow = 'note_contains_arrow';

  /**
   * Gets the severity of this problem.
   */
  public function severity(): Severity {
    return match ($this) {
      self::FileTooLarge,
      self::FileUnreadable,
      self::InvalidUtf8,
      self::NulCharacter,
      self::MissingSignature,
      self::LooksLikeSrt,
      self::TimingMalformed,
      self::TimingCommaDecimal,
      self::TimingFieldOutOfRange,
      self::CueEndNotAfterStart,
      self::CueOutOfOrder,
      self::OrphanText,
      self::TextDropped,
      self::InvalidCueTimestamp,
      self::StyleExternalResource,
      self::CueTooComplex,
      self::NoCues => Severity::Error,
      default => Severity::Warning,
    };
  }

}
