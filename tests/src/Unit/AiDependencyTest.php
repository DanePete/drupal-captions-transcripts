<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Unit;

use Drupal\Tests\captions_transcripts\Traits\AiDependencyTrait;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests when the AI submodule's tests skip themselves.
 *
 * A wrong answer here would either fail every AI test on a core drupal/ai
 * does not support yet, or quietly skip them on one it does. Kept outside the
 * Ai directory because it needs nothing from drupal/ai, so it runs, and
 * PHPStan checks the trait, where that package is absent.
 */
#[CoversTrait(AiDependencyTrait::class)]
#[Group('captions_transcripts')]
final class AiDependencyTest extends TestCase {

  use AiDependencyTrait;

  /**
   * A drupal/ai release is testable only on a core its info file allows.
   */
  #[DataProvider('coreVersions')]
  public function testCoreRequirement(string $requirement, string $core_version, bool $testable): void {
    $reason = static::aiCoreMismatch($requirement, $core_version);
    if ($testable) {
      $this->assertNull($reason);
      return;
    }
    $this->assertNotNull($reason);
    // The reason names both sides, so a skipped test explains itself.
    $this->assertStringContainsString($requirement, $reason);
    $this->assertStringContainsString($core_version, $reason);
  }

  /**
   * Provides core requirements, core versions and whether they fit.
   *
   * @return array<string, array{string, string, bool}>
   *   Test cases.
   */
  public static function coreVersions(): array {
    return [
      'supported minor' => ['^10.5 || ^11.2', '11.4.2', TRUE],
      'previous minor' => ['^10.5 || ^11.2', '11.3.0', TRUE],
      'next major, beta' => ['^10.5 || ^11.2', '12.0.0-beta2', FALSE],
      'next major, development' => ['^10.5 || ^11.2', '12.1-dev', FALSE],
      'a release that supports it' => ['^11.2 || ^12', '12.1-dev', TRUE],
      'no requirement stated' => ['', '12.0.0', TRUE],
    ];
  }

}
