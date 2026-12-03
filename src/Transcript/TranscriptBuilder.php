<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Transcript;

use Drupal\captions_transcripts\WebVtt\Cue;
use Drupal\captions_transcripts\WebVtt\CueNode;
use Drupal\captions_transcripts\WebVtt\CueTextParser;
use Drupal\captions_transcripts\WebVtt\LanguageTag;
use Drupal\captions_transcripts\WebVtt\NodeType;
use Drupal\captions_transcripts\WebVtt\Timestamp;

/**
 * Turns caption cues into a readable transcript.
 *
 * Captions come in screen-sized pieces; a transcript reads better as
 * paragraphs. Cues are joined while the same person keeps talking without a
 * long pause, speaker names come from WebVTT voice spans, description cues
 * become their own marked paragraphs (a descriptive transcript, which WCAG
 * 1.2.3 accepts as the media alternative) and chapter cues become headings.
 *
 * The output is plain arrays of decoded text and a closed set of node types,
 * for a template that escapes everything; no markup is produced here.
 */
final class TranscriptBuilder {

  /**
   * Paragraphs are split once they grow past this many characters.
   */
  private const MAX_PARAGRAPH_LENGTH = 800;

  /**
   * Above this many cues, each paragraph's cues are joined into one.
   *
   * Every cue is an element with its own times, which is what lets the
   * player mark the words being spoken. That costs about 250 bytes of HTML
   * and 0.1 ms of rendering per cue: fine for 10,000 cues (around eight
   * hours of typical captions), but a 4 MB file of one-word cues would
   * render 17 MB of HTML using over 300 MB of memory. Joined, a paragraph is
   * one element of plain text, marked as a whole during playback.
   */
  public const JOIN_CUES_ABOVE = 10000;

  /**
   * Above this many formatting nodes in all, cues are joined in the same way.
   *
   * A cue may hold up to 10,000 pieces of text and tags, so a 4 MB file of
   * a hundred such cues has no errors yet would keep a million nested
   * arrays: 400 MB. Real captions use one to three nodes a cue, so 50,000
   * (about 20 MB) leaves room for eight hours of formatted captions.
   */
  public const JOIN_NODES_ABOVE = 50000;

