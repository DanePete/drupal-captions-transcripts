<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Unit\Transcript;

use Drupal\captions_transcripts\Transcript\TranscriptBuilder;
use Drupal\captions_transcripts\WebVtt\WebVttParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests turning cues into a transcript.
 */
#[CoversClass(TranscriptBuilder::class)]
#[Group('captions_transcripts')]
final class TranscriptBuilderTest extends TestCase {

  /**
   * Parses cues from WebVTT text.
   *
   * @return list<\Drupal\captions_transcripts\WebVtt\Cue>
   *   The cues.
   */
  private function cues(string $vtt): array {
    $result = (new WebVttParser())->parse($vtt);
    $this->assertTrue($result->isValid(), 'Fixture is valid WebVTT.');
    return $result->cues;
  }

  /**
   * Captions join into paragraphs by speaker and pause.
   */
  public function testParagraphs(): void {
    $spoken = $this->cues("WEBVTT\n\n00:00.000 --> 00:02.000\n<v Ada>Welcome to the\nAcme tour.\n\n00:02.000 --> 00:04.000\nIt is a rocket.\n\n00:04.000 --> 00:05.000\n<v Bram>Thanks.\n\n00:09.000 --> 00:10.000\nLater, still Bram.\n\n00:10.000 --> 00:11.000\n<v Bram>Bram again.\n");
    $transcript = (new TranscriptBuilder())->build($spoken, [], [], 'en', 2000);
    $this->assertCount(1, $transcript['sections']);
    $paragraphs = $transcript['sections'][0]['paragraphs'];
    $this->assertCount(3, $paragraphs);

    $this->assertSame('Ada', $paragraphs[0]['speaker']);
    $this->assertTrue($paragraphs[0]['show_speaker']);
    $this->assertCount(2, $paragraphs[0]['cues']);
    $this->assertSame('0.000', $paragraphs[0]['start']);
    $this->assertSame('0:00', $paragraphs[0]['clock']);
    // Line breaks inside a cue become spaces.
    $this->assertSame([['type' => 'text', 'text' => 'Welcome to the Acme tour.']], $paragraphs[0]['cues'][0]['nodes']);

    $this->assertSame('Bram', $paragraphs[1]['speaker']);
    $this->assertTrue($paragraphs[1]['show_speaker']);

    // A pause of four seconds starts a paragraph; the speaker carries on
    // unnamed, and naming the same speaker again does not repeat the label.
    $this->assertSame('Bram', $paragraphs[2]['speaker']);
    $this->assertFalse($paragraphs[2]['show_speaker']);
    $this->assertSame('9.000', $paragraphs[2]['start']);
    $this->assertCount(2, $paragraphs[2]['cues']);
    $this->assertSame(5, $transcript['cue_count']);
  }

  /**
   * Above the threshold, each paragraph's cues join into one of plain text.
   */
  public function testJoinedCues(): void {
    $spoken = $this->cues("WEBVTT\n\n00:00.000 --> 00:02.000\n<v Ada>Welcome to the <i>Acme</i> tour.\n\n00:02.000 --> 00:04.000\nIt is a rocket.\n\n00:04.000 --> 00:05.000\n<v Bram>Thanks.\n\n00:05.000 --> 00:06.500\n<v Bram>Northwind next.\n");
    $builder = new TranscriptBuilder();
    $this->assertFalse($builder->build($spoken, [], [], 'en', 2000, 3, 4)['joined']);

    $transcript = $builder->build($spoken, [], [], 'en', 2000, 3, 3);
    $this->assertTrue($transcript['joined']);
    $this->assertSame(4, $transcript['cue_count']);
    $paragraphs = $transcript['sections'][0]['paragraphs'];
    $this->assertCount(2, $paragraphs);
    // Speakers and paragraph breaks are kept; formatting is not.
    $this->assertSame('Ada', $paragraphs[0]['speaker']);
    $this->assertSame([
      [
        'start' => '0.000',
        'end' => '4.000',
        'nodes' => [['type' => 'text', 'text' => 'Welcome to the Acme tour. It is a rocket.']],
      ],
    ], $paragraphs[0]['cues']);
    $this->assertSame('Bram', $paragraphs[1]['speaker']);
    $this->assertSame('6.500', $paragraphs[1]['cues'][0]['end']);
    $this->assertSame('Thanks. Northwind next.', $paragraphs[1]['cues'][0]['nodes'][0]['text']);
    // Plain text output is the same either way.
    $this->assertSame($builder->toPlainText($builder->build($spoken)), $builder->toPlainText($transcript));
  }

