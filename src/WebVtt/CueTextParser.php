<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\WebVtt;

/**
 * Parses WebVTT caption or subtitle cue text into a node tree.
 *
 * Follows the tokenizer and tree construction of the WebVTT spec section 6.4,
 * so the tree matches what browsers build, and records authoring problems on
 * the way: tags browsers ignore, and text they silently drop (a bare "<").
 *
 * The tree carries decoded text only. Nothing here produces HTML; output code
 * maps the known node types onto a fixed set of elements and escapes text.
 *
 * @see https://www.w3.org/TR/webvtt1/#webvtt-cue-text-parsing-rules
 */
final class CueTextParser {

  /**
   * HTML named references that browsers decode without a trailing semicolon.
   *
   * @see https://html.spec.whatwg.org/multipage/named-characters.html
   */
  private const LEGACY_REFERENCES = [
    'AElig', 'AMP', 'Aacute', 'Acirc', 'Agrave', 'Aring', 'Atilde', 'Auml',
    'COPY', 'Ccedil', 'ETH', 'Eacute', 'Ecirc', 'Egrave', 'Euml', 'GT',
    'Iacute', 'Icirc', 'Igrave', 'Iuml', 'LT', 'Ntilde', 'Oacute', 'Ocirc',
    'Ograve', 'Oslash', 'Otilde', 'Ouml', 'QUOT', 'REG', 'THORN', 'Uacute',
    'Ucirc', 'Ugrave', 'Uuml', 'Yacute', 'aacute', 'acirc', 'acute', 'aelig',
    'agrave', 'amp', 'aring', 'atilde', 'auml', 'brvbar', 'ccedil', 'cedil',
    'cent', 'copy', 'curren', 'deg', 'divide', 'eacute', 'ecirc', 'egrave',
    'eth', 'euml', 'frac12', 'frac14', 'frac34', 'gt', 'iacute', 'icirc',
    'iexcl', 'igrave', 'iquest', 'iuml', 'laquo', 'lt', 'macr', 'micro',
    'middot', 'nbsp', 'not', 'ntilde', 'oacute', 'ocirc', 'ograve', 'ordf',
    'ordm', 'oslash', 'otilde', 'ouml', 'para', 'plusmn', 'pound', 'quot',
    'raquo', 'reg', 'sect', 'shy', 'sup1', 'sup2', 'sup3', 'szlig', 'thorn',
    'times', 'uacute', 'ucirc', 'ugrave', 'uml', 'uuml', 'yacute', 'yen',
    'yuml',
  ];

  /**
   * Code points HTML remaps when written as numeric references from C1 range.
   */
  private const C1_REPLACEMENTS = [
    0x80 => 0x20AC,
    0x82 => 0x201A,
    0x83 => 0x0192,
    0x84 => 0x201E,
    0x85 => 0x2026,
    0x86 => 0x2020,
    0x87 => 0x2021,
    0x88 => 0x02C6,
    0x89 => 0x2030,
    0x8A => 0x0160,
    0x8B => 0x2039,
    0x8C => 0x0152,
    0x8E => 0x017D,
    0x91 => 0x2018,
    0x92 => 0x2019,
    0x93 => 0x201C,
    0x94 => 0x201D,
    0x95 => 0x2022,
    0x96 => 0x2013,
    0x97 => 0x2014,
    0x98 => 0x02DC,
    0x99 => 0x2122,
    0x9A => 0x0161,
    0x9B => 0x203A,
    0x9C => 0x0153,
    0x9E => 0x017E,
    0x9F => 0x0178,
  ];

  /**
   * The text being tokenized.
   */
  private string $input = '';

  /**
   * The byte offset of the tokenizer.
   */
  private int $position = 0;

  /**
   * Problems found, with lines relative to the first line of the cue text.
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
   * The byte offset up to which newlines have been counted.
   */
  private int $linePosition = 0;

  /**
   * The newlines before $linePosition.
   */
  private int $lineNumber = 0;

  /**
   * The deepest nesting of spans kept.
   *
   * No real caption nests this far. The cap keeps a hostile file from
   * building a tree that recursive code, or PHP's own destructor, cannot walk.
   */
  public const MAX_DEPTH = 64;

