<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts_ai;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A caption draft that could not be made, with a message for editors.
 */
final class DraftException extends \RuntimeException {

  /**
   * The media type has no caption track field.
   */
  public const NO_CAPTION_FIELD = 'no_caption_field';

  /**
   * The media item has no local audio or video file.
   */
  public const NO_AUDIO = 'no_audio';

  /**
   * The file is larger than the provider accepts.
   */
  public const TOO_LARGE = 'too_large';

  /**
   * No speech-to-text provider is set up.
   */
  public const NO_PROVIDER = 'no_provider';

  /**
   * The provider is rate limiting or out of quota; worth retrying later.
   */
  public const PROVIDER_BUSY = 'provider_busy';

  /**
   * The provider call failed.
   */
  public const PROVIDER_FAILED = 'provider_failed';

  /**
   * The provider returned text without timing.
   */
  public const NO_TIMING = 'no_timing';

  /**
   * The provider's output did not make a valid WebVTT file.
   */
  public const INVALID_OUTPUT = 'invalid_output';

  /**
   * An unreviewed draft in this language is already waiting for review.
   */
  public const DRAFT_EXISTS = 'draft_exists';

  /**
   * Constructs a DraftException.
   *
   * @param string $reason
   *   One of the constants of this class.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $userMessage
   *   What went wrong, for the person who asked for the draft.
   * @param \Throwable|null $previous
   *   The provider's exception, if any.
   */
  public function __construct(
    public readonly string $reason,
    public readonly TranslatableMarkup $userMessage,
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct((string) $userMessage->getUntranslatedString(), 0, $previous);
  }

  /**
   * Whether trying again later might work.
   */
  public function isRetryable(): bool {
    return $this->reason === self::PROVIDER_BUSY;
  }

}
