<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts_ai;

use Drupal\captions_transcripts\WebVtt\Timestamp;

/**
 * Turns speech-to-text output into WebVTT.
 *
 * Providers return timing in different shapes. This understands the ones the
 * common speech-to-text APIs use:
 * - WebVTT text, when the provider was asked for it;
 * - SubRip (SRT) text;
 * - a "segments" list with start, end (seconds) and text, as Whisper-style
 *   APIs return for a verbose JSON response, optionally with a "words" list
 *   giving each word's start and end;
 * - a "chunks" list with a [start, end] "timestamp" and text.
 * Anything else returns NULL; a CaptionDraftEvent subscriber can convert it.
 *
 * Long segments are split into cues that fit the line limits. When word
 * timings are known they set the split times; otherwise the time is shared
 * out by length, which is close enough for a draft a person will check.
 */
final class TranscriptionConverter {

  /**
   * Converts provider output.
   *
   * @param string $text
   *   The normalized text from the provider.
   * @param mixed $raw
   *   The raw provider output.
   * @param int $max_line_length
   *   Characters per caption line.
   * @param int $max_lines
   *   Lines per caption.
   *
   * @return string|null
   *   WebVTT, or NULL when the output carries no timing.
   */
  public function convert(string $text, mixed $raw, int $max_line_length = 42, int $max_lines = 2): ?string {
    $trimmed = ltrim($text, "\xEF\xBB\xBF \t\r\n");
    if (str_starts_with($trimmed, 'WEBVTT')) {
      return $this->normalize($trimmed);
    }
    if ($this->looksLikeSrt($trimmed)) {
      return $this->fromSrt($trimmed);
    }
    if (is_object($raw)) {
      $raw = json_decode((string) json_encode($raw), TRUE);
    }
    if (!is_array($raw)) {
      return NULL;
    }
    // A string response can arrive wrapped, for example as ['text' => VTT].
    foreach (['text', 'vtt', 'srt'] as $key) {
      if (isset($raw[$key]) && is_string($raw[$key]) && $raw[$key] !== $text) {
        $nested = $this->convert($raw[$key], NULL, $max_line_length, $max_lines);
        if ($nested !== NULL) {
          return $nested;
        }
      }
    }
    $words = $this->words($raw['words'] ?? []);
    if (isset($raw['segments']) && is_array($raw['segments'])) {
      $segments = [];
      foreach ($raw['segments'] as $segment) {
        if (is_array($segment) && isset($segment['start'], $segment['end'], $segment['text']) && is_numeric($segment['start']) && is_numeric($segment['end'])) {
          $segment_words = $words !== [] ? $words : $this->words($segment['words'] ?? []);
          $segments[] = [
            'start' => (float) $segment['start'],
            'end' => (float) $segment['end'],
            'text' => (string) $segment['text'],
            'words' => $segment_words,
          ];
        }
      }
      return $segments === [] ? NULL : $this->fromSegments($segments, $max_line_length, $max_lines);
    }
    if (isset($raw['chunks']) && is_array($raw['chunks'])) {
      $segments = [];
      foreach ($raw['chunks'] as $chunk) {
        $time = is_array($chunk) ? ($chunk['timestamp'] ?? NULL) : NULL;
        if (is_array($time) && isset($time[0], $time[1], $chunk['text']) && is_numeric($time[0]) && is_numeric($time[1])) {
          $segments[] = [
            'start' => (float) $time[0],
            'end' => (float) $time[1],
            'text' => (string) $chunk['text'],
            'words' => [],
          ];
        }
      }
      return $segments === [] ? NULL : $this->fromSegments($segments, $max_line_length, $max_lines);
    }
    if ($words !== []) {
      return $this->fromSegments([[
        'start' => $words[0]['start'],
        'end' => $words[count($words) - 1]['end'],
        'text' => implode(' ', array_column($words, 'word')),
        'words' => $words,
      ],
      ], $max_line_length, $max_lines);
    }
    return NULL;
  }

