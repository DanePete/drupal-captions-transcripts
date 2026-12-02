<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Kernel;

use Drupal\captions_transcripts\CaptionFileLoader;
use Drupal\captions_transcripts\CaptionSetup;
use Drupal\captions_transcripts\Hook\ThemeHooks;
use Drupal\field\Entity\FieldConfig;
use Drupal\Core\Language\LanguageInterface;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests setups other than the default: setup, scripts, storage, languages.
 */
#[CoversClass(CaptionSetup::class)]
#[CoversClass(ThemeHooks::class)]
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class CompatibilityTest extends CaptionsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['file_test', 'language'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['language']);
    $this->setCurrentUser($this->createUser(['access content', 'view media']));
  }

  /**
   * One step sets up a media type; running it again changes nothing.
   */
  public function testSetup(): void {
    $setup = \Drupal::service(CaptionSetup::class);
    $audio = $this->createMediaType('audio_file', ['id' => 'podcast', 'label' => 'Podcast']);
    $remote = $this->createMediaType('oembed:video', ['id' => 'remote', 'label' => 'Remote video']);
    $image = $this->createMediaType('image', ['id' => 'picture', 'label' => 'Picture']);
    $repository = \Drupal::service('entity_display.repository');
    // The site's own player settings must survive.
    $repository->getViewDisplay('media', 'podcast')
      ->setComponent('field_media_audio_file', ['type' => 'file_audio', 'weight' => 3, 'settings' => ['loop' => TRUE]])
      ->save();

    $this->assertFalse($setup->applies($image));
    $this->assertSame([], $setup->setUp($image));

    $this->assertCount(4, $setup->setUp($audio));
    $storage = FieldStorageConfig::loadByName('media', CaptionSetup::FIELD_NAME);
    $this->assertNotNull($storage);
    $this->assertSame('caption_track', $storage->getType());
    $this->assertSame(-1, $storage->getCardinality());
    $this->assertNotNull(FieldConfig::loadByName('media', 'podcast', CaptionSetup::FIELD_NAME));
    $this->assertSame('caption_track', $repository->getFormDisplay('media', 'podcast')->getComponent(CaptionSetup::FIELD_NAME)['type'] ?? NULL);
    $player = $repository->getViewDisplay('media', 'podcast')->getComponent('field_media_audio_file');
    $this->assertIsArray($player);
    $this->assertSame('captions_transcripts_audio', $player['type']);
    $this->assertSame(CaptionSetup::FIELD_NAME, $player['settings']['caption_field']);
    $this->assertTrue($player['settings']['loop']);
    $transcript = $repository->getViewDisplay('media', 'podcast')->getComponent(CaptionSetup::FIELD_NAME);
    $this->assertIsArray($transcript);
    $this->assertSame('captions_transcripts_transcript', $transcript['type']);
    $this->assertSame('hidden', $transcript['label']);
    $this->assertSame(4, $transcript['weight']);

    // Idempotent.
    $this->assertSame([], $setup->setUp($audio));

    // Remote video gets the field and a transcript; its player is the
    // provider's and is left alone.
    $setup->setUp($remote);
    $this->assertNull($repository->getViewDisplay('media', 'remote')->getComponent('field_media_oembed_video'));
    $this->assertSame('captions_transcripts_transcript', $repository->getViewDisplay('media', 'remote')->getComponent(CaptionSetup::FIELD_NAME)['type'] ?? NULL);

    // A type whose file is hidden keeps it hidden, and the setup says so.
    $hidden = $this->createMediaType('video_file', ['id' => 'hidden_video', 'label' => 'Hidden video']);
    $messages = array_map('strval', $setup->setUp($hidden));
    $this->assertStringContainsString('The media file is hidden on the default display', implode(' ', $messages));
    $hidden_source = (string) $hidden->getSource()->getConfiguration()['source_field'];
    $this->assertNull($repository->getViewDisplay('media', 'hidden_video')->getComponent($hidden_source));
    $this->assertSame([], $setup->setUp($hidden));

    // A media type with its own caption field keeps using it.
    $setup->setUp($this->videoType);
    $this->assertNull(FieldConfig::loadByName('media', 'video', CaptionSetup::FIELD_NAME));
    $this->assertNotNull($repository->getFormDisplay('media', 'video')->getComponent('field_captions'));
  }

  /**
   * Right-to-left transcripts read right to left on any page.
   */
  public function testRightToLeft(): void {
    // cspell:disable
    $speaker = 'آدا';
    $welcome = 'مرحبا بكم في جولة أكمي.';
    $rocket = 'صاروخ أحمر.';
    // cspell:enable
    $arabic = $this->createVttFile("WEBVTT\n\n00:00.000 --> 00:02.000\n<v $speaker>$welcome\n", 'ar.vtt');
    $descriptions = $this->createVttFile("WEBVTT\n\n00:00.000 --> 00:00.500\n$rocket\n", 'ar-desc.vtt');
    $media = $this->createCaptionedMedia($this->videoType, [
      static::track($arabic, 'captions', 'ar'),
      static::track($descriptions, 'descriptions', 'ar'),
    ]);
    $render = function () use ($media): string {
      $build = $media->get('field_captions')->view(['type' => 'captions_transcripts_transcript']);
      return (string) \Drupal::service('renderer')->renderInIsolation($build);
    };

    // On an English page: the body is Arabic and right to left; the
    // interface label stays English and left to right.
    $this->setRawContent($render());
    $body = $this->nodes('//div[@data-captions-transcripts-body]')[0];
    $this->assertSame('ar', (string) $body['lang']);
    $this->assertSame('rtl', (string) $body['dir']);
    $label = $this->nodes('//span[contains(@class, "__label")]')[0];
    $this->assertSame('en', (string) $label['lang']);
    $this->assertSame('ltr', (string) $label['dir']);
    $this->assertSame($speaker . ':', (string) $this->nodes('//span[contains(@class, "__speaker")]')[0]);

    // A configured language's own direction wins over the built-in list,
    // which knows nothing of a private-use tag.
    ConfigurableLanguage::create([
      'id' => 'x-acme',
      'label' => 'Acme script',
      'direction' => LanguageInterface::DIRECTION_RTL,
    ])->save();
    $acme = $this->createVttFile("WEBVTT\n\n00:00.000 --> 00:02.000\nWelcome.\n", 'acme.vtt');
    $media->set('field_captions', [static::track($acme, 'captions', 'x-acme')])->save();
    $this->setRawContent($render());
    $this->assertSame('rtl', (string) $this->nodes('//div[@data-captions-transcripts-body]')[0]['dir']);

    // On an Arabic page an English transcript reads left to right, while
    // its interface words follow the page.
    ConfigurableLanguage::createFromLangcode('ar')->save();
    $this->config('system.site')->set('default_langcode', 'ar')->save();
    \Drupal::service('language_manager')->reset();
    $english = $this->createVttFile("WEBVTT\n\n00:00.000 --> 00:02.000\nWelcome.\n", 'en.vtt');
    $media->set('field_captions', [
      static::track($english),
      static::track($this->createVttFile(static::descriptionsVtt(), 'en-desc.vtt'), 'descriptions'),
    ])->save();
    $this->setRawContent($render());
    $body = $this->nodes('//div[@data-captions-transcripts-body]')[0];
    $this->assertSame('en', (string) $body['lang']);
    $this->assertSame('ltr', (string) $body['dir']);
    $label = $this->nodes('//span[contains(@class, "__label")]')[0];
    $this->assertSame('ar', (string) $label['lang']);
    $this->assertSame('rtl', (string) $label['dir']);
  }

  /**
   * Caption files on a remote-style stream wrapper parse, render and serve.
   *
   * The dummy-remote wrapper has no local path, like S3 or other object
   * storage wrappers.
   */
  public function testRemoteStorage(): void {
    $storage = FieldStorageConfig::loadByName('media', 'field_captions');
    $this->assertNotNull($storage);
    $remote_type = $this->createMediaType('audio_file', ['id' => 'remote_audio', 'label' => 'Remote audio']);
    FieldStorageConfig::create([
      'field_name' => 'field_remote_captions',
      'entity_type' => 'media',
      'type' => 'caption_track',
      'cardinality' => -1,
      'settings' => ['uri_scheme' => 'dummy-remote'],
    ])->save();
    FieldConfig::create(['field_name' => 'field_remote_captions', 'entity_type' => 'media', 'bundle' => 'remote_audio'])->save();

    $file = $this->createVttFile(static::captionsVtt(), 'remote.vtt', 'dummy-remote');
    $this->assertFalse(\Drupal::service('file_system')->realpath((string) $file->getFileUri()));
    $this->assertCount(4, \Drupal::service(CaptionFileLoader::class)->parse($file)->cues);

    $media = $this->createCaptionedMedia($remote_type, [], ['field_remote_captions' => [static::track($file)]]);
    $this->assertSame([], array_map('strval', iterator_to_array($media->validate())));

    $build = $media->get('field_media_audio_file')->view([
      'type' => 'captions_transcripts_audio',
      'settings' => ['caption_field' => 'field_remote_captions'],
    ]);
    $this->setRawContent((string) \Drupal::service('renderer')->renderInIsolation($build));
    $src = (string) $this->nodes('//audio/track')[0]['src'];
    // The track is served from the site, so it needs no CORS on the store.
    $this->assertStringStartsWith('/captions-transcripts/track/media/', (string) parse_url($src, PHP_URL_PATH));

    $request = Request::create((string) parse_url($src, PHP_URL_PATH));
    $response = \Drupal::service('http_kernel')->handle($request);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(static::captionsVtt(), $response->getContent());
    $this->assertSame('text/vtt; charset=utf-8', $response->headers->get('Content-Type'));
  }

  /**
   * On a site in a subdirectory, tracks are addressed and served under it.
   *
   * Many hosts serve Drupal from a subdirectory, and so does drupal.org's
   * test runner (/web). The player, the download links and the route itself
   * must all carry the base path, and none may assume the site is at "/".
   */
  public function testSubdirectory(): void {
    $captions = $this->createVttFile(static::captionsVtt());
    $media = $this->createCaptionedMedia($this->videoType, [static::track($captions)]);
    $server = [
      'SCRIPT_NAME' => '/web/index.php',
      'SCRIPT_FILENAME' => $this->root . '/index.php',
    ];
    $page = Request::create('/web/media/' . $media->id(), 'GET', [], [], [], $server);
    $this->assertSame('/web', $page->getBasePath());
    \Drupal::requestStack()->push($page);
    \Drupal::service('router.request_context')->fromRequest($page);
    $track = '/web/captions-transcripts/track/media/' . $media->id() . '/field_captions/' . $captions->id();

    $player = $media->get('field_media_video_file')->view([
      'type' => 'captions_transcripts_video',
      'settings' => ['caption_field' => 'field_captions'],
    ]);
    $this->setRawContent((string) \Drupal::service('renderer')->renderInIsolation($player));
    $this->assertSame($track, (string) $this->nodes('//video/track')[0]['src']);

    $links = $media->get('field_captions')->view(['type' => 'captions_transcripts_download']);
    $this->setRawContent((string) \Drupal::service('renderer')->renderInIsolation($links));
    $this->assertSame($track . '?download=1', (string) $this->nodes('//a')[0]['href']);

    // The address the player was given is the one the site answers.
    $response = \Drupal::service('http_kernel')->handle(Request::create($track, 'GET', [], [], [], $server));
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(static::captionsVtt(), $response->getContent());
  }

}
