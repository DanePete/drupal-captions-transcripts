<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Plugin\Validation\Constraint;

use Drupal\captions_transcripts\CaptionFileLoader;
use Drupal\captions_transcripts\ProblemFormatter;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\file\FileInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validates the CaptionsTranscriptsWebVtt constraint.
 */
class WebVttFileConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  public function __construct(
    protected CaptionFileLoader $loader,
    protected ProblemFormatter $formatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(CaptionFileLoader::class),
      $container->get(ProblemFormatter::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    if (!$value instanceof FileInterface) {
      throw new UnexpectedTypeException($value, FileInterface::class);
    }
    if (!$constraint instanceof WebVttFileConstraint) {
      throw new UnexpectedTypeException($constraint, WebVttFileConstraint::class);
    }
    $result = $this->loader->parse($value);
    if ($result->isValid()) {
      return;
    }
    foreach ($this->formatter->formatResult($result, $constraint->maxMessages, TRUE) as $message) {
      // Hand over the source string and arguments, so the violation is
      // translated and escaped the usual way, and the formatted text never
      // becomes a translation source of its own.
      $this->context->buildViolation($message->getUntranslatedString(), $message->getArguments())->addViolation();
    }
  }

}