  /**
   * The most nodes kept for one cue.
   *
   * A real cue holds a few dozen. Past this the rest of the text is dropped
   * and reported, so a cue of a hundred thousand short elements cannot use
   * more memory than the file it came from is worth.
   */
  public const MAX_NODES = 10000;

  /**
   * The most problems stored per cue; the rest are only counted.
   */
  public const MAX_PROBLEMS = 50;

  /**
   * Parses cue text.
   *
   * @param string $text
   *   The cue payload, lines separated by "\n".
   * @param string|null $language
   *   The fallback language: the track's srclang, if known.
   * @param int|null $cue_start
   *   The cue start in milliseconds, to check inline timestamps against.
   * @param int|null $cue_end
   *   The cue end in milliseconds, to check inline timestamps against.
   *
   * @return \Drupal\captions_transcripts\WebVtt\CueTextResult
   *   The node tree and the problems, lines counted from 0 at the first line.
   */
  public function parse(string $text, ?string $language = NULL, ?int $cue_start = NULL, ?int $cue_end = NULL): CueTextResult {
    $this->input = $text;
    $this->position = 0;
    $this->problems = [];
    $this->counts = ['error' => 0, 'warning' => 0];
    $this->linePosition = 0;
    $this->lineNumber = 0;

    $root = new CueNode(NodeType::Root, language: $language);
    // The open spans, root first. A stack rather than parent pointers keeps
    // the tree free of reference cycles, which the garbage collector would
    // otherwise have to walk on long files.
    $open = [$root];
    $current = $root;
    $languages = $language !== NULL ? [$language] : [];
    $last_timestamp = $cue_start;
    // Keyed by tag name: a file of distinct unknown tags must not make the
    // membership test quadratic.
    $unknown_tags = [];
    $length = strlen($text);
    $nodes = 0;

    while ($this->position < $length) {
      $offset = $this->position;
      if ($nodes > self::MAX_NODES) {
        $this->addProblem(ProblemCode::CueTooComplex, $offset, ['max' => self::MAX_NODES]);
        break;
      }
      $token = $this->nextToken();
      switch ($token['type']) {
        case 'string':
          $current->append(new CueNode(NodeType::Text, $token['value']));
          $nodes++;
          break;

        case 'start':
          $name = $token['name'];
          $type = NodeType::fromTagName($name);
          if ($name === '') {
            $this->addProblem(ProblemCode::TextDropped, $offset, ['text' => $this->excerpt($offset)]);
            break;
          }
          // A tag the cue ends inside, with no ">", takes the rest of the cue
          // with it: "Press <Enter to continue" shows only "Press ". Only a
          // known tag name with nothing after it loses no words.
          if (!$token['terminated'] && ($type === NULL || ($token['annotation'] ?? '') !== '')) {
            $this->addProblem(ProblemCode::TextDropped, $offset, ['text' => $this->excerpt($offset)]);
            if ($type === NULL) {
              break;
            }
          }
          if ($type === NULL) {
            if (!isset($unknown_tags[$name])) {
              $unknown_tags[$name] = TRUE;
              $this->addProblem(ProblemCode::UnknownTag, $offset, ['tag' => $name]);
            }
            break;
          }
          if ($type === NodeType::RubyText && $current->type !== NodeType::Ruby) {
            $this->addProblem(ProblemCode::MisplacedRubyText, $offset);
            break;
          }
          if (count($open) > self::MAX_DEPTH) {
            $this->addProblem(ProblemCode::NestingTooDeep, $offset, ['max' => self::MAX_DEPTH]);
            break;
          }
          $annotation = $token['annotation'];
          $value = '';
          if ($type === NodeType::Voice || $type === NodeType::Language) {
            if ($annotation === NULL || $annotation === '') {
              $this->addProblem(ProblemCode::MissingAnnotation, $offset, ['tag' => $name]);
            }
            elseif ($type === NodeType::Language && !LanguageTag::isWellFormed($annotation)) {
              $this->addProblem(ProblemCode::InvalidLanguageTag, $offset, ['value' => $annotation]);
            }
            if ($type === NodeType::Voice) {
              $value = $annotation ?? '';
            }
            else {
              $languages[] = $annotation ?? '';
            }
          }
          $classes = array_values(array_filter($token['classes'], static fn (string $class): bool => $class !== ''));
          $node_language = $languages === [] ? NULL : $languages[count($languages) - 1];
          $current = $current->append(new CueNode($type, $value, $classes, $node_language));
          $open[] = $current;
          $nodes++;
          break;

        case 'end':
          $name = $token['name'];
          $closes = match ($name) {
            'c' => $current->type === NodeType::ClassSpan,
            'i' => $current->type === NodeType::Italic,
            'b' => $current->type === NodeType::Bold,
            'u' => $current->type === NodeType::Underline,
            'ruby' => $current->type === NodeType::Ruby,
            'rt' => $current->type === NodeType::RubyText,
            'v' => $current->type === NodeType::Voice,
            default => FALSE,
          };
          if ($closes && count($open) > 1) {
            array_pop($open);
            $current = $open[count($open) - 1];
          }
          elseif ($name === 'lang' && $current->type === NodeType::Language && count($open) > 1) {
            array_pop($open);
            $current = $open[count($open) - 1];
            array_pop($languages);
          }
          elseif ($name === 'ruby' && $current->type === NodeType::RubyText && count($open) > 2) {
            array_pop($open);
            array_pop($open);
            $current = $open[count($open) - 1];
          }
          elseif (NodeType::fromTagName($name) !== NULL) {
            $this->addProblem(ProblemCode::UnmatchedEndTag, $offset, ['tag' => $name]);
          }
          elseif (!$token['terminated']) {
            // "</b right there" with no ">" takes the words with it.
            $this->addProblem(ProblemCode::TextDropped, $offset, ['text' => $this->excerpt($offset)]);
          }
          elseif (!isset($unknown_tags[$name])) {
            // Unknown tags are reported once, at their start tag if any.
            $unknown_tags[$name] = TRUE;
            $this->addProblem(ProblemCode::UnknownTag, $offset, ['tag' => $name]);
          }
          break;

        case 'timestamp':
          $time = Timestamp::parse($token['value']);
          if ($time === NULL) {
            // The text inside the brackets is consumed and never shown, which
            // is how "I <3 you" loses everything after the "<".
            $this->addProblem(ProblemCode::InvalidCueTimestamp, $offset, ['text' => $this->excerpt($offset)]);
            break;
          }
          $in_range = ($last_timestamp === NULL || $time > $last_timestamp)
            && ($cue_end === NULL || $time < $cue_end);
          if (!$in_range) {
            $this->addProblem(ProblemCode::CueTimestampOutOfRange, $offset, ['time' => Timestamp::format($time)]);
          }
          $last_timestamp = max($last_timestamp ?? $time, $time);
          $current->append(new CueNode(NodeType::Timestamp, timestamp: $time));
          $nodes++;
          break;
      }
    }

    $this->reportUnclosed($root, $open);

    $problems = $this->problems;
    $counts = $this->counts;
    $this->input = '';
    $this->problems = [];
    return new CueTextResult($root, $problems, $counts['error'], $counts['warning']);
  }

