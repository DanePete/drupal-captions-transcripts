<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\WebVtt;

/**
 * Parses and validates WebVTT files.
 *
 * The block structure follows the spec's parser algorithm (section 6.1), so
 * the cues returned are the ones a browser would keep. Validation is layered
 * on top: anything a browser silently drops (an unreadable timing line, text
 * outside any cue, a "<" that swallows the words after it) is an error, as are
 * a few policy rules; syntax that browsers tolerate but the authoring rules
 * forbid is a warning.
 *
 * @see https://www.w3.org/TR/webvtt1/#file-parsing
 */
final class WebVttParser {

  /**
   * The default size limit. A three-hour film's captions are about 300 KB.
   */
  public const DEFAULT_MAX_BYTES = 4 * 1024 * 1024;

  /**
   * Cue settings the authoring syntax defines.
   */
  private const CUE_SETTINGS = ['vertical', 'line', 'position', 'size', 'align', 'region'];

  /**
   * Region settings the authoring syntax defines.
   */
  private const REGION_SETTINGS = ['id', 'width', 'lines', 'regionanchor', 'viewportanchor', 'scroll'];

  /**
   * CSS that would make a browser fetch something, or hide such a fetch.
   *
   * A STYLE block is CSS from an uploaded file running on every page that
   * shows the video, so it may style cues but never load anything.
   */
  private const STYLE_FORBIDDEN = ['url(', '@import', 'image(', 'image-set(', 'cross-fade(', 'element(', 'src(', '\\'];

  /**
   * The file split into lines.
   *
   * @var list<string>
   */
  private array $lines = [];

  /**
   * The index of the next line to read.
   */
  private int $index = 0;

  /**
   * Whether a cue has been collected yet.
   */
  private bool $seenCue = FALSE;

  /**
   * Whether the previous block ended at a "-->" line inside its text.
   */
  private bool $arrowBreak = FALSE;

  /**
   * Whether that block was a comment, so the next one is the comment's rest.
   */
  private bool $noteBreak = FALSE;

  /**
   * The latest cue start seen, in milliseconds.
   */
  private ?int $latestStart = NULL;

  /**
   * Problems found so far.
   *
   * @var list<\Drupal\captions_transcripts\WebVtt\Problem>
   */
  private array $problems = [];

  /**
   * Error and warning totals, including problems past the storage limit.
   *
   * @var array{error: int, warning: int}
   */
  private array $counts = ['error' => 0, 'warning' => 0];

  /**
   * The cues collected.
   *
   * @var list<\Drupal\captions_transcripts\WebVtt\Cue>
   */
  private array $cues = [];

  /**
   * Identifiers of the cues collected, as keys.
   *
   * @var array<string, true>
   */
  private array $cueIds = [];

  /**
   * CSS from STYLE blocks.
   *
   * @var list<string>
   */
  private array $styles = [];

  /**
   * Region identifiers defined so far.
   *
   * @var list<string>
   */
  private array $regions = [];

  /**
   * Constructs a WebVttParser.
   *
   * @param int $maxBytes
   *   Files larger than this are rejected without being parsed.
   * @param int $maxProblems
   *   How many problems to keep; the rest are only counted.
   */
  public function __construct(
    private readonly int $maxBytes = self::DEFAULT_MAX_BYTES,
    private readonly int $maxProblems = 200,
  ) {}

  /**
   * Parses a WebVTT file.
   *
   * @param string $data
   *   The raw bytes of the file.
   */
  public function parse(string $data): ParseResult {
    $this->reset();

    if (strlen($data) > $this->maxBytes) {
      $this->addProblem(ProblemCode::FileTooLarge, 0, ['size' => strlen($data), 'max' => $this->maxBytes]);
      return $this->result();
    }

    // UTF-8 decoding strips one byte order mark.
    if (str_starts_with($data, "\xEF\xBB\xBF")) {
      $data = substr($data, 3);
    }
    if (!mb_check_encoding($data, 'UTF-8')) {
      $this->addProblem(ProblemCode::InvalidUtf8, $this->firstLineWhere($data, static fn (string $line): bool => !mb_check_encoding($line, 'UTF-8')));
      $data = mb_scrub($data, 'UTF-8');
    }
    if (str_contains($data, "\0")) {
      $this->addProblem(ProblemCode::NulCharacter, $this->firstLineWhere($data, static fn (string $line): bool => str_contains($line, "\0")));
      $data = str_replace("\0", "\u{FFFD}", $data);
    }
    $data = str_replace(["\r\n", "\r"], "\n", $data);
    $this->lines = explode("\n", $data);
    $count = count($this->lines);

    $first = $this->lines[0];
    if (!preg_match('/^WEBVTT(?:[ \t]|$)/', $first)) {
      $this->addProblem($this->looksLikeSrt() ? ProblemCode::LooksLikeSrt : ProblemCode::MissingSignature, 1, ['text' => $this->shorten($first)]);
      return $this->result();
    }
    $header = trim(substr($first, 6));

    $this->index = 1;
    if ($this->index < $count) {
      if ($this->lines[$this->index] !== '') {
        $this->collectHeaderBlock();
      }
      else {
        $this->index++;
      }
      $this->skipBlankLines();
      while ($this->index < $count) {
        $this->collectBlock();
        $this->skipBlankLines();
      }
    }

    if ($this->cues === []) {
      $this->addProblem(ProblemCode::NoCues, 0);
    }
    return $this->result($header);
  }

