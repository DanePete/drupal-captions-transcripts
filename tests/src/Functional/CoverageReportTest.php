<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Functional;

use Drupal\field\Entity\FieldStorageConfig;
use Drupal\captions_transcripts\Controller\CoverageReportController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the caption coverage report.
 */
#[CoversClass(CoverageReportController::class)]
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class CoverageReportTest extends CaptionsBrowserTestBase {

  /**
   * The report lists media by status, with counts and review links.
   */
  public function testReport(): void {
    $reviewed = $this->createVttFile(static::captionsVtt(), 'reviewed.vtt', 'private');
    $draft = $this->createVttFile(static::captionsVtt(), 'draft.vtt', 'private');
    $this->createCaptionedMedia($this->videoType, [static::track($reviewed)], ['name' => 'Acme complete']);
    $this->createCaptionedMedia($this->videoType, [static::track($draft, 'captions', 'fr', FALSE)], ['name' => 'Acme waiting']);
    $this->createCaptionedMedia($this->videoType, [], ['name' => 'Acme bare']);
    $this->createCaptionedMedia($this->videoType, [], ['name' => 'Acme hidden', 'status' => FALSE]);

    $this->drupalGet('admin/reports/captions');
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->drupalCreateUser(['access media overview', 'view media', 'access site reports']));
    $this->drupalGet('admin/reports');
    $this->assertSession()->linkExists('Caption coverage');
    $this->drupalGet('admin/reports/captions');
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    $session->linkExists('All (3)');
    $session->linkExists('No captions (1)');
    $session->linkExists('Waiting for review (1)');
    $session->linkExists('Reviewed captions (1)');
    $session->elementAttributeContains('css', 'nav[aria-label="Caption status"] a[aria-current="page"]', 'href', 'admin/reports/captions');
    $session->pageTextContains('Acme complete');
    $session->pageTextContains('English captions (reviewed)');
    // Without the review permission a draft's label stays private.
    $session->pageTextContains('1 track waiting for review');
    $session->pageTextNotContains('French captions');
    // Unpublished media are not listed for someone who cannot see them.
    $session->pageTextNotContains('Acme hidden');
    // No review link without the permission.
    $session->linkNotExists('Review captions');

    $this->clickLink('Waiting for review (1)');
    $session->pageTextContains('Acme waiting');
    $session->pageTextNotContains('Acme complete');
    $session->elementAttributeContains('css', 'nav[aria-label="Caption status"] a[aria-current="page"]', 'href', 'status=draft');

    $this->drupalLogin($this->drupalCreateUser([
      'access media overview',
      'view media',
      'administer media',
      'review caption tracks',
    ]));
    $this->drupalGet('admin/reports/captions', ['query' => ['status' => 'missing']]);
    $session->pageTextContains('Acme hidden');
    $session->pageTextContains('Acme bare');
    $session->linkExists('Review captions');
    // Reviewers see the draft's label.
    $this->drupalGet('admin/reports/captions', ['query' => ['status' => 'draft']]);
    $session->pageTextContains('French captions (waiting for review)');
    // An unknown status shows everything.
    $this->drupalGet('admin/reports/captions', ['query' => ['status' => 'bogus']]);
    $session->linkExists('All (4)');
    $session->pageTextContains('Acme complete');
  }

  /**
   * Media an access module hides keep their place but show nothing.
   */
  public function testRestrictedMedia(): void {
    \Drupal::service('module_installer')->install(['captions_transcripts_test']);
    $reviewed = $this->createVttFile(static::captionsVtt(), 'reviewed.vtt', 'private');
    $secret = $this->createCaptionedMedia($this->videoType, [static::track($reviewed)], ['name' => 'Northwind secret']);
    $this->createCaptionedMedia($this->videoType, [], ['name' => 'Acme open']);
    \Drupal::state()->set('captions_transcripts_test.deny_media', [$secret->id()]);

    $this->drupalLogin($this->drupalCreateUser(['access media overview', 'view media']));
    $this->drupalGet('admin/reports/captions');
    $session = $this->assertSession();
    $session->linkExists('All (2)');
    $session->pageTextContains('Acme open');
    $session->pageTextContains('Media item you cannot view');
    $session->pageTextNotContains('Northwind secret');
    $session->pageTextNotContains('English captions (reviewed)');
  }

  /**
   * Before any caption field exists, the report says how to start.
   */
  public function testNoFields(): void {
    $storage = FieldStorageConfig::loadByName('media', 'field_captions');
    $this->assertNotNull($storage);
    $storage->delete();
    $this->drupalLogin($this->drupalCreateUser(['access media overview']));
    $this->drupalGet('admin/reports/captions');
    $this->assertSession()->pageTextContains('No media type has a caption track field yet.');
  }

}
