<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Drush\Commands;

use Drupal\captions_transcripts\CaptionCoverage;
use Drupal\captions_transcripts\CaptionFileLoader;
use Drupal\captions_transcripts\CaptionSetup;
use Drupal\captions_transcripts\ProblemFormatter;
use Drupal\captions_transcripts\WebVtt\ChapterRules;
use Drupal\captions_transcripts\WebVtt\ParseResult;
use Drupal\captions_transcripts\WebVtt\Problem;
use Drupal\captions_transcripts\WebVtt\WebVttParser;
use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\file\FileInterface;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;
use Symfony\Component\Filesystem\Path;

/**
 * Drush commands for checking caption files and caption coverage.
 */
final class CaptionsTranscriptsCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * The status of media on a type with no caption field.
   */
  private const UNCONFIGURED = 'unconfigured';

  public function __construct(
    protected CaptionFileLoader $loader,
    protected ProblemFormatter $problemFormatter,
    protected CaptionCoverage $coverage,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected CaptionSetup $setup,
  ) {
    parent::__construct();
  }

  /**
   * Checks a WebVTT file the way uploads are checked.
   *
   * @param string $file
   *   A path to a file, or the ID of a managed file.
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'captions-transcripts:validate', aliases: ['ct-validate'])]
  #[CLI\Argument(name: 'file', description: 'A path to a .vtt file, or the numeric ID of a managed file.')]
  #[CLI\Option(name: 'chapters', description: 'Also apply the rules for chapter tracks.')]
  #[CLI\Option(name: 'format', description: 'Output format: text or json.')]
  #[CLI\Usage(name: 'drush captions-transcripts:validate captions/intro.vtt', description: 'Check a file before uploading it.')]
  #[CLI\Usage(name: 'drush ct-validate 42 --format=json', description: 'Check managed file 42 and print the problems as JSON.')]
  public function validate(string $file, array $options = ['chapters' => FALSE, 'format' => 'text']): int {
    $result = $this->parseArgument($file);
    if ($result === NULL) {
      $this->logger()?->error(dt('No readable file or managed file ID: @file', ['@file' => $file]));
      return self::EXIT_FAILURE;
    }
    $problems = $result->problems;
    if (!empty($options['chapters'])) {
      $problems = [...$problems, ...ChapterRules::check($result)];
      usort($problems, static fn (Problem $a, Problem $b): int => $a->line <=> $b->line);
    }

    $rows = [];
    foreach ($problems as $problem) {
      $rows[] = [
        'line' => $problem->line,
        'severity' => $problem->severity()->value,
        'code' => $problem->code->value,
        'message' => PlainTextOutput::renderFromHtml((string) $this->problemFormatter->format($problem)),
      ];
    }
    $errors = count(array_filter($problems, static fn (Problem $problem): bool => $problem->isError()));
    if ($errors === 0 && $result->errorCount > 0) {
      $errors = $result->errorCount;
    }

    if (($options['format'] ?? 'text') === 'json') {
      $this->output()->writeln((string) json_encode([
        'valid' => $errors === 0,
        'cues' => count($result->cues),
        'errors' => $result->errorCount,
        'warnings' => $result->warningCount + count($problems) - count($result->problems),
        'problems' => $rows,
      ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
    else {
      foreach ($rows as $row) {
        $prefix = $row['severity'] === 'error' ? dt('Error') : dt('Warning');
        $this->output()->writeln($prefix . ': ' . $row['message']);
      }
      $this->output()->writeln(dt('Cues: @cues. Errors: @errors. Warnings: @warnings.', [
        '@cues' => count($result->cues),
        '@errors' => $result->errorCount,
        '@warnings' => $result->warningCount + count($problems) - count($result->problems),
      ]));
    }
    return $errors === 0 ? self::EXIT_SUCCESS : self::EXIT_FAILURE;
  }

  /**
   * Reports how many media have reviewed captions, drafts, or none.
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'captions-transcripts:report', aliases: ['ct-report'])]
  #[CLI\Option(name: 'fail-on', description: 'Comma-separated statuses that make the command fail when any media has them: missing, draft, unconfigured (media of a video, audio or remote video type with no caption field).')]
  #[CLI\Option(name: 'format', description: 'Output format: text or json.')]
  #[CLI\Usage(name: 'drush captions-transcripts:report --fail-on=missing,draft', description: 'Fail a deploy check while any media lacks reviewed captions.')]
  public function report(array $options = ['fail-on' => '', 'format' => 'text']): int {
    // A mistyped status would otherwise pass every deploy, so refuse it.
    $fail_on = array_filter(array_map('trim', explode(',', (string) ($options['fail-on'] ?? ''))));
    $known = [CaptionCoverage::MISSING, CaptionCoverage::DRAFT, self::UNCONFIGURED];
    $unknown = array_diff($fail_on, $known);
    if ($unknown !== []) {
      $this->logger()?->error(dt('Unknown status in --fail-on: @statuses. Use @known.', [
        '@statuses' => implode(', ', $unknown),
        '@known' => implode(', ', $known),
      ]));
      return self::EXIT_FAILURE;
    }
    // Drush runs as no particular user, so every media item is counted.
    $counts = $this->coverage->counts(FALSE);
    $counts[self::UNCONFIGURED] = $this->coverage->unconfiguredCount();
    $problems = $this->coverage->configurationProblems();
    if (($options['format'] ?? 'text') === 'json') {
      $this->output()->writeln((string) json_encode(['counts' => $counts, 'configuration' => $problems], JSON_PRETTY_PRINT));
    }
    else {
      $this->output()->writeln(dt('Reviewed captions: @count', ['@count' => $counts[CaptionCoverage::COMPLETE]]));
      $this->output()->writeln(dt('Waiting for review: @count', ['@count' => $counts[CaptionCoverage::DRAFT]]));
      $this->output()->writeln(dt('No captions: @count', ['@count' => $counts[CaptionCoverage::MISSING]]));
      $this->output()->writeln(dt('On a media type with no caption field: @count', ['@count' => $counts[self::UNCONFIGURED]]));
      foreach ($problems as $problem) {
        $this->output()->writeln(dt('Configuration: @type on media type @media_type @field', [
          '@type' => $problem['type'],
          '@media_type' => $problem['media_type'],
          '@field' => $problem['field'],
        ]));
      }
    }
    foreach ($fail_on as $status) {
      if (($counts[$status] ?? 0) > 0) {
        return self::EXIT_FAILURE;
      }
    }
    return self::EXIT_SUCCESS;
  }

  /**
   * Sets media types up for captions: field, upload, player and transcript.
   *
   * @param string $types
   *   Comma-separated media type IDs, or empty with --all.
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'captions-transcripts:setup', aliases: ['ct-setup'])]
  #[CLI\Argument(name: 'types', description: 'Comma-separated media type IDs.')]
  #[CLI\Option(name: 'all', description: 'Set up every video, audio and remote video media type.')]
  #[CLI\Usage(name: 'drush captions-transcripts:setup video,audio', description: 'Set up the video and audio media types.')]
  #[CLI\Usage(name: 'drush ct-setup --all', description: 'Set up every video, audio and remote video media type.')]
  public function setup(string $types = '', array $options = ['all' => FALSE]): int {
    $storage = $this->entityTypeManager->getStorage('media_type');
    $ids = !empty($options['all']) ? NULL : array_filter(array_map('trim', explode(',', $types)));
    if ($ids === []) {
      $this->logger()?->error(dt('Name the media types to set up, or use --all.'));
      return self::EXIT_FAILURE;
    }
    $failed = 0;
    foreach ($storage->loadMultiple($ids) as $id => $type) {
      if (!$this->setup->applies($type)) {
        if ($ids !== NULL) {
          $this->logger()?->error(dt('@type does not hold video or audio.', ['@type' => $id]));
          $failed++;
        }
        continue;
      }
      $done = array_map(static fn ($step): string => PlainTextOutput::renderFromHtml((string) $step), $this->setup->setUp($type));
      $this->logger()?->notice($done === []
        ? dt('@type was already set up.', ['@type' => $id])
        : dt('@type: @steps', ['@type' => $id, '@steps' => implode(' ', $done)]));
    }
    foreach ($ids ?? [] as $id) {
      if ($storage->load($id) === NULL) {
        $this->logger()?->error(dt('No media type @type.', ['@type' => $id]));
        $failed++;
      }
    }
    return $failed === 0 ? self::EXIT_SUCCESS : self::EXIT_FAILURE;
  }

  /**
   * Parses a path or a managed file ID.
   */
  protected function parseArgument(string $file): ?ParseResult {
    if (ctype_digit($file)) {
      $entity = $this->entityTypeManager->getStorage('file')->load($file);
      return $entity instanceof FileInterface ? $this->loader->parse($entity) : NULL;
    }
    // Drush works from the Drupal root; a relative path is the caller's.
    $file = Path::makeAbsolute($file, (string) $this->getConfig()->cwd());
    if (!is_file($file) || !is_readable($file)) {
      return NULL;
    }
    $data = file_get_contents($file, FALSE, NULL, 0, WebVttParser::DEFAULT_MAX_BYTES + 1);
    return $data === FALSE ? NULL : (new WebVttParser())->parse($data);
  }

}