  /**
   * Converts SubRip text to WebVTT.
   */
  public function fromSrt(string $srt): string {
    $srt = str_replace(["\r\n", "\r"], "\n", $srt);
    $blocks = preg_split('/\n{2,}/', trim($srt)) ?: [];
    $cues = [];
    foreach ($blocks as $block) {
      $lines = explode("\n", trim($block));
      if (preg_match('/^\s*\d+\s*$/', $lines[0]) && isset($lines[1]) && str_contains($lines[1], '-->')) {
        array_shift($lines);
      }
      if (!preg_match('/^\s*(\d{1,2}:\d{2}:\d{2})[,.](\d{1,3})\s*-->\s*(\d{1,2}:\d{2}:\d{2})[,.](\d{1,3})/', $lines[0], $match)) {
        continue;
      }
      $start = $this->srtTime($match[1], $match[2]);
      $end = $this->srtTime($match[3], $match[4]);
      $text = [];
      foreach (array_slice($lines, 1) as $line) {
        $line = $this->srtLine($line);
        if ($line !== '') {
          $text[] = $line;
        }
      }
      if ($text !== [] && $end > $start) {
        $cues[] = Timestamp::format($start) . ' --> ' . Timestamp::format($end) . "\n" . implode("\n", $text);
      }
    }
    return $this->document($cues);
  }

