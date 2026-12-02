<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Kernel;

use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItemList;
use Drupal\captions_transcripts\TrackKind;
use Drupal\captions_transcripts\CaptionTrackRenderer;
use Drupal\captions_transcripts\Plugin\Field\FieldFormatter\CaptionDownloadFormatter;
use Drupal\captions_transcripts\Plugin\Field\FieldFormatter\CaptionedAudioFormatter;
use Drupal\captions_transcripts\Plugin\Field\FieldFormatter\CaptionedVideoFormatter;
use Drupal\captions_transcripts\Plugin\Field\FieldFormatter\TextTranscriptFormatter;
use Drupal\captions_transcripts\Plugin\Field\FieldFormatter\TranscriptFormatter;
use Drupal\captions_transcripts\TrackSelector;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\media\MediaInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what the formatters output, and what they never output.
 */
#[CoversClass(CaptionedVideoFormatter::class)]
#[CoversClass(CaptionedAudioFormatter::class)]
#[CoversClass(TranscriptFormatter::class)]
#[CoversClass(TextTranscriptFormatter::class)]
#[CoversClass(CaptionDownloadFormatter::class)]
#[CoversClass(CaptionTrackRenderer::class)]
#[CoversClass(TrackSelector::class)]
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class FormatterTest extends CaptionsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['filter', 'text'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['filter']);
    $this->setCurrentUser($this->createUser(['access content', 'view media']));
    \Drupal::service('entity_display.repository')->getViewDisplay('media', 'video')
      ->setComponent('field_media_video_file', [
        'type' => 'captions_transcripts_video',
        'settings' => ['caption_field' => 'field_captions'],
      ])
      ->setComponent('field_captions', [
        'type' => 'captions_transcripts_transcript',
        'settings' => ['heading_level' => 'h3', 'collapsed' => FALSE],
      ])
      ->save();
  }

  /**
   * Renders a media item's default display.
   */
  private function renderMedia(MediaInterface $media): string {
    $build = \Drupal::service('entity_type.manager')->getViewBuilder('media')->view($media);
    return (string) \Drupal::service('renderer')->renderInIsolation($build);
  }

  /**
   * The video gets track elements for reviewed tracks only.
   */
  public function testTracks(): void {
    $captions = $this->createVttFile(static::captionsVtt(), 'captions.vtt');
    $french = $this->createVttFile(static::captionsVtt(), 'french.vtt');
    $draft = $this->createVttFile(static::captionsVtt(), 'draft.vtt');
    $chapters = $this->createVttFile(static::chaptersVtt(), 'chapters.vtt');
    $media = $this->createCaptionedMedia($this->videoType, [
      static::track($captions, 'captions', 'en', TRUE, '', TRUE),
      static::track($french, 'subtitles', 'fr', TRUE, 'Français', TRUE),
      static::track($draft, 'captions', 'de', FALSE, 'Deutsch'),
      static::track($chapters, 'chapters', 'en', TRUE, ''),
    ]);
    $html = $this->renderMedia($media);
    $this->setRawContent($html);

    $tracks = $this->nodes('//video/track');
    $this->assertCount(3, $tracks);
    $this->assertSame('captions', (string) $tracks[0]['kind']);
    $this->assertSame('en', (string) $tracks[0]['srclang']);
    $this->assertSame('English captions', (string) $tracks[0]['label']);
    $this->assertNotNull($tracks[0]['default']);
    $this->assertSame('/captions-transcripts/track/media/' . $media->id() . '/field_captions/' . $captions->id(), parse_url((string) $tracks[0]['src'], PHP_URL_PATH));
    // A second default in the captions and subtitles group is dropped.
    $this->assertSame('Français', (string) $tracks[1]['label']);
    $this->assertNull($tracks[1]['default']);
    $this->assertSame('English chapters', (string) $tracks[2]['label']);
    // The draft is nowhere in the page, not even its file name.
    $this->assertStringNotContainsString('Deutsch', $html);
    $this->assertStringNotContainsString('draft', $html);
    // Tracks come after the sources, as HTML requires.
    $this->assertCount(1, $this->nodes('//video/source/following-sibling::track[1]'));
    $this->assertSame('media-' . $media->id(), (string) $this->nodes('//video')[0]['data-captions-transcripts-media']);
  }

  /**
   * The player's render array depends on every track file.
   */
  public function testCacheability(): void {
    $captions = $this->createVttFile(static::captionsVtt());
    $media = $this->createCaptionedMedia($this->videoType, [static::track($captions)]);
    $build = $media->get('field_media_video_file')->view([
      'type' => 'captions_transcripts_video',
      'settings' => ['caption_field' => 'field_captions'],
    ]);
    $this->assertContains('file:' . $captions->id(), $build[0]['#cache']['tags']);

    $transcript = $media->get('field_captions')->view(['type' => 'captions_transcripts_transcript']);
    $this->assertContains('file:' . $captions->id(), $transcript[0]['#cache']['tags']);
    $this->assertSame(['captions_transcripts/transcript.behavior'], $transcript[0]['#attached']['library']);
    // The track shown follows the content language, so the cache must too.
    $this->assertContains('languages:language_content', $transcript[0]['#cache']['contexts']);
    // A transcript that neither collapses nor links to the player loads no
    // JavaScript.
    $plain = $media->get('field_captions')->view([
      'type' => 'captions_transcripts_transcript',
      'settings' => ['collapsible' => FALSE, 'link_playback' => FALSE],
    ]);
    $this->assertSame(['captions_transcripts/transcript'], $plain[0]['#attached']['library']);
  }

  /**
   * Without view access to the caption field, the player gets no tracks.
   */
  public function testFieldAccess(): void {
    $captions = $this->createVttFile(static::captionsVtt());
    $media = $this->createCaptionedMedia($this->videoType, [static::track($captions)]);
    \Drupal::state()->set('captions_transcripts_test.deny_field', 'field_captions');
    $this->enableModules(['captions_transcripts_test']);
    $this->setRawContent($this->renderMedia($media));
    $this->assertCount(0, $this->nodes('//track'));
    $this->assertCount(1, $this->nodes('//video'));
  }

  /**
   * Speaker names and chapter titles are text, whatever the file holds.
   *
   * Both come out of the file decoded, so markup written as character
   * references is real markup by the time the template prints it.
   */
  public function testSpeakerAndChapterTitlesAreText(): void {
    $captions = $this->createVttFile("WEBVTT\n\n00:00:00.500 --> 00:00:02.000\n<v &lt;img src=x onerror=alert(1)&gt;>Welcome to the tour.\n", 'captions.vtt');
    $chapters = $this->createVttFile("WEBVTT\n\n00:00:00.000 --> 00:00:02.000\n&lt;img src=x onerror=alert(2)&gt; Welcome\n", 'chapters.vtt');
    $media = $this->createCaptionedMedia($this->videoType, [
      static::track($captions),
      static::track($chapters, 'chapters'),
    ]);
    $html = $this->renderMedia($media);
    $this->setRawContent($html);

    // The media's own thumbnail is an image; nothing from the file is.
    $this->assertCount(0, $this->nodes('//*[@onerror]'));
    $this->assertCount(0, $this->nodes('//img[@src="x"]'));
    $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;:', $html, 'The speaker is shown as text.');
    $this->assertStringContainsString('&lt;img src=x onerror=alert(2)&gt; Welcome', $html, 'The chapter title is shown as text.');
  }

  /**
   * The transcript reads well, names speakers and escapes everything.
   */
  public function testTranscript(): void {
    $captions = $this->createVttFile("WEBVTT\n\n00:00:00.500 --> 00:00:02.000\n<v Ada &amp; Co>Welcome to the <i>Acme</i> tour &lt;script&gt;alert(1)&lt;/script&gt;\n\n00:00:02.000 --> 00:00:03.000\n<b onclick=\"x\">Still</b> <lang fr>bonjour</lang>\n", 'captions.vtt');
    $descriptions = $this->createVttFile(static::descriptionsVtt(), 'descriptions.vtt');
    $chapters = $this->createVttFile(static::chaptersVtt(), 'chapters.vtt');
    $media = $this->createCaptionedMedia($this->videoType, [
      static::track($captions),
      static::track($descriptions, 'descriptions'),
      static::track($chapters, 'chapters'),
    ]);
    $html = $this->renderMedia($media);
    $this->setRawContent($html);

    // Nothing from the caption file runs or becomes an attribute.
    $this->assertStringNotContainsString('<script', $html);
    $this->assertStringNotContainsString('onclick', $html);
    $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);

    $transcript = $this->nodes('//div[@data-captions-transcripts-transcript]')[0];
    $this->assertSame('expanded', (string) $transcript['data-captions-transcripts-collapsible']);
    $this->assertSame('media-' . $media->id(), (string) $transcript['data-captions-transcripts-for']);
    $this->assertSame('Transcript', trim((string) $this->nodes('//h3[@data-captions-transcripts-heading]')[0]));
    $this->assertSame('en', (string) $this->nodes('//div[@data-captions-transcripts-body]')[0]['lang']);
    // Chapters one level below the transcript heading.
    $this->assertSame(['Welcome', 'Launch'], array_map('trim', array_map('strval', $this->nodes('//h4[contains(@class, "__chapter")]'))));
    $this->assertCount(1, $this->nodes('//h4[@data-captions-transcripts-chapter="0.000"]'));

    $paragraphs = $this->nodes('//p[contains(@class, "captions-transcripts-transcript__paragraph")]');
    $this->assertCount(2, $paragraphs);
    // The description comes first, labelled in words.
    $this->assertStringContainsString('captions-transcripts-transcript__paragraph--description', (string) $paragraphs[0]['class']);
    $this->assertSame('Description:', trim((string) $this->nodes('//p[1]/span[contains(@class, "__label")]')[0]));
    $this->assertSame('Ada & Co:', (string) $this->nodes('//span[contains(@class, "__speaker")]')[0]);
    $this->assertCount(1, $this->nodes('//span[contains(@class, "__cue")]/i[text()="Acme"]'));
    $this->assertCount(1, $this->nodes('//span[contains(@class, "__cue")]/b[text()="Still"][not(@onclick)]'));
    $this->assertCount(1, $this->nodes('//span[@lang="fr"][text()="bonjour"]'));
    $times = $this->nodes('//span[@data-captions-transcripts-time]');
    $this->assertSame('0.500', (string) $times[1]['data-captions-transcripts-time']);
    $this->assertSame('PT0S', (string) $times[1]->time['datetime']);
    $cues = $this->nodes('//span[@data-captions-transcripts-start]');
    $this->assertSame([
      '0.500',
      '2.000',
    ], [(string) $cues[1]['data-captions-transcripts-start'], (string) $cues[1]['data-captions-transcripts-end']]);
  }

  /**
   * The transcript follows the language being viewed, then the default.
   */
  public function testTrackSelection(): void {
    $english = $this->createVttFile("WEBVTT\n\n00:00.000 --> 00:01.000\nHello\n", 'en.vtt');
    $british = $this->createVttFile("WEBVTT\n\n00:00.000 --> 00:01.000\nHello, mate\n", 'en-gb.vtt');
    $french = $this->createVttFile("WEBVTT\n\n00:00.000 --> 00:01.000\nBonjour\n", 'fr.vtt');
    $media = $this->createCaptionedMedia($this->videoType, [
      static::track($french, 'subtitles', 'fr', TRUE, '', TRUE),
      static::track($british, 'subtitles', 'en-GB'),
      static::track($english, 'captions', 'en'),
    ]);
    $items = $media->get('field_captions');
    $this->assertInstanceOf(CaptionTrackItemList::class, $items);
    $tracks = $items->getTracks();
    $this->assertSame($english->id(), TrackSelector::select($tracks, [
      TrackKind::Captions,
      TrackKind::Subtitles,
    ], 'en')?->target_id);
    $this->assertSame($british->id(), TrackSelector::select($tracks, [
      TrackKind::Captions,
      TrackKind::Subtitles,
    ], 'en-GB')?->target_id);
    $this->assertSame($french->id(), TrackSelector::select($tracks, [
      TrackKind::Captions,
      TrackKind::Subtitles,
    ], 'de')?->target_id);
    $this->assertNull(TrackSelector::select($tracks, [TrackKind::Chapters], 'en'));
    $this->assertNull(TrackSelector::select($tracks, [TrackKind::Subtitles], 'de', TRUE));
  }

  /**
   * Without a reviewed spoken track there is no transcript at all.
   */
  public function testNoTranscriptFromDrafts(): void {
    $draft = $this->createVttFile(static::captionsVtt());
    $descriptions = $this->createVttFile(static::descriptionsVtt(), 'descriptions.vtt');
    $media = $this->createCaptionedMedia($this->videoType, [
      static::track($draft, reviewed: FALSE),
      static::track($descriptions, 'descriptions'),
    ]);
    $html = $this->renderMedia($media);
    $this->assertStringNotContainsString('data-captions-transcripts-transcript', $html);
    $this->assertStringNotContainsString('Welcome to the Acme', $html);
  }

  /**
   * A hand-written transcript in a text field gets the same wrapper.
   */
  public function testTextTranscript(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_transcript',
      'entity_type' => 'media',
      'type' => 'text_long',
    ])->save();
    FieldConfig::create(['field_name' => 'field_transcript', 'entity_type' => 'media', 'bundle' => 'video'])->save();
    \Drupal::service('entity_display.repository')->getViewDisplay('media', 'video')
      ->setComponent('field_transcript', [
        'type' => 'captions_transcripts_text_transcript',
        'settings' => ['heading' => 'Full transcript', 'heading_level' => 'h5'],
      ])
      ->save();
    $media = $this->createCaptionedMedia($this->videoType, [], [
      'field_transcript' => ['value' => '<p>Ada: Welcome.</p><script>alert(1)</script>', 'format' => 'plain_text'],
    ]);
    $html = $this->renderMedia($media);
    $this->setRawContent($html);
    $this->assertSame('Full transcript', trim((string) $this->nodes('//h5[@data-captions-transcripts-heading]')[0]));
    $this->assertSame('collapsed', (string) $this->nodes('//div[@data-captions-transcripts-transcript]')[0]['data-captions-transcripts-collapsible']);
    // Filtered by its text format: plain text escapes it.
    $this->assertStringNotContainsString('<script>', $html);
    $this->assertStringContainsString('&lt;script&gt;', $html);
  }

  /**
   * Download links list reviewed files with their size.
   */
  public function testDownloadLinks(): void {
    $captions = $this->createVttFile(static::captionsVtt());
    $draft = $this->createVttFile(static::captionsVtt(), 'draft.vtt');
    $media = $this->createCaptionedMedia($this->videoType, [
      static::track($captions, 'captions', 'en', TRUE, 'English'),
      static::track($draft, 'captions', 'fr', FALSE, 'Brouillon'),
    ]);
    $build = $media->get('field_captions')->view(['type' => 'captions_transcripts_download']);
    $this->setRawContent((string) \Drupal::service('renderer')->renderInIsolation($build));
    $links = $this->nodes('//a');
    $this->assertCount(1, $links);
    $this->assertStringStartsWith('English (WebVTT, ', (string) $links[0]);
    $this->assertSame('en', (string) $links[0]['hreflang']);
    $this->assertStringEndsWith('?download=1', (string) $links[0]['href']);
  }

  /**
   * The audio formatter adds tracks too.
   */
  public function testAudio(): void {
    $audio_type = $this->createMediaType('audio_file', ['id' => 'audio', 'label' => 'Audio']);
    $this->createCaptionField('audio');
    $captions = $this->createVttFile(static::captionsVtt());
    $media = $this->createCaptionedMedia($audio_type, [static::track($captions)]);
    $build = $media->get('field_media_audio_file')->view([
      'type' => 'captions_transcripts_audio',
      'settings' => ['caption_field' => 'field_captions'],
    ]);
    $this->setRawContent((string) \Drupal::service('renderer')->renderInIsolation($build));
    $this->assertCount(1, $this->nodes('//audio/track[@kind="captions"]'));
  }

  /**
   * Removing the caption field clears the player's setting.
   */
  public function testDependencies(): void {
    $display = \Drupal::service('entity_display.repository')->getViewDisplay('media', 'video');
    $this->assertContains('field.field.media.video.field_captions', $display->getDependencies()['config']);
    $this->captionFieldConfig()->delete();
    $display = \Drupal::service('entity_display.repository')->getViewDisplay('media', 'video');
    $component = $display->getComponent('field_media_video_file');
    $this->assertIsArray($component);
    $this->assertSame('', $component['settings']['caption_field']);
  }

}
