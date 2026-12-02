<?php

/**
 * @file
 * PHPStan configuration for the optional drupal/ai integration.
 *
 * The AI submodule and its tests extend drupal/ai classes. Where drupal/ai is
 * installed they are analysed like everything else. Where it is not (it has no
 * release for Drupal 12 yet), PHPStan can only report class.notFound for each
 * of them, so those paths are left out. Nothing is excluded when the package
 * is present, so a real mistake in that code still fails the check.
 */

declare(strict_types=1);

use Composer\InstalledVersions;

$installed = class_exists(InstalledVersions::class)
  && InstalledVersions::isInstalled('drupal/ai');

if ($installed) {
  return [];
}

return [
  'parameters' => [
    'excludePaths' => [
      'analyseAndScan' => [
        // Patterns, not paths: PHPStan resolves a path against the folder it
        // finds the config file in, which is not the analysed tree on CI.
        '*/modules/captions_transcripts_ai/*',
        '*/tests/modules/captions_transcripts_ai_test/*',
        '*/tests/src/*/Ai/*',
      ],
    ],
  ],
];
