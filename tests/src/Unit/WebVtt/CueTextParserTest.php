<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Unit\WebVtt;

use Drupal\captions_transcripts\WebVtt\CueNode;
use Drupal\captions_transcripts\WebVtt\CueTextParser;
use Drupal\captions_transcripts\WebVtt\NodeType;
use Drupal\captions_transcripts\WebVtt\Problem;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests cue text parsing against the spec's tokenizer and tree rules.
 */
#[CoversClass(CueTextParser::class)]
#[CoversClass(CueNode::class)]
#[Group('captions_transcripts')]
final class CueTextParserTest extends TestCase {

  /**
   * Serializes a tree compactly: text in quotes, spans as type[children].
   */
  private function dump(CueNode $node): string {
    $parts = [];
    foreach ($node->children as $child) {
      $parts[] = match ($child->type) {
        NodeType::Text => json_encode($child->value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        NodeType::Timestamp => '@' . $child->timestamp,
        default => $child->type->value
          . ($child->classes !== [] ? '.' . implode('.', $child->classes) : '')
          . ($child->type === NodeType::Voice ? '(' . $child->value . ')' : '')
          . ($child->type === NodeType::Language ? '(' . $child->language . ')' : '')
          . '[' . $this->dump($child) . ']',
      };
    }
    return implode(' ', $parts);
  }

  /**
   * Gets "line:code" for each problem.
   *
   * @param list<\Drupal\captions_transcripts\WebVtt\Problem> $problems
   *   The problems.
   *
   * @return list<string>
   *   The problems.
   */
  private function codes(array $problems): array {
    return array_map(static fn (Problem $problem): string => $problem->line . ':' . $problem->code->value, $problems);
  }

  /**
   * Cue text builds the same tree a browser would.
   *
   * @param string $text
   *   The cue text.
   * @param string $expected
   *   The tree, as dump() writes it.
   * @param list<string> $problems
   *   The expected problems.
   */
  #[DataProvider('treeProvider')]
  public function testTree(string $text, string $expected, array $problems = []): void {
    $result = (new CueTextParser())->parse($text, NULL, 0, 10000);
    $this->assertSame($expected, $this->dump($result->root));
    $this->assertSame($problems, $this->codes($result->problems));
  }

  /**
   * Provides cue text and the tree it builds.
   *
   * @return array<string, list<mixed>>
   *   Test cases.
   */
  public static function treeProvider(): array {
    return [
      'plain text' => ['Hello', '"Hello"'],
      'nested spans' => ['<b>Bold <i>both</i></b> plain', 'b["Bold " i["both"]] " plain"'],
      'classes and voice' => ['<v.loud.angry Ada Lovelace>Hi</v>', 'v.loud.angry(Ada Lovelace)["Hi"]'],
      'voice end tag omitted' => ['<v Bram>Whole cue', 'v(Bram)["Whole cue"]'],
      'voice end tag omitted with more' => [
        '<v Bram>One</v> <v Ada>Two',
        'v(Bram)["One"] " " v(Ada)["Two"]',
        ['0:unclosed_tag'],
      ],
      'language span' => ['Say <lang fr>bonjour</lang>', '"Say " lang(fr)["bonjour"]'],
      'ruby' => ['<ruby>漢<rt>kan</rt>字<rt>ji</rt></ruby>', 'ruby["漢" rt["kan"] "字" rt["ji"]]'],
      'ruby closes over rt' => ['<ruby>漢<rt>kan</ruby>', 'ruby["漢" rt["kan"]]'],
      'timestamps' => ['One <00:00:01.000>two <00:00:02.000>three', '"One " @1000 "two " @2000 "three"'],
      'entities' => [
        'A &amp; B &lt;i&gt; &nbsp;&lrm;&#233;&#x1F600;',
        json_encode("A & B <i> \u{00A0}\u{200E}é😀", JSON_UNESCAPED_UNICODE),
      ],
      'legacy entity without semicolon' => ['Fish &amp chips &copy 2026', '"Fish & chips © 2026"'],
      'numeric edge cases' => [
        '&#0;&#x110000;&#xD800;&#128;',
        json_encode("\u{FFFD}\u{FFFD}\u{FFFD}€", JSON_UNESCAPED_UNICODE),
      ],
      'unescaped ampersand' => ['AT&T', '"AT&T"', ['0:unescaped_ampersand']],
      'line breaks kept' => ["Line one\nline two", '"Line one\nline two"'],
      'markup-like text from references' => ['&lt;script&gt;alert(1)&lt;/script&gt;', '"<script>alert(1)</script>"'],
    ];
  }

  /**
   * Authoring problems inside cue text are reported with their line.
   *
   * @param string $text
   *   The cue text.
   * @param list<string> $expected
   *   The expected problems.
   */
  #[DataProvider('problemProvider')]
  public function testProblems(string $text, array $expected): void {
    $result = (new CueTextParser())->parse($text, NULL, 1000, 5000);
    $this->assertSame($expected, $this->codes($result->problems));
  }

  /**
   * Provides cue text with authoring problems.
   *
   * @return array<string, array{string, list<string>}>
   *   Test cases.
   */
  public static function problemProvider(): array {
    return [
      'bare less-than drops text' => ['1 < 2 is true', ['0:text_dropped']],
      'less-than at the end' => ['Trailing <', ['0:text_dropped']],
      'heart drops text' => ["Fine\nI <3 you", ['1:invalid_cue_timestamp']],
      // A tag the cue ends inside takes every word after the "<" with it.
      'unknown tag left open' => ['Press <Enter to continue', ['0:text_dropped']],
      'known tag left open' => ["Fine\nI said <i really mean it", ['1:text_dropped', '1:unclosed_tag']],
      'voice left open' => ['<v Bram', ['0:text_dropped']],
      'class tag left open' => ['Quiet <c.soft please', ['0:text_dropped', '0:unclosed_tag']],
      'end tag left open' => ['Stop </b right there', ['0:text_dropped']],
      'tag name alone left open' => ['Hello <i', ['0:unclosed_tag']],
      'closed unknown tag keeps its text' => ['<Enter>continue</Enter>', ['0:unknown_tag']],
      'unknown tag reported once' => ['<font color="red">x</font> <font>y</font>', ['0:unknown_tag']],
      'unknown end tag alone' => ['x</span>', ['0:unknown_tag']],
      'mismatched end tag' => ['<i>x</b></i>', ['0:unmatched_end_tag']],
      'unclosed bold' => ["<b>never\nclosed", ['1:unclosed_tag']],
      'rt outside ruby' => ['<rt>x</rt>', ['0:misplaced_ruby_text', '0:unmatched_end_tag']],
      'voice without a name' => ['<v>Who?</v>', ['0:missing_annotation']],
      'language without a tag' => ['<lang>x</lang>', ['0:missing_annotation']],
      'invalid language tag' => ['<lang not_a_tag>x</lang>', ['0:invalid_language_tag']],
      'timestamp before the cue' => ['a <00:00:00.500>b', ['0:cue_timestamp_out_of_range']],
      'timestamp after the cue' => ['a <00:00:06.000>b', ['0:cue_timestamp_out_of_range']],
      'timestamps out of order' => ['a <00:00:03.000>b <00:00:02.000>c', ['0:cue_timestamp_out_of_range']],
    ];
  }

  /**
   * The text content leaves ruby annotations out unless asked.
   */
  public function testTextContent(): void {
    $root = (new CueTextParser())->parse('<v Ada><ruby>漢<rt>kan</rt></ruby> and <i>more</i></v>')->root;
    $this->assertSame('漢 and more', $root->textContent());
    $this->assertSame('漢kan and more', $root->textContent(TRUE));
    $this->assertTrue($root->hasMarkup());
    $this->assertFalse((new CueTextParser())->parse('Just text')->root->hasMarkup());
  }

  /**
   * The fallback language applies to spans that set none of their own.
   */
  public function testFallbackLanguage(): void {
    $root = (new CueTextParser())->parse('<i>Hola</i> <lang en>hello</lang>', 'es')->root;
    $this->assertSame('es', $root->language);
    $this->assertSame('es', $root->children[0]->language);
    $this->assertSame('en', $root->children[2]->language);
  }

}