  /**
   * A gap of zero gives one paragraph per cue.
   */
  public function testOnePerCue(): void {
    $spoken = $this->cues("WEBVTT\n\n00:00.000 --> 00:01.000\nOne\n\n00:01.000 --> 00:02.000\nTwo\n");
    $transcript = (new TranscriptBuilder())->build($spoken, [], [], NULL, 0);
    $this->assertCount(2, $transcript['sections'][0]['paragraphs']);
  }

  /**
   * Two voices in one cue become two utterances.
   */
  public function testTwoVoicesInOneCue(): void {
    $spoken = $this->cues("WEBVTT\n\n00:00.000 --> 00:02.000\n<v Ada>Ready?</v> <v Bram>Ready.</v>\n");
    $paragraphs = (new TranscriptBuilder())->build($spoken)['sections'][0]['paragraphs'];
    $this->assertCount(2, $paragraphs);
    $this->assertSame(['Ada', 'Bram'], [$paragraphs[0]['speaker'], $paragraphs[1]['speaker']]);
  }

  /**
   * Markup maps onto a closed set of node types; text stays decoded.
   */
  public function testNodes(): void {
    $spoken = $this->cues("WEBVTT\n\n00:00.000 --> 00:02.000\n<c.yellow>Say</c> <b>loud</b> <lang fr>bonjour</lang> <lang bad_tag>x</lang> &lt;script&gt; <00:00:01.000><ruby>漢<rt>kan</rt></ruby>\n");
    $nodes = (new TranscriptBuilder())->build($spoken)['sections'][0]['paragraphs'][0]['cues'][0]['nodes'];
    $this->assertSame([
      ['type' => 'text', 'text' => 'Say'],
      ['type' => 'text', 'text' => ' '],
      ['type' => 'b', 'children' => [['type' => 'text', 'text' => 'loud']]],
      ['type' => 'text', 'text' => ' '],
      ['type' => 'lang', 'lang' => 'fr', 'children' => [['type' => 'text', 'text' => 'bonjour']]],
      ['type' => 'text', 'text' => ' '],
      // An invalid language tag is dropped; its text is kept.
      ['type' => 'text', 'text' => 'x'],
      ['type' => 'text', 'text' => ' <script> '],
      [
        'type' => 'ruby',
        'children' => [
          ['type' => 'text', 'text' => '漢'],
          ['type' => 'rt', 'children' => [['type' => 'text', 'text' => 'kan']]],
        ],
      ],
    ], $nodes);
  }

  /**
   * Descriptions interleave, and chapters become nested headings.
   */
  public function testDescriptionsAndChapters(): void {
    $spoken = $this->cues("WEBVTT\n\n00:01.000 --> 00:02.000\nIntro words.\n\n00:05.000 --> 00:06.000\nLaunch words.\n");
    $descriptions = $this->cues("WEBVTT\n\n00:01.000 --> 00:01.500\nA rocket on a pad.\n\n00:04.000 --> 00:05.000\nSmoke rises.\n");
    $chapters = $this->cues("WEBVTT\n\n00:00.000 --> 00:04.000\nIntroduction\n\n00:00.000 --> 00:02.000\nHello\n\n00:04.000 --> 00:09.000\nLaunch\n\n00:09.000 --> 00:10.000\nCredits\n");
    $transcript = (new TranscriptBuilder())->build($spoken, $descriptions, $chapters, 'en', 2000, 3);
    $sections = $transcript['sections'];

    $chapters = array_column($sections, 'chapter');
    $this->assertSame(['Introduction', 'Hello', 'Launch', 'Credits'], array_column($chapters, 'title'));
    $this->assertSame([3, 4, 3, 3], array_column($chapters, 'level'));
    // The empty top-level chapter has no paragraphs; "Hello" holds the
    // description first (same start), then the speech.
    $this->assertSame([], $sections[0]['paragraphs']);
    $this->assertSame(['description', 'speech'], array_column($sections[1]['paragraphs'], 'type'));
    $this->assertSame(['description', 'speech'], array_column($sections[2]['paragraphs'], 'type'));
    // A chapter after the last words is still listed.
    $this->assertSame([], $sections[3]['paragraphs']);
  }

  /**
   * Plain text output for downloads and commands.
   */
  public function testPlainText(): void {
    $spoken = $this->cues("WEBVTT\n\n00:00.000 --> 00:01.000\n<v Ada>Hello <i>there</i>.\n\n01:05.000 --> 01:06.000\nLater.\n");
    $descriptions = $this->cues("WEBVTT\n\n00:30.000 --> 00:31.000\nA wave.\n");
    $builder = new TranscriptBuilder();
    $text = $builder->toPlainText($builder->build($spoken, $descriptions), 'Description');
    $this->assertSame("[0:00] Ada: Hello there.\n\n[0:30] Description: A wave.\n\n[1:05] Later.\n", $text);
  }