  /**
   * Resets the parser state between files.
   */
  private function reset(): void {
    $this->lines = [];
    $this->index = 0;
    $this->seenCue = FALSE;
    $this->arrowBreak = FALSE;
    $this->noteBreak = FALSE;
    $this->latestStart = NULL;
    $this->problems = [];
    $this->counts = ['error' => 0, 'warning' => 0];
    $this->cues = [];
    $this->cueIds = [];
    $this->styles = [];
    $this->regions = [];
  }

  /**
   * Builds the result from the parser state.
   */
  private function result(string $header = ''): ParseResult {
    $problems = $this->problems;
    usort($problems, static fn (Problem $a, Problem $b): int => $a->line <=> $b->line);
    return new ParseResult($this->cues, $problems, $this->counts['error'], $this->counts['warning'], $header, $this->styles, $this->regions);
  }

  /**
   * Skips empty lines between blocks.
   */
  private function skipBlankLines(): void {
    $count = count($this->lines);
    while ($this->index < $count && $this->lines[$this->index] === '') {
      $this->index++;
    }
  }

  /**
   * Collects the lines that directly follow the WEBVTT line.
   *
   * Browsers ignore them. Older drafts allowed metadata here ("Kind:",
   * "Language:") and some tools still write it, so it is a warning.
   */
  private function collectHeaderBlock(): void {
    $start = $this->index + 1;
    $count = count($this->lines);
    $collected = FALSE;
    while ($this->index < $count) {
      $line = $this->lines[$this->index];
      if ($line === '') {
        break;
      }
      if (str_contains($line, '-->')) {
        // A cue right under the header: browsers still read it, but the
        // syntax wants a blank line first.
        $this->addProblem(ProblemCode::MissingBlankLine, $this->index + 1);
        break;
      }
      $collected = TRUE;
      $this->index++;
    }
    if ($collected) {
      $this->addProblem(ProblemCode::HeaderTextIgnored, $start);
    }
  }

