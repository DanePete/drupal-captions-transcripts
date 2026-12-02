<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts_ai_test\Plugin\AiProvider;

use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\Exception\AiRateLimitException;
use Drupal\ai\Exception\AiResponseErrorException;
use Drupal\ai\OperationType\SpeechToText\SpeechToTextInput;
use Drupal\ai\OperationType\SpeechToText\SpeechToTextInterface;
use Drupal\ai\OperationType\SpeechToText\SpeechToTextOutput;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A fake speech-to-text provider with one model per kind of response.
 *
 * - vtt: returns WebVTT when asked for it.
 * - segments: offers no WebVTT, so it is asked for verbose JSON and returns
 *   timed segments with word timings.
 * - srt: offers only SRT.
 * - plain: offers no response format and returns untimed text.
 * - broken: returns WebVTT that is not valid.
 * - huge: refuses the upload as a provider would with HTTP 413.
 * - busy: is rate limited.
 * - leaky: fails with an error that echoes part of an API key.
 *
 * Every call is recorded in state for the tests to inspect.
 */
#[AiProvider(
  id: 'captions_test',
  label: new TranslatableMarkup('Captions test provider'),
)]
final class CaptionsTestProvider extends AiProviderClientBase implements SpeechToTextInterface {

  /**
   * The state key calls are recorded under.
   */
  public const STATE_KEY = 'captions_transcripts_ai_test.calls';

  /**
   * Where calls are recorded.
   */
  protected StateInterface $state;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->state = $container->get('state');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getConfig(): ImmutableConfig {
    // No settings of its own; any existing config object will do.
    return $this->configFactory->get('system.site');
  }

  /**
   * {@inheritdoc}
   *
   * @param string $model_id
   *   The model.
   * @param array<string, array<string, mixed>> $generalConfig
   *   The settings from the API definition.
   *
   * @return array<string, array<string, mixed>>
   *   The settings each model offers.
   */
  public function getModelSettings(string $model_id, array $generalConfig = []): array {
    $formats = match ($model_id) {
      'segments' => ['json', 'text', 'verbose_json'],
      'srt' => ['json', 'text', 'srt'],
      'plain' => NULL,
      default => $generalConfig['response_format']['constraints']['options'] ?? [],
    };
    if ($formats === NULL) {
      unset($generalConfig['response_format']);
    }
    else {
      $generalConfig['response_format']['constraints']['options'] = $formats;
    }
    return $generalConfig;
  }

  /**
   * {@inheritdoc}
   *
   * @param string|null $operation_type
   *   The operation type.
   * @param list<mixed> $capabilities
   *   The capabilities.
   *
   * @return array<string, string>
   *   Model labels keyed by model ID.
   */
  public function getConfiguredModels(?string $operation_type = NULL, array $capabilities = []): array {
    return [
      'vtt' => 'WebVTT',
      'segments' => 'Segments',
      'srt' => 'SRT',
      'plain' => 'Plain text',
      'broken' => 'Broken',
      'huge' => 'Refuses large files',
      'busy' => 'Rate limited',
      'leaky' => 'Echoes a key in its error',
    ];
  }

  /**
   * {@inheritdoc}
   *
   * @param string|null $operation_type
   *   The operation type.
   * @param list<mixed> $capabilities
   *   The capabilities.
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    return $operation_type === NULL || $operation_type === 'speech_to_text';
  }

  /**
   * {@inheritdoc}
   *
   * @return list<string>
   *   The operation types.
   */
  public function getSupportedOperationTypes(): array {
    return ['speech_to_text'];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
  }

  /**
   * Records the call and answers according to the model.
   *
   * @param string|\Drupal\ai\OperationType\SpeechToText\SpeechToTextInput $input
   *   The audio.
   * @param string $model_id
   *   The model.
   * @param list<string> $tags
   *   Request tags.
   */
  public function speechToText(string|SpeechToTextInput $input, string $model_id, array $tags = []): SpeechToTextOutput {
    $file = $input instanceof SpeechToTextInput ? $input->getFile() : NULL;
    $state = $this->state;
    $calls = $state->get(self::STATE_KEY, []);
    $calls[] = [
      'model' => $model_id,
      'configuration' => $this->configuration,
      'bytes' => $file !== NULL ? strlen($file->getBinary()) : 0,
      'mime' => $file?->getMimeType(),
      'filename' => $file?->getFilename(),
      'tags' => $tags,
    ];
    $state->set(self::STATE_KEY, $calls);

    $format = $this->configuration['response_format'] ?? 'json';
    return match ($model_id) {
      'vtt' => $format === 'vtt'
        ? new SpeechToTextOutput("WEBVTT\n\n00:00:00.000 --> 00:00:01.500\nWelcome to the Acme tour.\n", "WEBVTT\n\n00:00:00.000 --> 00:00:01.500\nWelcome to the Acme tour.\n", [])
        : new SpeechToTextOutput('Welcome to the Acme tour.', ['text' => 'Welcome to the Acme tour.'], []),
      'segments' => new SpeechToTextOutput('Welcome to the Acme tour. Rockets & more.', [
        'text' => 'Welcome to the Acme tour. Rockets & more.',
        'segments' => [
          ['id' => 0, 'start' => 0.0, 'end' => 1.5, 'text' => ' Welcome to the Acme tour.'],
          ['id' => 1, 'start' => 1.5, 'end' => 3.0, 'text' => ' Rockets & <more>.'],
        ],
      ], []),
      'srt' => new SpeechToTextOutput("1\n00:00:00,000 --> 00:00:01,500\nWelcome to the <i>Acme</i> tour.\n", "1\n00:00:00,000 --> 00:00:01,500\nWelcome to the <i>Acme</i> tour.\n", []),
      'plain' => new SpeechToTextOutput('Welcome to the Acme tour.', ['text' => 'Welcome to the Acme tour.'], []),
      'broken' => new SpeechToTextOutput("WEBVTT\n\n00:00:02.000 --> 00:00:01.000\nBackwards.\n", [], []),
      'huge' => throw new AiResponseErrorException('HTTP 413: Maximum content size limit exceeded.'),
      'busy' => throw new AiRateLimitException('Too many requests.'),
      'leaky' => throw new AiResponseErrorException('Incorrect API key provided: sk-acme1234567890abcdef.'),
      default => new SpeechToTextOutput('', [], []),
    };
  }

}