  /**
   * Thousands of cues build into paragraphs, every cue kept, in little memory.
   *
   * Time is not measured: a clock says more about the machine than the code.
   */
  public function testScale(): void {
    $vtt = "WEBVTT\n\n";
    for ($i = 0; $i < 5000; $i++) {
      $vtt .= sprintf("%02d:%02d.%03d --> %02d:%02d.%03d\n<v Speaker %d>Words in cue %d.\n\n", intdiv($i * 700, 60000) % 60, intdiv($i * 700, 1000) % 60, ($i * 700) % 1000, intdiv($i * 700 + 600, 60000) % 60, intdiv($i * 700 + 600, 1000) % 60, ($i * 700 + 600) % 1000, intdiv($i, 7) % 2, $i);
    }
    // 5,000 cues 0.7 seconds apart stay under an hour.
    $cues = $this->cues($vtt);
    memory_reset_peak_usage();
    $before = memory_get_peak_usage();
    $transcript = (new TranscriptBuilder())->build($cues);
    $added = memory_get_peak_usage() - $before;
    $this->assertSame(5000, $transcript['cue_count']);
    $this->assertFalse($transcript['joined']);
    // The speaker changes every seven cues, and each change is a paragraph.
    $paragraphs = $transcript['sections'][0]['paragraphs'];
    $this->assertCount(715, $paragraphs);
    $this->assertSame(5000, array_sum(array_map(static fn (array $paragraph): int => count($paragraph['cues']), $paragraphs)));
    $this->assertSame('58:18', $paragraphs[714]['clock']);
    $this->assertLessThan(48 * 1024 * 1024, $added, sprintf('Building added %.1f MB of memory.', $added / 1048576));
  }

  /**
   * Heavy formatting falls back to plain text, in bounded memory and time.
   *
   * The parser accepts a cue of up to 10,000 pieces, and a 4 MB file of a
   * hundred such cues has no errors. Kept as formatted nodes that is a
   * million arrays: 400 MB and twenty seconds to build, far past PHP's
   * usual memory limit, on a public page. Joined as plain text, as files of
   * more than 10,000 cues are, it is a few megabytes.
   */
  public function testHeavyFormatting(): void {
    $text = str_repeat('a<i></i>', 4900);
    $vtt = "WEBVTT\n\n";
    for ($i = 0; $i < 100; $i++) {
      $vtt .= sprintf("%02d:%02d.000 --> %02d:%02d.500\n%s\n\n", intdiv($i, 60), $i % 60, intdiv($i, 60), $i % 60, $text);
    }
    $cues = $this->cues($vtt);
    memory_reset_peak_usage();
    $before = memory_get_peak_usage();
    $transcript = (new TranscriptBuilder())->build($cues);
    $added = memory_get_peak_usage() - $before;
    $this->assertLessThan(48 * 1024 * 1024, $added, sprintf('Building added %.1f MB of memory.', $added / 1048576));
    $this->assertTrue($transcript['joined']);
    $this->assertSame(100, $transcript['cue_count']);
    // Every word is still there.
    $this->assertSame(100 * 4900, substr_count((new TranscriptBuilder())->toPlainText($transcript), 'a'));
  }

  /**
   * Description tracks are bounded the same way.
   */
  public function testHeavyFormattingInDescriptions(): void {
    $spoken = $this->cues("WEBVTT\n\n00:00.000 --> 00:01.000\nHello.\n");
    $text = str_repeat('a<b></b>', 4900);
    $vtt = "WEBVTT\n\n";
    for ($i = 0; $i < 100; $i++) {
      $vtt .= sprintf("%02d:%02d.000 --> %02d:%02d.500\n%s\n\n", intdiv($i, 60), $i % 60, intdiv($i, 60), $i % 60, $text);
    }
    $descriptions = $this->cues($vtt);
    memory_reset_peak_usage();
    $before = memory_get_peak_usage();
    $transcript = (new TranscriptBuilder())->build($spoken, $descriptions);
    $added = memory_get_peak_usage() - $before;
    $this->assertLessThan(48 * 1024 * 1024, $added, sprintf('Building added %.1f MB of memory.', $added / 1048576));
    $this->assertTrue($transcript['joined']);
  }

}