  /**
   * Builds WebVTT from timed segments.
   *
   * @param list<array{start: float, end: float, text: string, words: list<array{start: float, end: float, word: string}>}> $segments
   *   Segments, times in seconds.
   * @param int $max_line_length
   *   Characters per caption line.
   * @param int $max_lines
   *   Lines per caption.
   */
  public function fromSegments(array $segments, int $max_line_length = 42, int $max_lines = 2): string {
    usort($segments, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
    $max_line_length = max(10, $max_line_length);
    $max_lines = max(1, $max_lines);
    $cues = [];
    $previous_start = 0;
    foreach ($segments as $segment) {
      $start = (int) round(max(0.0, $segment['start']) * 1000);
      $end = (int) round(max(0.0, $segment['end']) * 1000);
      $text = trim((string) preg_replace('/\s+/u', ' ', $segment['text']));
      if ($text === '' || $end <= $start) {
        continue;
      }
      foreach ($this->splitSegment($text, $start, $end, $segment['words'], $max_line_length, $max_lines) as [
        $cue_start,
        $cue_end,
        $lines,
      ]) {
        // Keep cues in start order even if a provider's segments overlap.
        $cue_start = max($cue_start, $previous_start);
        if ($cue_end <= $cue_start) {
          continue;
        }
        $previous_start = $cue_start;
        $escaped = array_map([$this, 'escape'], $lines);
        $cues[] = Timestamp::format($cue_start) . ' --> ' . Timestamp::format($cue_end) . "\n" . implode("\n", $escaped);
      }
    }
    return $this->document($cues);
  }

  /**
   * Splits one segment into cues that fit the line limits.
   *
   * @param string $text
   *   The segment text.
   * @param int $start
   *   The segment start, in milliseconds.
   * @param int $end
   *   The segment end, in milliseconds.
   * @param list<array{start: float, end: float, word: string}> $words
   *   Word timings, if the provider gave any.
   * @param int $max_line_length
   *   Characters per caption line.
   * @param int $max_lines
   *   Lines per caption.
   *
   * @return list<array{0: int, 1: int, 2: list<string>}>
   *   Cues: start, end and lines.
   */
  private function splitSegment(string $text, int $start, int $end, array $words, int $max_line_length, int $max_lines): array {
    $lines = $this->wrap($text, $max_line_length);
    if (count($lines) <= $max_lines) {
      return [[$start, $end, $lines]];
    }
    $groups = array_chunk($lines, max(1, $max_lines));
    $total = max(1, mb_strlen($text));
    $cues = [];
    $consumed = 0;
    $word_index = 0;
    $segment_words = array_values(array_filter($words, static fn (array $word): bool => $word['start'] * 1000 >= $start - 500 && $word['end'] * 1000 <= $end + 500));
    foreach ($groups as $index => $group) {
      $group_text = implode(' ', $group);
      $length = mb_strlen($group_text);
      $cue_start = $index === 0 ? $start : $start + (int) round(($end - $start) * $consumed / $total);
      $consumed += $length + 1;
      $cue_end = $index === count($groups) - 1 ? $end : $start + (int) round(($end - $start) * min($consumed, $total) / $total);
      if ($segment_words !== []) {
        // Word timings beat sharing time out by length.
        $count = count(preg_split('/\s+/u', $group_text) ?: []);
        $first = $segment_words[min($word_index, count($segment_words) - 1)];
        $last = $segment_words[min($word_index + $count - 1, count($segment_words) - 1)];
        $cue_start = $index === 0 ? $start : (int) round($first['start'] * 1000);
        $cue_end = $index === count($groups) - 1 ? $end : (int) round($last['end'] * 1000);
        $word_index += $count;
      }
      $cues[] = [$cue_start, max($cue_end, $cue_start + 1), $group];
    }
    return $cues;
  }

  /**
   * Wraps text into lines of at most a given length, breaking at spaces.
   *
   * @return list<string>
   *   The lines.
   */
  private function wrap(string $text, int $max): array {
    $lines = [];
    $line = '';
    foreach (preg_split('/\s+/u', $text) ?: [] as $word) {
      if ($line === '') {
        $line = $word;
      }
      elseif (mb_strlen($line . ' ' . $word) <= $max) {
        $line .= ' ' . $word;
      }
      else {
        $lines[] = $line;
        $line = $word;
      }
    }
    if ($line !== '') {
      $lines[] = $line;
    }
    return $lines;
  }

  /**
   * Reads a word timing list.
   *
   * @return list<array{start: float, end: float, word: string}>
   *   The words that have numeric times.
   */
  private function words(mixed $words): array {
    $list = [];
    if (!is_array($words)) {
      return $list;
    }
    foreach ($words as $word) {
      if (is_array($word) && isset($word['start'], $word['end']) && is_numeric($word['start']) && is_numeric($word['end'])) {
        $list[] = [
          'start' => (float) $word['start'],
          'end' => (float) $word['end'],
          'word' => trim((string) ($word['word'] ?? $word['text'] ?? '')),
        ];
      }
    }
    return $list;
  }

  /**
   * Whether text is SubRip.
   */
  private function looksLikeSrt(string $text): bool {
    return (bool) preg_match('/^\s*\d+\s*\R\s*\d{1,2}:\d{2}:\d{2}[,.]\d{1,3}\s*-->/', $text);
  }

  /**
   * Converts an SRT time to milliseconds.
   */
  private function srtTime(string $clock, string $fraction): int {
    [$hours, $minutes, $seconds] = array_map('intval', explode(':', $clock));
    return (($hours * 60 + $minutes) * 60 + $seconds) * 1000 + (int) str_pad($fraction, 3, '0');
  }

  /**
   * Converts one SRT text line to WebVTT cue text.
   *
   * SRT files use <i>, <b>, <u> and <font>; WebVTT keeps the first three.
   */
  private function srtLine(string $line): string {
    $line = trim($line);
    $kept = [];
    $line = (string) preg_replace_callback('#</?([ibu])>#i', static function (array $match) use (&$kept): string {
      $token = "\x01" . count($kept) . "\x02";
      $kept[] = strtolower($match[0]);
      return $token;
    }, $line);
    $line = strip_tags($line);
    $line = $this->escape(html_entity_decode($line, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    return (string) preg_replace_callback("/\x01(\d+)\x02/", static fn (array $match): string => $kept[(int) $match[1]] ?? '', $line);
  }

  /**
   * Escapes text for a WebVTT cue.
   */
  private function escape(string $text): string {
    return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
  }

  /**
   * Normalizes line endings of WebVTT text.
   */
  private function normalize(string $vtt): string {
    return rtrim(str_replace(["\r\n", "\r"], "\n", $vtt), "\n") . "\n";
  }

  /**
   * Builds a WebVTT document from cue blocks.
   *
   * @param list<string> $cues
   *   Cue blocks.
   */
  private function document(array $cues): string {
    return "WEBVTT\n\n" . implode("\n\n", $cues) . "\n";
  }

}