  /**
   * Builds a transcript.
   *
   * @param list<\Drupal\captions_transcripts\WebVtt\Cue> $spoken
   *   Caption or subtitle cues.
   * @param list<\Drupal\captions_transcripts\WebVtt\Cue> $descriptions
   *   Description cues to interleave, or an empty list.
   * @param list<\Drupal\captions_transcripts\WebVtt\Cue> $chapters
   *   Chapter cues to use as headings, or an empty list.
   * @param string|null $language
   *   The language of the spoken track, the fallback for its text.
   * @param int $paragraph_gap
   *   A pause of this many milliseconds starts a new paragraph; 0 puts every
   *   cue in its own paragraph.
   * @param int $chapter_level
   *   The heading level of top-level chapters, 2 to 6; nested chapters go
   *   one level deeper each, down to 6.
   * @param int $join_cues_above
   *   Above this many spoken cues, the cues of each paragraph are joined
   *   into one cue of plain text. They are also joined, whatever the count,
   *   above JOIN_NODES_ABOVE nodes of formatting.
   *
   * @return array{sections: list<array{chapter: array{title: string, level: int, start: string}|null, paragraphs: list<array<string, mixed>>}>, cue_count: int, joined: bool}
   *   The transcript.
   */
  public function build(array $spoken, array $descriptions = [], array $chapters = [], ?string $language = NULL, int $paragraph_gap = 2000, int $chapter_level = 3, int $join_cues_above = self::JOIN_CUES_ABOVE): array {
    $parser = new CueTextParser();
    $join = count($spoken) > $join_cues_above;
    $kept = 0;
    $entries = [];
    foreach ($spoken as $cue) {
      foreach ($this->utterances($parser, $cue, $language) as $utterance) {
        if (!$join) {
          $kept += $this->countNodes($utterance['nodes']);
          if ($kept > self::JOIN_NODES_ABOVE) {
            // Start again joined, before the formatting costs more memory.
            $entries = [];
            return $this->build($spoken, $descriptions, $chapters, $language, $paragraph_gap, $chapter_level, -1);
          }
        }
        if ($join) {
          // Only the text is kept, as a string: per entry, a nested node
          // array costs more memory than the words in it.
          $utterance['text'] = trim($this->plainText($utterance['nodes']));
          $utterance['nodes'] = NULL;
        }
        $entries[] = ['type' => 'speech'] + $utterance;
      }
    }
    foreach ($descriptions as $cue) {
      $root = $parser->parse($cue->text, $language, $cue->start, $cue->end)->root;
      $nodes = $this->nodes($root);
      $text = trim($this->plainText($nodes));
      if ($text === '') {
        continue;
      }
      if (!$join) {
        $kept += $this->countNodes($nodes);
        if ($kept > self::JOIN_NODES_ABOVE) {
          $entries = [];
          return $this->build($spoken, $descriptions, $chapters, $language, $paragraph_gap, $chapter_level, -1);
        }
      }
      $entries[] = [
        'type' => 'description',
        'start' => $cue->start,
        'end' => $cue->end,
        'speaker' => NULL,
        'nodes' => $join ? NULL : $nodes,
        'text' => $text,
      ];
    }
    // Descriptions go before speech that starts at the same moment, since
    // they set the scene for it. The sort is stable, so cues that tie keep
    // the order of their files.
    usort($entries, static fn (array $a, array $b): int => [
      $a['start'],
      $a['type'] === 'speech',
    ] <=> [
      $b['start'],
      $b['type'] === 'speech',
    ]);

    $chapter_list = $this->chapters($parser, $chapters, $chapter_level);
    $sections = [];
    $section = ['chapter' => NULL, 'paragraphs' => []];
    $paragraph = NULL;
    $speaker = NULL;
    $last_end = 0;
    $joined_end = 0;
    $length = 0;
    $next_chapter = 0;

    foreach ($entries as $entry) {
      while (isset($chapter_list[$next_chapter]) && $chapter_list[$next_chapter]['start_ms'] <= $entry['start']) {
        $this->closeParagraph($section, $paragraph);
        if ($section['chapter'] !== NULL || $section['paragraphs'] !== []) {
          $sections[] = $section;
        }
        $section = ['chapter' => $this->chapterOutput($chapter_list[$next_chapter]), 'paragraphs' => []];
        $speaker = NULL;
        $next_chapter++;
      }

      if ($entry['type'] === 'description') {
        $this->closeParagraph($section, $paragraph);
        $section['paragraphs'][] = $this->paragraph('description', $entry, NULL, FALSE);
        $last_end = $entry['end'];
        continue;
      }

      $changed_speaker = $entry['speaker'] !== NULL && $entry['speaker'] !== $speaker;
      $starts_paragraph = $paragraph === NULL
        || $changed_speaker
        || $paragraph_gap <= 0
        || $entry['start'] - $last_end >= $paragraph_gap
        || $length >= self::MAX_PARAGRAPH_LENGTH;
      if ($starts_paragraph) {
        $this->closeParagraph($section, $paragraph);
        $paragraph = $this->paragraph('speech', $entry, $entry['speaker'] ?? $speaker, $changed_speaker);
        $joined_end = $entry['end'];
        $length = 0;
      }
      elseif ($join) {
        $joined_end = max($joined_end, $entry['end']);
        $paragraph['cues'][0]['nodes'][0]['text'] .= ' ' . ($entry['text'] ?? '');
        $paragraph['cues'][0]['end'] = $this->seconds($joined_end);
      }
      else {
        $paragraph['cues'][] = $this->cueOutput($entry);
      }
      if ($entry['speaker'] !== NULL) {
        $speaker = $entry['speaker'];
      }
      $length += mb_strlen($entry['nodes'] === NULL ? ($entry['text'] ?? '') : $this->plainText($entry['nodes']));
      $last_end = max($last_end, $entry['end']);
    }
    $this->closeParagraph($section, $paragraph);
    if ($section['chapter'] !== NULL || $section['paragraphs'] !== []) {
      $sections[] = $section;
    }
    // Chapters after the last words still belong in the outline.
    while (isset($chapter_list[$next_chapter])) {
      $sections[] = ['chapter' => $this->chapterOutput($chapter_list[$next_chapter]), 'paragraphs' => []];
      $next_chapter++;
    }

    return ['sections' => $sections, 'cue_count' => count($spoken), 'joined' => $join];
  }

