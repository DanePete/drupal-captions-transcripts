<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\WebVtt;

/**
 * Reads and writes WebVTT timestamps, in whole milliseconds.
 *
 * Milliseconds are the precision of the format, so integers avoid the float
 * rounding that seconds would bring to ordering and overlap comparisons.
 *
 * @see https://www.w3.org/TR/webvtt1/#collect-a-webvtt-timestamp
 */
final class Timestamp {

  /**
   * Collects a timestamp at a position, following the spec's parser steps.
   *
   * @param string $input
   *   The string being parsed.
   * @param int $position
   *   The byte offset to start at; advanced past what was consumed.
   * @param \Drupal\captions_transcripts\WebVtt\ProblemCode|null $failure
   *   Set to the reason when the timestamp cannot be read.
   * @param bool $canonical
   *   Set to FALSE when the timestamp parses but breaks the authoring syntax
   *   (an hours component of a single digit).
   *
   * @return int|null
   *   The time in milliseconds, or NULL when it is not a timestamp.
   */
  public static function collect(string $input, int &$position, ?ProblemCode &$failure = NULL, bool &$canonical = TRUE): ?int {
    $failure = ProblemCode::TimingMalformed;
    $canonical = TRUE;
    $length = strlen($input);
    $hours_first = FALSE;

    $first = self::collectDigits($input, $position);
    if ($first === '') {
      return NULL;
    }
    if (strlen($first) > 12) {
      // Absurd hour counts would overflow; nothing real is that long.
      return NULL;
    }
    $value1 = (int) $first;
    if (strlen($first) !== 2 || $value1 > 59) {
      $hours_first = TRUE;
    }
    if ($position >= $length || $input[$position] !== ':') {
      return NULL;
    }
    $position++;
    $second = self::collectDigits($input, $position);
    if (strlen($second) !== 2) {
      return NULL;
    }
    $value2 = (int) $second;
    if ($hours_first || ($position < $length && $input[$position] === ':')) {
      if ($position >= $length || $input[$position] !== ':') {
        return NULL;
      }
      $position++;
      $third = self::collectDigits($input, $position);
      if (strlen($third) !== 2) {
        return NULL;
      }
      $value3 = (int) $third;
      if (strlen($first) < 2) {
        $canonical = FALSE;
      }
    }
    else {
      $value3 = $value2;
      $value2 = $value1;
      $value1 = 0;
    }
    if ($position >= $length || $input[$position] !== '.') {
      if ($position < $length && $input[$position] === ',') {
        $failure = ProblemCode::TimingCommaDecimal;
      }
      return NULL;
    }
    $position++;
    $fraction = self::collectDigits($input, $position);
    if (strlen($fraction) !== 3) {
      return NULL;
    }
    if ($value2 > 59 || $value3 > 59) {
      $failure = ProblemCode::TimingFieldOutOfRange;
      return NULL;
    }
    $failure = NULL;
    return ((($value1 * 60) + $value2) * 60 + $value3) * 1000 + (int) $fraction;
  }

  /**
   * Parses a string that must be exactly one timestamp.
   *
   * @return int|null
   *   The time in milliseconds, or NULL when the string is anything else.
   */
  public static function parse(string $input): ?int {
    $position = 0;
    $result = self::collect($input, $position);
    return ($result !== NULL && $position === strlen($input)) ? $result : NULL;
  }

  /**
   * Formats milliseconds as a full WebVTT timestamp, hours included.
   */
  public static function format(int $milliseconds): string {
    $milliseconds = max(0, $milliseconds);
    $hours = intdiv($milliseconds, 3600000);
    $minutes = intdiv($milliseconds % 3600000, 60000);
    $seconds = intdiv($milliseconds % 60000, 1000);
    return sprintf('%02d:%02d:%02d.%03d', $hours, $minutes, $seconds, $milliseconds % 1000);
  }

  /**
   * Formats milliseconds for people: "4:05", or "1:02:05" past an hour.
   */
  public static function formatClock(int $milliseconds): string {
    $total = intdiv(max(0, $milliseconds), 1000);
    $hours = intdiv($total, 3600);
    $minutes = intdiv($total % 3600, 60);
    $seconds = $total % 60;
    if ($hours > 0) {
      return sprintf('%d:%02d:%02d', $hours, $minutes, $seconds);
    }
    return sprintf('%d:%02d', $minutes, $seconds);
  }

  /**
   * Formats milliseconds as an HTML valid duration string, e.g. "PT1M5S".
   *
   * Whole seconds only, matching what formatClock() shows.
   *
   * @see https://html.spec.whatwg.org/multipage/common-microsyntaxes.html#valid-duration-string
   */
  public static function formatDuration(int $milliseconds): string {
    $total = intdiv(max(0, $milliseconds), 1000);
    $hours = intdiv($total, 3600);
    $minutes = intdiv($total % 3600, 60);
    $seconds = $total % 60;
    $duration = 'PT';
    if ($hours > 0) {
      $duration .= $hours . 'H';
    }
    if ($minutes > 0) {
      $duration .= $minutes . 'M';
    }
    if ($seconds > 0 || $duration === 'PT') {
      $duration .= $seconds . 'S';
    }
    return $duration;
  }

  /**
   * Collects a run of ASCII digits.
   */
  private static function collectDigits(string $input, int &$position): string {
    $length = strspn($input, '0123456789', $position);
    $digits = substr($input, $position, $length);
    $position += $length;
    return $digits;
  }

}