  /**
   * Collects one block after the header: a cue, STYLE, REGION or comment.
   */
  private function collectBlock(): void {
    $count = count($this->lines);
    $line_count = 0;
    $previous = $this->index;
    $block_line = $this->index + 1;
    $buffer = '';
    $seen_arrow = FALSE;
    $cue = NULL;
    $timing_failed = FALSE;
    $style = FALSE;
    $region = FALSE;
    $after_arrow_break = $this->arrowBreak;
    $this->arrowBreak = FALSE;
    // A comment, or the rest of one that an arrow split off.
    $in_note = $after_arrow_break && $this->noteBreak;
    $this->noteBreak = FALSE;

    while ($this->index < $count) {
      $line_number = $this->index + 1;
      $line = $this->lines[$this->index];
      $line_count++;
      $seen_eof = $this->index === $count - 1;
      $this->index++;
      if ($line_count === 1 && preg_match('/^NOTE(?:[ \t]|$)/', $line)) {
        $in_note = TRUE;
      }

      if (str_contains($line, '-->')) {
        if ($line_count === 1 || ($line_count === 2 && !$seen_arrow)) {
          $seen_arrow = TRUE;
          $previous = $this->index;
          $cue = $this->collectTimings($line, $line_number, $buffer, $after_arrow_break, $in_note);
          if ($cue === NULL) {
            $timing_failed = TRUE;
          }
          else {
            $buffer = '';
            $this->seenCue = TRUE;
            // A timing line under "NOTE" makes a cue with that identifier.
            $in_note = FALSE;
          }
        }
        else {
          // The line belongs to the next block: either the next cue's
          // timing after a missing blank line, or "-->" inside cue text.
          $this->index = $previous;
          $this->arrowBreak = TRUE;
          $this->noteBreak = $in_note;
          break;
        }
      }
      elseif ($line === '') {
        break;
      }
      else {
        if ($line_count === 2 && !$this->seenCue && $cue === NULL && !$timing_failed) {
          if (preg_match('/^STYLE[\t\n\f\r ]*$/', $buffer)) {
            $style = TRUE;
            $buffer = '';
          }
          elseif (preg_match('/^REGION[\t\n\f\r ]*$/', $buffer)) {
            $region = TRUE;
            $buffer = '';
          }
        }
        if ($buffer !== '') {
          $buffer .= "\n";
        }
        $buffer .= $line;
        $previous = $this->index;
      }
      if ($seen_eof) {
        break;
      }
    }

    if ($cue !== NULL) {
      $this->finishCue($cue, $buffer);
      return;
    }
    if ($style) {
      $this->collectStyle($buffer, $block_line);
      return;
    }
    if ($region) {
      $this->collectRegion($buffer, $block_line);
      return;
    }
    if ($timing_failed || $buffer === '') {
      return;
    }
    if (preg_match('/^NOTE(?:[ \t\n]|$)/', $buffer)) {
      return;
    }
    if ($this->seenCue && preg_match('/^(STYLE|REGION)[\t ]*\n/', $buffer, $match)) {
      $this->addProblem($match[1] === 'STYLE' ? ProblemCode::StyleAfterCues : ProblemCode::RegionAfterCues, $block_line);
      return;
    }
    $this->addProblem(ProblemCode::OrphanText, $block_line, ['text' => $this->shorten($buffer)]);
  }

  /**
   * Reads a timing line, the spec's "collect WebVTT cue timings and settings".
   *
   * @return array{id: string, start: int, end: int, settings: array<string, string>, line: int}|null
   *   The cue so far, or NULL when the line is not a timing line.
   */
  private function collectTimings(string $line, int $line_number, string $id, bool $after_arrow_break, bool $in_note = FALSE): ?array {
    $position = 0;
    $canonical = TRUE;
    $start_canonical = TRUE;
    $end_canonical = TRUE;
    $end = NULL;
    $this->skipWhitespace($line, $position);
    $failure = NULL;
    $start = Timestamp::collect($line, $position, $failure, $start_canonical);
    if ($start !== NULL) {
      $before_arrow = $position;
      $this->skipWhitespace($line, $position);
      if ($position === $before_arrow) {
        $canonical = FALSE;
      }
      if (substr($line, $position, 3) !== '-->') {
        $start = NULL;
        $failure = ProblemCode::TimingMalformed;
      }
      else {
        $position += 3;
        $after_arrow = $position;
        $this->skipWhitespace($line, $position);
        if ($position === $after_arrow) {
          $canonical = FALSE;
        }
        $end = Timestamp::collect($line, $position, $failure, $end_canonical);
        if ($end === NULL) {
          $start = NULL;
        }
        else {
          $canonical = $canonical && $start_canonical && $end_canonical;
        }
      }
    }
    if ($start === NULL) {
      // Comment text with an arrow in it: browsers read the line as a
      // failed timing line and skip the rest of the block, which is comment
      // text too, so nothing shown is lost. A line that starts like a time
      // is a cue whose timing is broken, which is.
      if ($in_note && !preg_match('/^[\t\n\f\r ]*[0-9]/', $line)) {
        $failure = ProblemCode::NoteContainsArrow;
      }
      $this->addProblem($failure ?? ProblemCode::TimingMalformed, $line_number, [
        'text' => $this->shorten($line),
        'context' => $after_arrow_break ? 'text' : 'timing',
      ]);
      return NULL;
    }
    if (!$canonical) {
      $this->addProblem(ProblemCode::NonCanonicalTimestamp, $line_number);
    }
    if ($after_arrow_break) {
      $this->addProblem(ProblemCode::MissingBlankLine, $line_number);
    }
    $remainder = substr($line, $position);
    return [
      'id' => $id,
      'start' => $start,
      'end' => $end,
      'settings' => $this->parseCueSettings($remainder, $line_number),
      'line' => $line_number,
    ];
  }