  /**
   * Renders a transcript as plain text, for downloads and command output.
   *
   * @param array{sections: list<array{chapter: array{title: string, level: int, start: string}|null, paragraphs: list<array<string, mixed>>}>, cue_count: int, joined: bool} $transcript
   *   A transcript from build().
   * @param string $description_label
   *   The label put before description paragraphs.
   */
  public function toPlainText(array $transcript, string $description_label = 'Description'): string {
    $blocks = [];
    foreach ($transcript['sections'] as $section) {
      if ($section['chapter'] !== NULL) {
        $blocks[] = $section['chapter']['title'];
      }
      foreach ($section['paragraphs'] as $paragraph) {
        $text = [];
        foreach ($paragraph['cues'] as $cue) {
          $text[] = trim($this->plainText($cue['nodes']));
        }
        $line = '[' . $paragraph['clock'] . '] ';
        if ($paragraph['type'] === 'description') {
          $line .= $description_label . ': ';
        }
        elseif ($paragraph['show_speaker']) {
          $line .= $paragraph['speaker'] . ': ';
        }
        $blocks[] = $line . implode(' ', array_filter($text, static fn (string $part): bool => $part !== ''));
      }
    }
    return implode("\n\n", $blocks) . "\n";
  }

  /**
   * Splits one cue into utterances, one per speaker.
   *
   * A cue may hold two voices ("<v A>Hi</v> <v B>Hello</v>"); each becomes
   * its own utterance with the cue's timing. Text before the first voice
   * span has no named speaker.
   *
   * @return list<array{start: int, end: int, speaker: string|null, nodes: list<array<string, mixed>>}>
   *   The utterances that have text.
   */
  private function utterances(CueTextParser $parser, Cue $cue, ?string $language): array {
    $root = $parser->parse($cue->text, $language, $cue->start, $cue->end)->root;
    $utterances = [];
    $current = ['speaker' => NULL, 'nodes' => []];
    foreach ($root->children as $child) {
      if ($child->type === NodeType::Voice) {
        $utterances[] = $current;
        $name = trim($child->value);
        $current = ['speaker' => $name === '' ? NULL : $name, 'nodes' => $this->nodes($child)];
        continue;
      }
      $holder = new CueNode(NodeType::Root);
      $holder->children = [$child];
      // Appended in place: merging into a new array for each child makes a
      // cue of thousands of nodes cost the square of that.
      array_push($current['nodes'], ...$this->nodes($holder));
    }
    $utterances[] = $current;

    $result = [];
    foreach ($utterances as $utterance) {
      if (trim($this->plainText($utterance['nodes'])) === '') {
        continue;
      }
      $result[] = [
        'start' => $cue->start,
        'end' => $cue->end,
        'speaker' => $utterance['speaker'],
        'nodes' => $utterance['nodes'],
      ];
    }
    return $result;
  }

  /**
   * Converts the children of a node into output nodes.
   *
   * Class and voice spans carry no meaning a reader needs, so their text is
   * kept and the span dropped; timestamps only drive karaoke styling.
   *
   * @return list<array<string, mixed>>
   *   Output nodes: text, i, b, u, ruby, rt or lang.
   */
  private function nodes(CueNode $node): array {
    $output = [];
    foreach ($node->children as $child) {
      switch ($child->type) {
        case NodeType::Text:
          $text = preg_replace('/\s*\n\s*/u', ' ', $child->value) ?? $child->value;
          if ($text !== '') {
            $output[] = ['type' => 'text', 'text' => $text];
          }
          break;

        case NodeType::Italic:
        case NodeType::Bold:
        case NodeType::Underline:
        case NodeType::Ruby:
        case NodeType::RubyText:
          $output[] = ['type' => $child->type->value, 'children' => $this->nodes($child)];
          break;

        case NodeType::Language:
          $language = $child->language ?? '';
          if (LanguageTag::isWellFormed($language)) {
            $output[] = ['type' => 'lang', 'lang' => $language, 'children' => $this->nodes($child)];
          }
          else {
            array_push($output, ...$this->nodes($child));
          }
          break;

        case NodeType::ClassSpan:
        case NodeType::Voice:
          array_push($output, ...$this->nodes($child));
          break;

        default:
          break;
      }
    }
    return $output;
  }

  /**
   * Counts nodes, children included.
   *
   * @param list<array<string, mixed>> $nodes
   *   Nodes from nodes().
   */
  private function countNodes(array $nodes): int {
    $count = count($nodes);
    foreach ($nodes as $node) {
      if (isset($node['children'])) {
        $count += $this->countNodes($node['children']);
      }
    }
    return $count;
  }