  /**
   * Reports spans still open at the end of the text.
   *
   * A voice span may omit its end tag when it is the whole cue, and the last
   * ruby text may omit </rt>; anything else left open is non-conforming.
   *
   * @param \Drupal\captions_transcripts\WebVtt\CueNode $root
   *   The root node.
   * @param list<\Drupal\captions_transcripts\WebVtt\CueNode> $open
   *   The spans still open, root first.
   */
  private function reportUnclosed(CueNode $root, array $open): void {
    for ($depth = count($open) - 1; $depth > 0; $depth--) {
      $node = $open[$depth];
      $allowed = ($node->type === NodeType::Voice && $depth === 1 && count($root->children) === 1)
        || ($node->type === NodeType::RubyText);
      if (!$allowed) {
        $this->addProblem(ProblemCode::UnclosedTag, strlen($this->input), ['tag' => $node->type->value]);
      }
    }
  }

  /**
   * Emits the next token, following the spec's tokenizer states.
   *
   * @return array{type: string, value: string, name: string, classes: list<string>, annotation: ?string, terminated: bool}
   *   The token.
   */
  private function nextToken(): array {
    $input = $this->input;
    $length = strlen($input);
    $state = 'data';
    $result = '';
    $buffer = '';
    $classes = [];
    $annotation = NULL;

    while (TRUE) {
      $eof = $this->position >= $length;
      $c = $eof ? '' : $input[$this->position];

      switch ($state) {
        case 'data':
          if ($c === '&') {
            $result .= $this->consumeReference(FALSE);
            continue 2;
          }
          if ($c === '<') {
            if ($result === '') {
              $state = 'tag';
              $this->position++;
              continue 2;
            }
            return $this->token('string', $result);
          }
          if ($eof) {
            return $this->token('string', $result);
          }
          $result .= $c;
          $this->position++;
          continue 2;

        case 'tag':
          if ($c === "\t" || $c === "\n" || $c === "\f" || $c === ' ') {
            $state = 'annotation';
            $this->position++;
            continue 2;
          }
          if ($c === '.') {
            $state = 'class';
            $this->position++;
            continue 2;
          }
          if ($c === '/') {
            $state = 'end';
            $this->position++;
            continue 2;
          }
          if ($c !== '' && ctype_digit($c)) {
            $result = $c;
            $state = 'timestamp';
            $this->position++;
            continue 2;
          }
          if ($c === '>') {
            $this->position++;
            return $this->token('start', name: '');
          }
          if ($eof) {
            return $this->token('start', name: '');
          }
          $result = $c;
          $state = 'start';
          $this->position++;
          continue 2;

        case 'start':
          if ($c === "\t" || $c === "\f" || $c === ' ') {
            $state = 'annotation';
            $this->position++;
            continue 2;
          }
          if ($c === "\n") {
            $buffer = $c;
            $state = 'annotation';
            $this->position++;
            continue 2;
          }
          if ($c === '.') {
            $state = 'class';
            $this->position++;
            continue 2;
          }
          if ($c === '>') {
            $this->position++;
            return $this->token('start', name: $result);
          }
          if ($eof) {
            return $this->token('start', name: $result, terminated: FALSE);
          }
          $result .= $c;
          $this->position++;
          continue 2;

        case 'class':
          if ($c === "\t" || $c === "\f" || $c === ' ') {
            $classes[] = $buffer;
            $buffer = '';
            $state = 'annotation';
            $this->position++;
            continue 2;
          }
          if ($c === "\n") {
            $classes[] = $buffer;
            $buffer = $c;
            $state = 'annotation';
            $this->position++;
            continue 2;
          }
          if ($c === '.') {
            $classes[] = $buffer;
            $buffer = '';
            $this->position++;
            continue 2;
          }
          if ($c === '>' || $eof) {
            if ($c === '>') {
              $this->position++;
            }
            $classes[] = $buffer;
            return $this->token('start', name: $result, classes: $classes, terminated: !$eof);
          }
          $buffer .= $c;
          $this->position++;
          continue 2;

        case 'annotation':
          if ($c === '&') {
            $buffer .= $this->consumeReference(TRUE);
            continue 2;
          }
          if ($c === '>' || $eof) {
            if ($c === '>') {
              $this->position++;
            }
            $annotation = trim((string) preg_replace('/[\t\n\f\r ]+/', ' ', $buffer), "\t\n\f\r ");
            return $this->token('start', name: $result, classes: $classes, annotation: $annotation, terminated: !$eof);
          }
          $buffer .= $c;
          $this->position++;
          continue 2;

        case 'end':
          if ($c === '>' || $eof) {
            if ($c === '>') {
              $this->position++;
            }
            return $this->token('end', name: $result, terminated: !$eof);
          }
          $result .= $c;
          $this->position++;
          continue 2;

        case 'timestamp':
          if ($c === '>' || $eof) {
            if ($c === '>') {
              $this->position++;
            }
            return $this->token('timestamp', $result);
          }
          $result .= $c;
          $this->position++;
          continue 2;
      }
    }
  }

