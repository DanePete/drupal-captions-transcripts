<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Traits;

use Composer\InstalledVersions;
use Composer\Semver\Semver;
use Drupal\Component\Serialization\Yaml;

/**
 * Tells whether the AI submodule can be tested in this code base.
 *
 * The AI submodule needs drupal/ai, a require-dev dependency. On Drupal 11
 * it installs, so a code base without it is a broken environment and the
 * tests must fail there, not pass by skipping. No drupal/ai release supports
 * Drupal 12 at the time of writing: there the tests are skipped, saying so,
 * and they run again as soon as a release that supports the running core is
 * present.
 */
trait AiDependencyTrait {

  /**
   * Returns why the AI submodule cannot be tested here, or NULL when it can.
   *
   * Works before the test site is installed, so browser tests can call it
   * ahead of parent::setUp(); that is also why the info file is read with
   * the YAML component rather than through extension discovery.
   */
  protected static function aiUnavailable(): ?string {
    // A string, not an import: this file must load where drupal/ai is absent.
    if (!class_exists('Drupal\ai\AiProviderPluginManager')) {
      if ((int) \Drupal::VERSION < 12) {
        // Let the test fail on the missing module.
        return NULL;
      }
      return sprintf('drupal/ai is not in this code base: it has no release that installs on Drupal %s yet, and the AI submodule cannot be installed without it.', \Drupal::VERSION);
    }
    // Present is not the same as installable: drupal.org CI's next-major job
    // puts drupal/ai in place past its own core requirement, and Drupal
    // still refuses to install a module whose info file excludes this core.
    $path = InstalledVersions::isInstalled('drupal/ai') ? InstalledVersions::getInstallPath('drupal/ai') : NULL;
    $info_file = $path . '/ai.info.yml';
    $info = $path !== NULL && is_readable($info_file) ? Yaml::decode((string) file_get_contents($info_file)) : NULL;
    $requirement = is_array($info) ? (string) ($info['core_version_requirement'] ?? '') : '';
    return static::aiCoreMismatch($requirement, \Drupal::VERSION);
  }

  /**
   * Returns why a core requirement rules out a core version, or NULL.
   *
   * @param string $requirement
   *   The core_version_requirement of the drupal/ai release present, or an
   *   empty string when it states none.
   * @param string $core_version
   *   The running core version.
   */
  protected static function aiCoreMismatch(string $requirement, string $core_version): ?string {
    if ($requirement === '' || Semver::satisfies($core_version, $requirement)) {
      return NULL;
    }
    return sprintf('The drupal/ai release in this code base supports Drupal %s, not %s, so Drupal will not install it and the AI submodule cannot be tested here.', $requirement, $core_version);
  }

}
