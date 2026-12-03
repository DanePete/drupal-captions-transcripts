<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts_ai;

use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\Exception\AiQuotaException;
use Drupal\ai\Exception\AiRateLimitException;
use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\ai\OperationType\SpeechToText\SpeechToTextInput;
use Drupal\ai\OperationType\SpeechToText\SpeechToTextOutput;
use Drupal\ai\Plugin\ProviderProxy;
use Drupal\captions_transcripts\CaptionTrackLocator;
use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItem;
use Drupal\captions_transcripts\TrackKind;
use Drupal\captions_transcripts\WebVtt\LanguageTag;
use Drupal\captions_transcripts\WebVtt\WebVttParser;
use Drupal\captions_transcripts_ai\Event\CaptionDraftEvent;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Render\PlainTextOutput;
use Drupal\Component\Utility\Bytes;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\RevisionableEntityBundleInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Utility\Token;
use Drupal\file\FileInterface;
use Drupal\file\FileRepositoryInterface;
use Drupal\media\MediaInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Drafts captions for a media item with a speech-to-text provider.
 *
 * The draft is saved as a new, unreviewed track, so it is never shown to
 * visitors until a reviewer has checked it. A note at the top of the file
 * says it was machine-made.
 */
class CaptionDrafter {

  public function __construct(
    #[Autowire(service: 'ai.provider')]
    protected AiProviderPluginManager $providers,
    protected ConfigFactoryInterface $configFactory,
    protected CaptionTrackLocator $locator,
    protected TranscriptionConverter $converter,
    protected EventDispatcherInterface $eventDispatcher,
    protected FileRepositoryInterface $fileRepository,
    protected FileSystemInterface $fileSystem,
    protected Token $token,
    protected LanguageManagerInterface $languageManager,
    protected TimeInterface $time,
    protected AccountInterface $currentUser,
    #[Autowire(service: 'logger.channel.captions_transcripts_ai')]
    protected LoggerChannelInterface $logger,
  ) {}