  /**
   * Gets the plain text of output nodes, leaving out ruby annotations.
   *
   * @param list<array<string, mixed>> $nodes
   *   Output nodes.
   */
  private function plainText(array $nodes): string {
    $text = '';
    foreach ($nodes as $node) {
      if ($node['type'] === 'text') {
        $text .= $node['text'];
      }
      elseif ($node['type'] !== 'rt') {
        $text .= $this->plainText($node['children']);
      }
    }
    return $text;
  }

  /**
   * Orders chapter cues and works out how deeply each is nested.
   *
   * @param \Drupal\captions_transcripts\WebVtt\CueTextParser $parser
   *   The cue text parser.
   * @param list<\Drupal\captions_transcripts\WebVtt\Cue> $chapters
   *   Chapter cues.
   * @param int $level
   *   The heading level of top-level chapters.
   *
   * @return list<array{title: string, level: int, start_ms: int}>
   *   Chapters by start time.
   */
  private function chapters(CueTextParser $parser, array $chapters, int $level): array {
    usort($chapters, static fn (Cue $a, Cue $b): int => [$a->start, $b->end] <=> [$b->start, $a->end]);
    $level = max(2, min(6, $level));
    $open = [];
    $list = [];
    foreach ($chapters as $cue) {
      while ($open !== [] && $open[count($open) - 1] <= $cue->start) {
        array_pop($open);
      }
      $title = trim(preg_replace('/\s+/u', ' ', $parser->parse($cue->text)->root->textContent()) ?? '');
      if ($title !== '') {
        $list[] = ['title' => $title, 'level' => min(6, $level + count($open)), 'start_ms' => $cue->start];
      }
      $open[] = $cue->end;
    }
    return $list;
  }

  /**
   * Shapes a chapter for output.
   *
   * @param array{title: string, level: int, start_ms: int} $chapter
   *   The chapter.
   *
   * @return array{title: string, level: int, start: string}
   *   The chapter for the template.
   */
  private function chapterOutput(array $chapter): array {
    return [
      'title' => $chapter['title'],
      'level' => $chapter['level'],
      'start' => $this->seconds($chapter['start_ms']),
    ];
  }

  /**
   * Starts a paragraph.
   *
   * @param string $type
   *   Either "speech" or "description".
   * @param array<string, mixed> $entry
   *   The first utterance.
   * @param string|null $speaker
   *   Who is speaking, if known.
   * @param bool $show_speaker
   *   Whether to name the speaker: only where the speaker changes.
   *
   * @return array<string, mixed>
   *   The paragraph.
   */
  private function paragraph(string $type, array $entry, ?string $speaker, bool $show_speaker): array {
    return [
      'type' => $type,
      'start' => $this->seconds($entry['start']),
      'clock' => Timestamp::formatClock($entry['start']),
      'duration' => Timestamp::formatDuration($entry['start']),
      'speaker' => $speaker,
      'show_speaker' => $show_speaker && $speaker !== NULL,
      'cues' => [$this->cueOutput($entry)],
    ];
  }

  /**
   * Shapes an utterance for output.
   *
   * @param array<string, mixed> $entry
   *   The utterance.
   *
   * @return array{start: string, end: string, nodes: list<array<string, mixed>>}
   *   The cue for the template.
   */
  private function cueOutput(array $entry): array {
    return [
      'start' => $this->seconds($entry['start']),
      'end' => $this->seconds($entry['end']),
      'nodes' => $entry['nodes'] ?? [['type' => 'text', 'text' => $entry['text']]],
    ];
  }

  /**
   * Closes the open paragraph into a section.
   *
   * @param array{chapter: mixed, paragraphs: list<array<string, mixed>>} $section
   *   The section.
   * @param array<string, mixed>|null $paragraph
   *   The open paragraph; it is always NULL afterwards.
   *
   * @param-out null $paragraph
   */
  private function closeParagraph(array &$section, ?array &$paragraph): void {
    if ($paragraph !== NULL) {
      $section['paragraphs'][] = $paragraph;
    }
    $paragraph = NULL;
  }

  /**
   * Formats milliseconds as seconds for data attributes, locale-free.
   */
  private function seconds(int $milliseconds): string {
    return sprintf('%.3F', $milliseconds / 1000);
  }

}
