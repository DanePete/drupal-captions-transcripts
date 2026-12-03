<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Kernel\Ai;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\captions_transcripts_ai\CaptionDrafter;
use Drupal\captions_transcripts_ai\DraftException;
use Drupal\captions_transcripts_ai\DraftJobStore;
use Drupal\captions_transcripts_ai\DraftRunner;
use Drupal\captions_transcripts_ai\Event\CaptionDraftEvent;
use Drupal\captions_transcripts_ai\Hook\AiHooks;
use Drupal\captions_transcripts_ai\Plugin\QueueWorker\DraftCaptionsWorker;
use Drupal\captions_transcripts_ai_test\Plugin\AiProvider\CaptionsTestProvider;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\media\Entity\Media;
use Drupal\media\MediaInterface;
use Drupal\Tests\captions_transcripts\Kernel\CaptionsKernelTestBase;
use Drupal\Tests\captions_transcripts\Traits\AiDependencyTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests drafting captions with speech-to-text providers.
 *
 * Uses a fake provider and drupal/ai's own EchoAI test provider; no real
 * service is ever called.
 */
#[CoversClass(CaptionDrafter::class)]
#[CoversClass(DraftRunner::class)]
#[CoversClass(DraftJobStore::class)]
#[CoversClass(DraftCaptionsWorker::class)]
#[CoversClass(AiHooks::class)]
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class CaptionDrafterTest extends CaptionsKernelTestBase {

  use AiDependencyTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'dblog',
    'key',
    'ai',
    'ai_test',
    'captions_transcripts_ai',
    'captions_transcripts_ai_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // Everything here needs drupal/ai, which has no release for Drupal 12
    // yet: skipped there, saying so, and run wherever it can be installed.
    if (($reason = static::aiUnavailable()) !== NULL) {
      $this->markTestSkipped($reason);
    }
    parent::setUp();
    $this->installConfig(['ai', 'captions_transcripts_ai']);
    $this->installSchema('ai', []);
    $this->installSchema('dblog', ['watchdog']);
    $this->useModel('vtt');
    $this->setCurrentUser($this->createUser(['access content', 'view media', 'update any media']));
  }

  /**
   * Chooses the test provider's model.
   */
  private function useModel(string $model, string $provider = 'captions_test'): void {
    $this->config('captions_transcripts_ai.settings')->set('provider', $provider . '__' . $model)->save();
  }

  /**
   * Gets the calls the fake provider received.
   *
   * @return list<array<string, mixed>>
   *   The calls.
   */
  private function calls(): array {
    return \Drupal::service('state')->get(CaptionsTestProvider::STATE_KEY, []);
  }

  /**
   * Gets a media item's draft job, which must exist.
   *
   * @return array{status: string, message: string, langcode: string, updated: int}
   *   The job.
   */
  private function job(MediaInterface $media): array {
    $job = \Drupal::service(DraftJobStore::class)->get((string) $media->id());
    $this->assertNotNull($job);
    return $job;
  }

  /**
   * Creates a video with no tracks.
   */
  private function video(): MediaInterface {
    return $this->createCaptionedMedia($this->videoType, []);
  }

  /**
   * Gets the draft's file contents and the stored track.
   *
   * @return array{0: string, 1: \Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItem}
   *   The WebVTT and the track.
   */
  private function draftOf(MediaInterface $media): array {
    $media = $this->loadMedia($media->id());
    $item = $this->firstTrack($media);
    return [(string) file_get_contents((string) $item->entity?->getFileUri()), $item];
  }

  /**
   * A provider that speaks WebVTT gives an unreviewed captions track.
   */
  public function testWebVttDraft(): void {
    $media = $this->video();
    $file = \Drupal::service(CaptionDrafter::class)->draft($media, 'en-GB');
    [$vtt, $item] = $this->draftOf($media);

    $this->assertSame((string) $file->id(), (string) $item->target_id);
    $this->assertFalse($item->isReviewed());
    $this->assertSame('captions', $item->get('kind')->getValue());
    $this->assertSame('en-GB', $item->get('srclang')->getValue());
    $this->assertSame('text/vtt', $file->getMimeType());
    $this->assertStringStartsWith('public://captions/', (string) $file->getFileUri());
    $this->assertStringStartsWith("WEBVTT\n\nNOTE\nDraft made by speech recognition (captions_test vtt) on ", $vtt);
    $this->assertStringContainsString("00:00:00.000 --> 00:00:01.500\nWelcome to the Acme tour.", $vtt);

    $calls = $this->calls();
    $this->assertCount(1, $calls);
    $this->assertSame('vtt', $calls[0]['model']);
    $this->assertSame('vtt', $calls[0]['configuration']['response_format']);
    // Whisper-style APIs take the primary language subtag.
    $this->assertSame('en', $calls[0]['configuration']['language']);
    $this->assertSame(strlen('acme media bytes'), $calls[0]['bytes']);
    $this->assertSame('video/mp4', $calls[0]['mime']);
    $this->assertContains('captions_transcripts_ai', $calls[0]['tags']);
  }

  /**
   * Without WebVTT, timed segments are asked for and converted.
   */
  public function testSegmentsDraft(): void {
    $this->useModel('segments');
    $media = $this->video();
    \Drupal::service(CaptionDrafter::class)->draft($media);
    [$vtt] = $this->draftOf($media);
    $this->assertSame('verbose_json', $this->calls()[0]['configuration']['response_format']);
    $this->assertStringContainsString("00:00:01.500 --> 00:00:03.000\nRockets &amp; &lt;more&gt;.", $vtt);
  }

  /**
   * SRT is the last resort, and is converted.
   */
  public function testSrtDraft(): void {
    $this->useModel('srt');
    $media = $this->video();
    \Drupal::service(CaptionDrafter::class)->draft($media);
    [$vtt] = $this->draftOf($media);
    $this->assertSame('srt', $this->calls()[0]['configuration']['response_format']);
    $this->assertStringContainsString("00:00:00.000 --> 00:00:01.500\nWelcome to the <i>Acme</i> tour.", $vtt);
  }

  /**
   * Failures say why, and leave the media untouched.
   */
  public function testFailures(): void {
    $cases = [
      'plain' => [DraftException::NO_TIMING, 'returned text without timing'],
      'broken' => [DraftException::INVALID_OUTPUT, 'not valid WebVTT'],
      'huge' => [DraftException::PROVIDER_FAILED, 'refused the file as too large'],
      'busy' => [DraftException::PROVIDER_BUSY, 'busy or out of quota'],
    ];
    foreach ($cases as $model => [$reason, $message]) {
      $this->useModel($model);
      $media = $this->video();
      try {
        \Drupal::service(CaptionDrafter::class)->draft($media);
        $this->fail("Model $model should fail.");
      }
      catch (DraftException $e) {
        $this->assertSame($reason, $e->reason, $model);
        $this->assertStringContainsString($message, (string) $e->userMessage, $model);
        $this->assertSame($reason === DraftException::PROVIDER_BUSY, $e->isRetryable());
      }
      $this->assertTrue($this->loadMedia($media->id())->get('field_captions')->isEmpty(), $model);
    }
  }

  /**
   * Provider errors are logged without anything that looks like a key.
   */
  public function testLogRedaction(): void {
    $this->useModel('leaky');
    try {
      \Drupal::service(CaptionDrafter::class)->draft($this->video());
      $this->fail('The provider fails.');
    }
    catch (DraftException $e) {
      $this->assertSame(DraftException::PROVIDER_FAILED, $e->reason);
      $this->assertStringNotContainsString('sk-acme', (string) $e->userMessage);
    }
    $result = \Drupal::service('database')->select('watchdog', 'w')
      ->fields('w', ['message', 'variables'])
      ->condition('type', 'captions_transcripts_ai')
      ->execute();
    $this->assertNotNull($result);
    $logged = $result->fetchAll();
    $this->assertCount(1, $logged);
    $text = $logged[0]->message . ' ' . $logged[0]->variables;
    $this->assertStringContainsString('[redacted]', $text);
    $this->assertStringNotContainsString('acme1234567890', $text);
  }

  /**
   * The drupal/ai EchoAI test provider returns untimed text: refused.
   */
  public function testEchoProvider(): void {
    $this->useModel('gpt-test', 'echoai');
    $media = $this->video();
    try {
      \Drupal::service(CaptionDrafter::class)->draft($media);
      $this->fail('EchoAI output has no timing.');
    }
    catch (DraftException $e) {
      $this->assertSame(DraftException::NO_TIMING, $e->reason);
    }
  }

  /**
   * Files over the limit are never sent, and the message gives both sizes.
   */
  public function testSizeLimit(): void {
    $this->config('captions_transcripts_ai.settings')->set('max_file_size', '10')->save();
    $media = $this->video();
    try {
      \Drupal::service(CaptionDrafter::class)->draft($media);
      $this->fail('The file is over the limit.');
    }
    catch (DraftException $e) {
      $this->assertSame(DraftException::TOO_LARGE, $e->reason);
      $this->assertStringContainsString('The media file is 16 bytes, larger than the 10 bytes', (string) $e->userMessage);
    }
    $this->assertSame([], $this->calls());
  }

  /**
   * Missing pieces are explained.
   */
  public function testMissingSetup(): void {
    $this->config('captions_transcripts_ai.settings')->set('provider', '')->save();
    try {
      \Drupal::service(CaptionDrafter::class)->draft($this->video());
      $this->fail('There is no provider.');
    }
    catch (DraftException $e) {
      $this->assertSame(DraftException::NO_PROVIDER, $e->reason);
    }

    // The site default for speech to text is used when none is chosen.
    $this->config('ai.settings')->set('default_providers.speech_to_text', [
      'provider_id' => 'captions_test',
      'model_id' => 'vtt',
    ])->save();
    \Drupal::service(CaptionDrafter::class)->draft($media = $this->video());
    $this->assertFalse($this->loadMedia($media->id())->get('field_captions')->isEmpty());

    // Remote video has no local audio.
    $remote_type = $this->createMediaType('oembed:video', ['id' => 'remote', 'label' => 'Remote']);
    $this->createCaptionField('remote');
    $remote = $this->createCaptionedMedia($remote_type, []);
    try {
      \Drupal::service(CaptionDrafter::class)->draft($remote);
      $this->fail('Remote video has no audio file.');
    }
    catch (DraftException $e) {
      $this->assertSame(DraftException::NO_AUDIO, $e->reason);
    }

    // Image media have no caption field.
    $image_type = $this->createMediaType('image', ['id' => 'picture', 'label' => 'Picture']);
    $image = Media::create(['bundle' => 'picture', 'name' => 'Acme logo']);
    try {
      \Drupal::service(CaptionDrafter::class)->draft($image);
      $this->fail('Images have no caption field.');
    }
    catch (DraftException $e) {
      $this->assertSame(DraftException::NO_CAPTION_FIELD, $e->reason);
    }
    $this->assertSame('picture', $image_type->id());
  }

  /**
   * A media type can send a separate, smaller audio file.
   */
  public function testAudioField(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_audio_rendition',
      'entity_type' => 'media',
      'type' => 'file',
      'settings' => ['uri_scheme' => 'public'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_audio_rendition',
      'entity_type' => 'media',
      'bundle' => 'video',
      'settings' => ['file_extensions' => 'mp3'],
    ])->save();
    $this->config('captions_transcripts_ai.settings')->set('audio_fields', ['video' => 'field_audio_rendition'])->save();
    $audio = \Drupal::service('file.repository')->writeData('smaller', 'public://acme-audio.mp3');
    $media = $this->createCaptionedMedia($this->videoType, [], ['field_audio_rendition' => ['target_id' => $audio->id()]]);
    \Drupal::service(CaptionDrafter::class)->draft($media);
    $this->assertSame(strlen('smaller'), $this->calls()[0]['bytes']);
    $this->assertSame('audio/mpeg', $this->calls()[0]['mime']);
  }

  /**
   * Subscribers can rescue or correct a draft.
   */
  public function testEvent(): void {
    $this->useModel('plain');
    \Drupal::service('event_dispatcher')->addListener(CaptionDraftEvent::class, static function (CaptionDraftEvent $event): void {
      $event->webVtt = "WEBVTT\n\n00:00.000 --> 00:02.000\n" . strtoupper($event->output->getNormalized()) . "\n";
    });
    $media = $this->video();
    \Drupal::service(CaptionDrafter::class)->draft($media);
    [$vtt] = $this->draftOf($media);
    $this->assertStringContainsString('WELCOME TO THE ACME TOUR.', $vtt);
  }

  /**
   * Header lines a provider writes under WEBVTT stay in the header.
   *
   * The note goes below them: above them they would be text outside any
   * cue, and the draft would be refused as invalid.
   */
  public function testHeaderLinesKept(): void {
    $this->useModel('plain');
    \Drupal::service('event_dispatcher')->addListener(CaptionDraftEvent::class, static function (CaptionDraftEvent $event): void {
      $event->webVtt = "WEBVTT\nKind: captions\nLanguage: en\n\n00:00.000 --> 00:02.000\nWelcome to the Acme tour.\n";
    });
    $media = $this->video();
    \Drupal::service(CaptionDrafter::class)->draft($media);
    [$vtt] = $this->draftOf($media);
    $this->assertStringStartsWith("WEBVTT\nKind: captions\nLanguage: en\n\nNOTE\nDraft made by speech recognition", $vtt);
    $this->assertStringContainsString("\n\n00:00.000 --> 00:02.000\nWelcome to the Acme tour.\n", $vtt);
  }

  /**
   * A draft joins a pending revision rather than replacing it.
   *
   * Under content moderation an editor's changes wait in a revision newer
   * than the published one; saving a copy of the published revision with the
   * draft added would put those changes out of date, and leave the draft
   * where the Captions tab, which shows the latest revision, cannot see it.
   */
  public function testDraftJoinsPendingRevision(): void {
    $this->videoType->setNewRevision(TRUE);
    $this->videoType->save();
    $media = $this->video();
    $storage = \Drupal::entityTypeManager()->getStorage('media');
    $pending = $storage->createRevision($this->loadMedia($media->id()), FALSE);
    $pending->setName('Acme rocket tour, second cut');
    $pending->save();

    $this->assertSame(DraftJobStore::DONE, \Drupal::service(DraftRunner::class)->run((string) $media->id(), 'en')['status']);

    $storage->resetCache();
    $latest_id = $storage->getLatestRevisionId((string) $media->id());
    $this->assertNotNull($latest_id);
    $latest = $storage->loadRevision($latest_id);
    $this->assertInstanceOf(MediaInterface::class, $latest);
    $this->assertFalse($latest->isDefaultRevision());
    $this->assertSame('Acme rocket tour, second cut', $latest->getName());
    $this->assertCount(1, $latest->get('field_captions'));
    $this->assertFalse($this->firstTrack($latest)->isReviewed());
    // The published revision is left as it was.
    $published = $this->loadMedia($media->id());
    $this->assertSame('Acme rocket tour', $published->getName());
    $this->assertTrue($published->get('field_captions')->isEmpty());
  }

  /**
   * Reviewed captions without a label leave no room for a draft beside them.
   *
   * Two unlabeled captions tracks in one language cannot be told apart, so
   * the media form would refuse to save; the provider is not paid for that.
   */
  public function testDraftBesideReviewedCaptions(): void {
    $media = $this->createCaptionedMedia($this->videoType, [static::track($this->createVttFile(static::captionsVtt()))]);
    $runner = \Drupal::service(DraftRunner::class);
    $result = $runner->run((string) $media->id(), 'en');
    $this->assertSame(DraftJobStore::FAILED, $result['status']);
    $this->assertStringContainsString('already has captions in this language', $result['message']);
    $this->assertSame([], $this->calls());
    $media = $this->loadMedia($media->id());
    $this->assertCount(1, $media->get('field_captions'));
    $this->assertCount(0, $media->validate());

    // Captions in another language do not stand in the way.
    $this->assertSame(DraftJobStore::DONE, $runner->run((string) $media->id(), 'fr')['status']);
    $this->assertCount(0, $this->loadMedia($media->id())->validate());
  }

  /**
   * A busy provider during "Draft now" leaves a draft that cron really makes.
   *
   * The editor is told the draft will be tried again later, so it has to be
   * in the queue, once however often they press the button.
   */
  public function testBusyProviderQueuesRetry(): void {
    $this->useModel('busy');
    $media = $this->video();
    $runner = \Drupal::service(DraftRunner::class);
    $queue = \Drupal::service('queue')->get(DraftRunner::QUEUE);
    $result = $runner->run((string) $media->id(), 'en');
    $this->assertSame(DraftRunner::RETRY, $result['status']);
    $this->assertStringContainsString('tried again later', $result['message']);
    $this->assertSame(DraftJobStore::QUEUED, $this->job($media)['status']);
    $this->assertSame(1, $queue->numberOfItems());
    $runner->run((string) $media->id(), 'en');
    $this->assertSame(1, $queue->numberOfItems());

    // Once the provider answers again, cron makes the draft.
    $this->useModel('vtt');
    \Drupal::service('cron')->run();
    $this->assertSame(0, $queue->numberOfItems());
    $this->assertSame(DraftJobStore::DONE, $this->job($media)['status']);
    $this->assertFalse($this->loadMedia($media->id())->get('field_captions')->isEmpty());
  }

  /**
   * Pressing draft again neither queues nor pays for a second draft.
   */
  public function testRepeatedRequests(): void {
    $media = $this->video();
    $runner = \Drupal::service(DraftRunner::class);
    $this->assertTrue($runner->request($media, 'en'));
    $this->assertFalse($runner->request($media, 'en'));
    $this->assertSame(1, \Drupal::service('queue')->get(DraftRunner::QUEUE)->numberOfItems());
    \Drupal::service('cron')->run();
    $this->assertCount(1, $this->calls());

    // The draft now waits for review; another is refused before the provider
    // is called, because it would be a second unlabeled track.
    $this->assertFalse($runner->isWaiting((string) $media->id()));
    $result = $runner->run((string) $media->id(), 'en');
    $this->assertSame(DraftJobStore::FAILED, $result['status']);
    $this->assertStringContainsString('already waiting for review', $result['message']);
    $this->assertCount(1, $this->calls());
    $this->assertCount(1, $this->loadMedia($media->id())->get('field_captions'));

    // Another language is a different track, so it is allowed.
    $this->assertSame(DraftJobStore::DONE, $runner->run((string) $media->id(), 'fr')['status']);
    $this->assertCount(2, $this->loadMedia($media->id())->get('field_captions'));
  }

  /**
   * Queued drafts run on cron, and their state is kept for the review page.
   */
  public function testQueueAndJobs(): void {
    $media = $this->video();
    $runner = \Drupal::service(DraftRunner::class);
    $jobs = \Drupal::service(DraftJobStore::class);
    $runner->request($media, 'en');
    $this->assertSame(DraftJobStore::QUEUED, $this->job($media)['status']);
    $this->assertSame(1, \Drupal::service('queue')->get(DraftRunner::QUEUE)->numberOfItems());

    \Drupal::service('cron')->run();
    $this->assertSame(0, \Drupal::service('queue')->get(DraftRunner::QUEUE)->numberOfItems());
    $this->assertSame(DraftJobStore::DONE, $this->job($media)['status']);
    $this->assertFalse($this->loadMedia($media->id())->get('field_captions')->isEmpty());

    // A failure is recorded with its message and not retried.
    $this->useModel('plain');
    $other = $this->video();
    $result = $runner->run((string) $other->id());
    $this->assertSame(DraftJobStore::FAILED, $result['status']);
    $this->assertStringContainsString('without timing', $this->job($other)['message']);

    // A busy provider suspends the queue and keeps the item.
    $this->useModel('busy');
    $worker = \Drupal::service('plugin.manager.queue_worker')->createInstance(DraftRunner::QUEUE);
    $this->assertInstanceOf(DraftCaptionsWorker::class, $worker);
    try {
      $worker->processItem(['media_id' => $other->id(), 'langcode' => '']);
      $this->fail('The queue should be suspended.');
    }
    catch (SuspendQueueException) {
      $this->assertSame(DraftJobStore::QUEUED, $this->job($other)['status']);
      // Cron puts the item back itself; the worker adds no second one.
      $this->assertSame(0, \Drupal::service('queue')->get(DraftRunner::QUEUE)->numberOfItems());
    }

    // Deleting the media forgets its job.
    $other->delete();
    $this->assertNull($jobs->get((string) $other->id()));
    // A job for media that is gone fails cleanly.
    $this->assertSame(DraftJobStore::FAILED, $runner->run(999999)['status']);
  }

  /**
   * New media can be drafted automatically, when the site asks for it.
   */
  public function testAutoDraft(): void {
    $queue = \Drupal::service('queue')->get(DraftRunner::QUEUE);
    $this->video();
    $this->assertSame(0, $queue->numberOfItems());

    $this->config('captions_transcripts_ai.settings')->set('auto_draft', TRUE)->save();
    $this->video();
    $this->assertSame(1, $queue->numberOfItems());
    // Media that arrive with captions are left alone.
    $this->createCaptionedMedia($this->videoType, [static::track($this->createVttFile(static::captionsVtt()), reviewed: FALSE)]);
    $this->assertSame(1, $queue->numberOfItems());
  }

  /**
   * Uninstalling removes the queue and the job records.
   */
  public function testUninstall(): void {
    $media = $this->video();
    \Drupal::service(DraftRunner::class)->request($media);
    \Drupal::service('module_installer')->uninstall(['captions_transcripts_ai']);
    $this->assertSame([], \Drupal::service('keyvalue')->get('captions_transcripts_ai.jobs')->getAll());
    $this->assertSame(0, \Drupal::service('queue')->get(DraftRunner::QUEUE)->numberOfItems());
  }

}