  /**
   * Makes a draft caption track.
   *
   * @param \Drupal\media\MediaInterface $media
   *   The media item.
   * @param string|null $langcode
   *   The spoken language, or NULL for the media item's language.
   *
   * @return \Drupal\file\FileInterface
   *   The new caption file, now an unreviewed track of the media item.
   *
   * @throws \Drupal\captions_transcripts_ai\DraftException
   *   When no draft could be made; the message says why.
   */
  public function draft(MediaInterface $media, ?string $langcode = NULL): FileInterface {
    // The draft joins the latest revision, as an edit does: added to a copy
    // of the published revision, it would put a pending draft (content
    // moderation) out of date and sit where the Captions tab cannot see it.
    $latest = $this->locator->latestRevision($media);
    if ($latest instanceof MediaInterface) {
      $media = $latest;
    }
    $fields = $this->locator->captionFields($media);
    if ($fields === []) {
      throw new DraftException(DraftException::NO_CAPTION_FIELD, new TranslatableMarkup('This media type has no caption track field to put a draft in.'));
    }
    $field_name = $fields[0];
    $langcode = $this->language($media, $langcode);
    // Each draft is a paid provider call, and a second unlabeled captions
    // track in the same language would stop the media form from saving, so
    // the first draft has to be reviewed or removed before another is made,
    // and reviewed captions need a label before a draft can sit beside them.
    foreach ($media->get($field_name) as $existing) {
      if ($existing instanceof CaptionTrackItem
        && $existing->getKind() === TrackKind::Captions
        && strtolower(trim((string) $existing->get('srclang')->getValue())) === strtolower($langcode)
        && trim((string) $existing->get('label')->getValue()) === '') {
        throw new DraftException(DraftException::DRAFT_EXISTS, $existing->isReviewed()
          ? new TranslatableMarkup('This media item already has captions in this language with no label. Give them a label on the media form, or remove them, before drafting again.')
          : new TranslatableMarkup('A draft in this language is already waiting for review. Review it, or remove it from the media item, before drafting again.'));
      }
    }
    $audio = $this->audioFile($media);
    $this->checkSize($audio);

    [$provider, $model] = $this->provider();
    $provider->getPlugin()->setConfiguration($this->providerConfiguration($provider, $model, $langcode));

    $data = file_get_contents((string) $audio->getFileUri());
    if ($data === FALSE) {
      throw new DraftException(DraftException::NO_AUDIO, new TranslatableMarkup('The media file could not be read.'));
    }
    $input = new SpeechToTextInput(new AudioFile($data, (string) $audio->getMimeType(), (string) $audio->getFilename()));
    try {
      // Through the proxy, not the plugin, so the AI module's events, logging
      // and guardrails apply. The proxy forwards operations with __call().
      $output = $provider->__call('speechToText', [$input, $model, ['captions_transcripts_ai']]);
    }
    catch (AiRateLimitException | AiQuotaException $e) {
      throw new DraftException(DraftException::PROVIDER_BUSY, new TranslatableMarkup('The speech-to-text provider is busy or out of quota. The draft will be tried again later.'), $e);
    }
    catch (\Throwable $e) {
      $this->logger->error('Speech-to-text failed for media @id: @class: @message', [
        '@id' => $media->id(),
        '@class' => $e::class,
        '@message' => $this->redact($e->getMessage()),
      ]);
      $message = preg_match('/\b413\b|too large|maximum (?:content|file) size/i', $e->getMessage())
        ? new TranslatableMarkup('The speech-to-text provider refused the file as too large. Lower the size limit in the AI caption drafting settings to match the provider, and add a smaller audio file to the media item.')
        : new TranslatableMarkup('The speech-to-text provider could not transcribe the file. The site log has the details.');
      throw new DraftException(DraftException::PROVIDER_FAILED, $message, $e);
    }
    if (!$output instanceof SpeechToTextOutput) {
      throw new DraftException(DraftException::PROVIDER_FAILED, new TranslatableMarkup('The speech-to-text provider returned nothing.'));
    }

    $config = $this->configFactory->get('captions_transcripts_ai.settings');
    $vtt = $this->converter->convert(
      $output->getNormalized(),
      $output->getRawOutput(),
      (int) ($config->get('max_line_length') ?: 42),
      (int) ($config->get('max_lines') ?: 2),
    );
    $event = new CaptionDraftEvent($media, $output, $langcode, $vtt);
    $this->eventDispatcher->dispatch($event);
    $vtt = $event->webVtt;
    if ($vtt === NULL) {
      throw new DraftException(DraftException::NO_TIMING, new TranslatableMarkup('The speech-to-text provider returned text without timing, so it cannot become captions. Use a provider and model that return WebVTT, SRT or timed segments.'));
    }
    $vtt = $this->addNote($vtt, $provider->getPlugin()->getPluginId() . ' ' . $model);
    $result = (new WebVttParser())->parse($vtt);
    if (!$result->isValid()) {
      throw new DraftException(DraftException::INVALID_OUTPUT, new TranslatableMarkup('The speech-to-text provider returned captions that are not valid WebVTT (@count errors), so no draft was saved.', ['@count' => $result->errorCount]));
    }

    $file = $this->writeFile($media, $field_name, $langcode, $vtt);
    $media->get($field_name)->appendItem([
      'target_id' => $file->id(),
      'kind' => 'captions',
      'srclang' => $langcode,
      'label' => '',
      'is_default' => FALSE,
      'reviewed' => FALSE,
    ]);
    $type = $media->bundle->entity;
    if ($type instanceof RevisionableEntityBundleInterface && $type->shouldCreateNewRevision()) {
      $media->setNewRevision(TRUE);
      $media->setRevisionLogMessage('Draft captions added by speech recognition; waiting for review.');
      $media->setRevisionUserId((int) $this->currentUser->id());
      $media->setRevisionCreationTime($this->time->getRequestTime());
    }
    $media->save();
    $this->logger->info('Drafted @count caption cues for media @id; the track waits for review.', [
      '@count' => count($result->cues),
      '@id' => $media->id(),
    ]);
    return $file;
  }

  /**
   * Removes anything that looks like a credential from a provider message.
   *
   * Some APIs echo part of a rejected key back in their error, and the site
   * log is no place for it.
   */
  protected function redact(string $message): string {
    $message = (string) preg_replace('/\b(?:sk|pk|rk|key|token|bearer)[-_ ]?[A-Za-z0-9_\-*.]{6,}/i', '[redacted]', $message);
    return mb_strlen($message) > 500 ? mb_substr($message, 0, 500) . '…' : $message;
  }

  /**
   * Gets the file whose audio is transcribed.
   *
   * A media type can name a separate field, typically a small audio-only
   * rendition, so that large videos stay under the provider's limit.
   */
  public function audioFile(MediaInterface $media): FileInterface {
    $fields = (array) $this->configFactory->get('captions_transcripts_ai.settings')->get('audio_fields');
    $field_name = (string) ($fields[$media->bundle()] ?? '');
    $source = $media->getSource();
    if ($field_name === '' && in_array($source->getPluginId(), ['video_file', 'audio_file'], TRUE)) {
      $field_name = (string) ($source->getConfiguration()['source_field'] ?? '');
    }
    $file = ($field_name !== '' && $media->hasField($field_name)) ? $media->get($field_name)->entity : NULL;
    if (!$file instanceof FileInterface) {
      throw new DraftException(DraftException::NO_AUDIO, new TranslatableMarkup('This media item has no local audio or video file to transcribe. Remote videos are captioned at their provider; to draft one here, give its media type an audio field in the AI caption drafting settings.'));
    }
    return $file;
  }