  /**
   * Builds a token array.
   *
   * @param string $type
   *   The token type.
   * @param string $value
   *   The value of a string or timestamp token.
   * @param string $name
   *   The tag name of a start or end tag.
   * @param list<string> $classes
   *   The classes of a start tag.
   * @param string|null $annotation
   *   The annotation of a start tag, if it had one.
   * @param bool $terminated
   *   Whether a tag ended at its ">" rather than at the end of the text.
   *
   * @return array{type: string, value: string, name: string, classes: list<string>, annotation: ?string, terminated: bool}
   *   The token.
   */
  private function token(string $type, string $value = '', string $name = '', array $classes = [], ?string $annotation = NULL, bool $terminated = TRUE): array {
    return [
      'type' => $type,
      'value' => $value,
      'name' => $name,
      'classes' => $classes,
      'annotation' => $annotation,
      'terminated' => $terminated,
    ];
  }

  /**
   * Consumes a character reference at the "&" under the tokenizer.
   *
   * @param bool $in_annotation
   *   Whether the reference is inside a tag annotation, where ">" ends it.
   *
   * @return string
   *   The decoded characters, or "&" when no reference follows.
   */
  private function consumeReference(bool $in_annotation): string {
    $start = $this->position;
    // Step over the ampersand.
    $this->position++;
    $rest = substr($this->input, $this->position, 64);

    $first = $rest === '' ? '' : $rest[0];
    if ($first === '#' && (preg_match('/^#([xX])([0-9a-fA-F]+);?/', $rest, $match) || preg_match('/^#()([0-9]+);?/', $rest, $match))) {
      $this->position += strlen($match[0]);
      $code = $match[1] === '' ? (int) $match[2] : (int) hexdec(substr($match[2], 0, 8));
      if (strlen(ltrim($match[2], '0')) > 7) {
        $code = 0x110000;
      }
      return $this->codePoint($code);
    }

    if ($first !== '' && ctype_alpha($first) && preg_match('/^([A-Za-z][A-Za-z0-9]*);/', $rest, $match)) {
      $decoded = html_entity_decode('&' . $match[1] . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8');
      if ($decoded !== '&' . $match[1] . ';') {
        $this->position += strlen($match[0]);
        return $decoded;
      }
    }

    // Browsers also decode the legacy names without a semicolon, matching the
    // longest name that fits. Only names starting with the next letter are
    // tried, so a file of bare ampersands stays cheap.
    if ($first !== '' && ctype_alpha($first)) {
      foreach (self::legacyReferencesStartingWith($first) as $name) {
        if (str_starts_with($rest, $name)) {
          $this->position += strlen($name);
          return html_entity_decode('&' . $name . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
      }
    }

    $this->addProblem(ProblemCode::UnescapedAmpersand, $start);
    return '&';
  }

  /**
   * Gets the legacy reference names that start with a letter, longest first.
   *
   * @return list<string>
   *   The names; the first that starts the text is the longest match.
   */
  private static function legacyReferencesStartingWith(string $letter): array {
    static $index = NULL;
    if ($index === NULL) {
      $index = [];
      foreach (self::LEGACY_REFERENCES as $name) {
        $index[$name[0]][] = $name;
      }
      foreach ($index as &$names) {
        usort($names, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
      }
      unset($names);
    }
    return $index[$letter] ?? [];
  }

  /**
   * Converts a numeric reference to a character, as HTML does.
   */
  private function codePoint(int $code): string {
    if ($code === 0 || $code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF)) {
      $code = 0xFFFD;
    }
    $code = self::C1_REPLACEMENTS[$code] ?? $code;
    return mb_chr($code, 'UTF-8') ?: "\u{FFFD}";
  }

  /**
   * Records a problem at a byte offset of the cue text.
   *
   * @param \Drupal\captions_transcripts\WebVtt\ProblemCode $code
   *   The problem.
   * @param int $offset
   *   The byte offset it was found at.
   * @param array<string, string|int> $args
   *   Message arguments.
   */
  private function addProblem(ProblemCode $code, int $offset, array $args = []): void {
    $this->counts[$code->severity()->value]++;
    // Past the limit a problem is only counted: no object, and no scan for
    // its line number.
    if (count($this->problems) >= self::MAX_PROBLEMS) {
      return;
    }
    $offset = min($offset, strlen($this->input));
    // Problems arrive in text order, so count newlines from where the last
    // one stopped rather than from the start each time.
    if ($offset < $this->linePosition) {
      $this->linePosition = 0;
      $this->lineNumber = 0;
    }
    $this->lineNumber += substr_count($this->input, "\n", $this->linePosition, $offset - $this->linePosition);
    $this->linePosition = $offset;
    $this->problems[] = new Problem($code, $this->lineNumber, $args);
  }

  /**
   * Gets a short excerpt of the text from an offset, for messages.
   */
  private function excerpt(int $offset): string {
    $text = substr($this->input, $offset, max(1, $this->position - $offset));
    $text = str_replace("\n", ' ', $text);
    if (mb_strlen($text) > 40) {
      $text = mb_substr($text, 0, 40) . '…';
    }
    return $text;
  }

}