  /**
   * Validates a completed cue and keeps it.
   *
   * @param array{id: string, start: int, end: int, settings: array<string, string>, line: int} $cue
   *   The cue from its timing line.
   * @param string $text
   *   The cue payload.
   */
  private function finishCue(array $cue, string $text): void {
    $line = $cue['line'];
    if ($cue['end'] <= $cue['start']) {
      $this->addProblem(ProblemCode::CueEndNotAfterStart, $line, [
        'start' => Timestamp::format($cue['start']),
        'end' => Timestamp::format($cue['end']),
      ]);
    }
    // Compared with the latest start so far, so one stray cue does not hide
    // the ones after it.
    if ($this->latestStart !== NULL && $cue['start'] < $this->latestStart) {
      $this->addProblem(ProblemCode::CueOutOfOrder, $line, [
        'start' => Timestamp::format($cue['start']),
        'previous' => Timestamp::format($this->latestStart),
      ]);
    }
    $this->latestStart = max($this->latestStart ?? $cue['start'], $cue['start']);
    if ($cue['id'] !== '') {
      // A set, not a scan of the cues so far: tens of thousands of distinct
      // identifiers would otherwise make the file quadratic to parse.
      if (isset($this->cueIds[$cue['id']])) {
        $this->addProblem(ProblemCode::DuplicateCueId, $line - 1, ['id' => $this->shorten($cue['id'])]);
      }
      $this->cueIds[$cue['id']] = TRUE;
    }
    if (trim($text) === '') {
      $this->addProblem(ProblemCode::EmptyCue, $line);
    }
    else {
      $result = (new CueTextParser())->parse($text, NULL, $cue['start'], $cue['end']);
      $kept = ['error' => 0, 'warning' => 0];
      foreach ($result->problems as $problem) {
        $this->addProblem($problem->code, $line + 1 + $problem->line, $problem->args);
        $kept[$problem->code->severity()->value]++;
      }
      // The cue text parser stores a bounded number of problems and only
      // counts the rest; carry those counts into the file totals.
      $this->counts['error'] += $result->errorCount - $kept['error'];
      $this->counts['warning'] += $result->warningCount - $kept['warning'];
    }
    $this->cues[] = new Cue($cue['id'], $cue['start'], $cue['end'], $text, $cue['settings'], $line);
  }

