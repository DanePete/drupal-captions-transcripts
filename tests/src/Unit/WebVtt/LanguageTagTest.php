<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Unit\WebVtt;

use Drupal\captions_transcripts\WebVtt\LanguageTag;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests BCP 47 well-formedness checks.
 */
#[CoversClass(LanguageTag::class)]
#[Group('captions_transcripts')]
final class LanguageTagTest extends TestCase {

  /**
   * Tags are checked against the RFC 5646 syntax.
   */
  #[DataProvider('tagProvider')]
  public function testWellFormed(string $tag, bool $expected): void {
    $this->assertSame($expected, LanguageTag::isWellFormed($tag));
  }

  /**
   * Provides language tags.
   *
   * @return array<string, array{string, bool}>
   *   Test cases.
   */
  public static function tagProvider(): array {
    return [
      'language' => ['en', TRUE],
      'three letters' => ['ase', TRUE],
      'region' => ['en-US', TRUE],
      'numeric region' => ['es-419', TRUE],
      'script' => ['zh-Hans', TRUE],
      'Drupal style' => ['pt-br', TRUE],
      'script and region' => ['sr-Latn-RS', TRUE],
      'variant' => ['de-CH-1901', TRUE],
      'extension' => ['en-a-bbb-x-a-ccc', TRUE],
      'private use' => ['x-acme', TRUE],
      'grandfathered' => ['i-klingon', TRUE],
      'extlang' => ['zh-yue-HK', TRUE],
      'empty' => ['', FALSE],
      'underscore' => ['en_US', FALSE],
      'too long primary' => ['abcdefghi', FALSE],
      'trailing hyphen' => ['en-', FALSE],
      'bad region' => ['en-USA1', FALSE],
      'space' => ['en US', FALSE],
      'markup' => ['en"><script>', FALSE],
    ];
  }

  /**
   * Writing direction comes from the script, else the language.
   */
  public function testDirection(): void {
    $right_to_left = ['ar', 'ar-EG', 'he', 'fa-IR', 'ur', 'yi', 'ckb', 'az-Arab', 'pa-Arab', 'dv'];
    // Languages written in the Arabic script that lack a script subtag.
    array_push($right_to_left, 'sdh', 'khw', 'azb', 'skr-PK', 'ydd');
    foreach ($right_to_left as $tag) {
      $this->assertSame('rtl', LanguageTag::direction($tag), $tag);
    }
    foreach (['en', 'fr-CA', 'zh-Hans', 'ku-Latn', 'ar-Latn', 'x-acme', 'es-419', 'sdh-Latn'] as $tag) {
      $this->assertSame('ltr', LanguageTag::direction($tag), $tag);
    }
  }

  /**
   * Primary subtags and comparison.
   */
  public function testHelpers(): void {
    $this->assertSame('pt', LanguageTag::primary('pt-BR'));
    $this->assertSame('en', LanguageTag::primary('EN'));
    $this->assertTrue(LanguageTag::same('en-US', ' en-us '));
    $this->assertFalse(LanguageTag::same('en', 'en-US'));
  }

}