  /**
   * Refuses files larger than the provider accepts, with a clear message.
   */
  public function checkSize(FileInterface $file): void {
    $limit = (int) Bytes::toNumber((string) ($this->configFactory->get('captions_transcripts_ai.settings')->get('max_file_size') ?: '25 MB'));
    $size = (int) $file->getSize();
    if ($limit > 0 && $size > $limit) {
      throw new DraftException(DraftException::TOO_LARGE, new TranslatableMarkup('The media file is @size, larger than the @limit the speech-to-text provider accepts. Add a smaller audio-only version (a 64 kbps MP3 holds about an hour in 25 MB) and choose it as the audio field for this media type in the AI caption drafting settings.', [
        '@size' => ByteSizeMarkup::create($size),
        '@limit' => ByteSizeMarkup::create($limit),
      ]));
    }
  }

  /**
   * Gets the configured provider and model.
   *
   * @return array{0: \Drupal\ai\Plugin\ProviderProxy, 1: string}
   *   The provider and the model ID.
   */
  public function provider(): array {
    $option = (string) $this->configFactory->get('captions_transcripts_ai.settings')->get('provider');
    if ($option === '') {
      $default = $this->providers->getDefaultProviderForOperationType('speech_to_text');
      $option = !empty($default['provider_id']) && !empty($default['model_id']) ? $default['provider_id'] . '__' . $default['model_id'] : '';
    }
    $provider = $option !== '' ? $this->providers->loadProviderFromSimpleOption($option) : NULL;
    $model = $this->providers->getModelNameFromSimpleOption($option);
    if (!$provider instanceof ProviderProxy || $model === '') {
      throw new DraftException(DraftException::NO_PROVIDER, new TranslatableMarkup('No speech-to-text provider is set up. Choose one in the AI caption drafting settings.'));
    }
    return [$provider, $model];
  }

  /**
   * Asks the provider for timed output, using only options it declares.
   *
   * @return array<string, mixed>
   *   The provider configuration.
   */
  protected function providerConfiguration(ProviderProxy $provider, string $model, string $langcode): array {
    $plugin = $provider->getPlugin();
    $configuration = $plugin->getDefaultConfigurationValues('speech_to_text', $model);
    $available = $plugin->getAvailableConfiguration('speech_to_text', $model);
    $formats = (array) ($available['response_format']['constraints']['options'] ?? []);
    foreach (['vtt', 'verbose_json', 'srt'] as $format) {
      if (in_array($format, $formats, TRUE)) {
        $configuration['response_format'] = $format;
        break;
      }
    }
    if (isset($available['language'])) {
      // Whisper-style APIs take ISO 639-1, the primary subtag.
      $configuration['language'] = LanguageTag::primary($langcode);
    }
    return $configuration;
  }

  /**
   * Gets the language of the captions.
   */
  protected function language(MediaInterface $media, ?string $langcode): string {
    $langcode = trim((string) $langcode);
    if ($langcode === '') {
      $langcode = $media->language()->getId();
    }
    if (in_array($langcode, [LanguageInterface::LANGCODE_NOT_SPECIFIED, LanguageInterface::LANGCODE_NOT_APPLICABLE], TRUE) || !LanguageTag::isWellFormed($langcode)) {
      $langcode = $this->languageManager->getDefaultLanguage()->getId();
    }
    return $langcode;
  }

  /**
   * Puts a note at the top of the draft saying how it was made.
   *
   * The note goes after the header: lines right under WEBVTT (such as
   * "Kind: captions") belong to it, and below a note they would be text
   * outside any cue. A timing line ends the header too.
   */
  protected function addNote(string $vtt, string $source): string {
    $vtt = str_replace(["\r\n", "\r"], "\n", $vtt);
    $note = 'NOTE' . "\n" . 'Draft made by speech recognition (' . str_replace('-->', '->', $source) . ') on '
      . gmdate('Y-m-d', $this->time->getRequestTime()) . '. Check it against the media before marking it reviewed.';
    $lines = explode("\n", $vtt);
    $header = [array_shift($lines)];
    while ($lines !== [] && $lines[0] !== '' && !str_contains($lines[0], '-->')) {
      $header[] = array_shift($lines);
    }
    return implode("\n", $header) . "\n\n" . $note . "\n\n" . ltrim(implode("\n", $lines), "\n");
  }

  /**
   * Saves the draft next to the field's other caption files.
   */
  protected function writeFile(MediaInterface $media, string $field_name, string $langcode, string $vtt): FileInterface {
    $settings = $media->get($field_name)->getFieldDefinition()->getSettings();
    $directory = trim((string) ($settings['file_directory'] ?? ''), '/');
    $directory = PlainTextOutput::renderFromHtml($this->token->replace($directory, ['media' => $media]));
    $destination = ($settings['uri_scheme'] ?? 'public') . '://' . $directory;
    $this->fileSystem->prepareDirectory($destination, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    $name = preg_replace('/[^a-z0-9-]+/i', '-', $media->id() . '-' . $langcode . '-draft') . '.vtt';
    $file = $this->fileRepository->writeData($vtt, rtrim($destination, '/') . '/' . $name, FileExists::Rename);
    $file->setMimeType('text/vtt');
    $file->save();
    return $file;
  }

}