  /**
   * Parses cue settings, keeping the well-formed ones.
   *
   * @return array<string, string>
   *   Settings keyed by name.
   */
  private function parseCueSettings(string $input, int $line): array {
    $settings = [];
    foreach (preg_split('/[\t\n\f\r ]+/', $input, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $setting) {
      $colon = strpos($setting, ':');
      if ($colon === FALSE || $colon === 0 || $colon === strlen($setting) - 1) {
        $this->addProblem(ProblemCode::InvalidCueSetting, $line, ['name' => $this->shorten($setting), 'value' => '']);
        continue;
      }
      $name = substr($setting, 0, $colon);
      $value = substr($setting, $colon + 1);
      if (!in_array($name, self::CUE_SETTINGS, TRUE)) {
        $this->addProblem(ProblemCode::UnknownCueSetting, $line, ['name' => $this->shorten($name)]);
        continue;
      }
      if (isset($settings[$name])) {
        $this->addProblem(ProblemCode::DuplicateCueSetting, $line, ['name' => $name]);
      }
      if (!$this->isValidCueSetting($name, $value)) {
        $this->addProblem(ProblemCode::InvalidCueSetting, $line, ['name' => $name, 'value' => $this->shorten($value)]);
        continue;
      }
      if ($name === 'region' && !in_array($value, $this->regions, TRUE)) {
        $this->addProblem(ProblemCode::UnknownRegion, $line, ['id' => $this->shorten($value)]);
        continue;
      }
      $settings[$name] = $value;
    }
    return $settings;
  }

  /**
   * Whether a cue setting value follows the authoring syntax.
   */
  private function isValidCueSetting(string $name, string $value): bool {
    $percentage = '[0-9]+(?:\.[0-9]+)?%';
    $valid = match ($name) {
      'vertical' => in_array($value, ['rl', 'lr'], TRUE),
      'line' => (bool) preg_match('/^(?:' . $percentage . '|-?[0-9]+)(?:,(?:start|center|end))?$/', $value),
      'position' => (bool) preg_match('/^' . $percentage . '(?:,(?:line-left|center|line-right))?$/', $value),
      'size' => (bool) preg_match('/^' . $percentage . '$/', $value),
      'align' => in_array($value, ['start', 'center', 'end', 'left', 'right'], TRUE),
      'region' => $value !== '' && !str_contains($value, '-->'),
      default => FALSE,
    };
    if ($valid && in_array($name, ['line', 'position', 'size'], TRUE) && preg_match('/^(-?[0-9.]+)%/', $value, $match)) {
      $valid = (float) $match[1] >= 0 && (float) $match[1] <= 100;
    }
    return $valid;
  }

  /**
   * Keeps a STYLE block, refusing CSS that loads anything.
   */
  private function collectStyle(string $css, int $line): void {
    $lower = strtolower($css);
    foreach (self::STYLE_FORBIDDEN as $needle) {
      if (str_contains($lower, $needle)) {
        $this->addProblem(ProblemCode::StyleExternalResource, $line, ['text' => $needle]);
        return;
      }
    }
    $this->styles[] = $css;
  }

  /**
   * Validates a REGION block and records its identifier.
   */
  private function collectRegion(string $settings, int $line): void {
    $id = NULL;
    $percentage = '/^[0-9]+(?:\.[0-9]+)?%$/';
    foreach (preg_split('/[\t\n\f\r ]+/', $settings, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $setting) {
      $colon = strpos($setting, ':');
      $name = $colon === FALSE ? $setting : substr($setting, 0, $colon);
      $value = $colon === FALSE ? '' : substr($setting, $colon + 1);
      $valid = match ($name) {
        'id' => $value !== '' && !str_contains($value, '-->'),
        'width' => (bool) preg_match($percentage, $value) && (float) $value <= 100,
        'lines' => (bool) preg_match('/^[0-9]+$/', $value),
        'regionanchor', 'viewportanchor' => $this->isPercentagePair($value),
        'scroll' => $value === 'up',
        default => FALSE,
      };
      if (!in_array($name, self::REGION_SETTINGS, TRUE) || !$valid) {
        $this->addProblem(ProblemCode::InvalidRegionSetting, $line, [
          'name' => $this->shorten($name),
          'value' => $this->shorten($value),
        ]);
        continue;
      }
      if ($name === 'id') {
        $id = $value;
      }
    }
    if ($id === NULL) {
      $this->addProblem(ProblemCode::RegionWithoutId, $line);
      return;
    }
    $this->regions[] = $id;
  }

  /**
   * Whether a value is two WebVTT percentages separated by a comma.
   */
  private function isPercentagePair(string $value): bool {
    if (!preg_match('/^([0-9]+(?:\.[0-9]+)?)%,([0-9]+(?:\.[0-9]+)?)%$/', $value, $match)) {
      return FALSE;
    }
    return (float) $match[1] <= 100 && (float) $match[2] <= 100;
  }

  /**
   * Advances past ASCII whitespace.
   */
  private function skipWhitespace(string $line, int &$position): void {
    $position += strspn($line, "\t\n\f\r ", $position);
  }

  /**
   * Whether a file without the signature is really SubRip (.srt).
   */
  private function looksLikeSrt(): bool {
    $lines = array_values(array_filter(array_slice($this->lines, 0, 6), static fn (string $line): bool => trim($line) !== ''));
    return isset($lines[1])
      && preg_match('/^\s*[0-9]+\s*$/', $lines[0])
      && preg_match('/^\s*[0-9]{1,2}:[0-9]{2}:[0-9]{2}[,.][0-9]{1,3}\s*-->/', $lines[1]);
  }

  /**
   * Finds the 1-based number of the first raw line matching a test.
   *
   * @param string $data
   *   The raw file contents.
   * @param callable(string): bool $test
   *   The test.
   */
  private function firstLineWhere(string $data, callable $test): int {
    foreach (preg_split('/\r\n|\r|\n/', $data) ?: [] as $index => $line) {
      if ($test($line)) {
        return $index + 1;
      }
    }
    return 0;
  }

  /**
   * Shortens text for use in a message.
   */
  private function shorten(string $text): string {
    $text = str_replace("\n", ' ', $text);
    return mb_strlen($text) > 60 ? mb_substr($text, 0, 60) . '…' : $text;
  }

  /**
   * Records a problem, keeping at most the configured number.
   *
   * @param \Drupal\captions_transcripts\WebVtt\ProblemCode $code
   *   The problem.
   * @param int $line
   *   The 1-based line, or 0 for the whole file.
   * @param array<string, string|int> $args
   *   Message arguments.
   */
  private function addProblem(ProblemCode $code, int $line, array $args = []): void {
    $this->counts[$code->severity()->value]++;
    if (count($this->problems) < $this->maxProblems) {
      $this->problems[] = new Problem($code, $line, $args);
    }
  }

}
