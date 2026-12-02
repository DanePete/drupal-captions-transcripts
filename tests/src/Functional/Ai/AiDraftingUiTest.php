<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Functional\Ai;

use Drupal\captions_transcripts_ai\DraftRunner;
use Drupal\captions_transcripts_ai\Drush\Commands\CaptionsTranscriptsAiCommands;
use Drupal\captions_transcripts_ai\Form\SettingsForm;
use Drupal\captions_transcripts_ai\Hook\AiHooks;
use Drupal\captions_transcripts_ai\ReviewFormSection;
use Drupal\Tests\captions_transcripts\Functional\CaptionsBrowserTestBase;
use Drupal\Tests\captions_transcripts\Traits\AiDependencyTrait;
use Drush\TestTraits\DrushTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the AI drafting settings and the draft buttons on the review screen.
 */
#[CoversClass(SettingsForm::class)]
#[CoversClass(ReviewFormSection::class)]
#[CoversClass(CaptionsTranscriptsAiCommands::class)]
#[CoversClass(AiHooks::class)]
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class AiDraftingUiTest extends CaptionsBrowserTestBase {

  use AiDependencyTrait;
  use DrushTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['key', 'ai', 'captions_transcripts_ai', 'captions_transcripts_ai_test', 'help'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // Everything here needs drupal/ai, which has no release for Drupal 12
    // yet: skipped there, saying so, and run wherever it can be installed.
    if (($reason = static::aiUnavailable()) !== NULL) {
      $this->markTestSkipped($reason);
    }
    parent::setUp();
  }

  /**
   * The settings form is for administrators only, and saves.
   */
  public function testSettingsForm(): void {
    $this->drupalGet('admin/config/media/captions-transcripts-ai');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalLogin($this->drupalCreateUser(['administer site configuration']));
    $this->drupalGet('admin/config/media/captions-transcripts-ai');
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->drupalCreateUser([
      'administer captions transcripts ai',
      'access administration pages',
      'administer site configuration',
      'access help pages',
    ]));
    $this->drupalGet('admin/config/media');
    $this->assertSession()->linkExists('AI caption drafting');
    $this->drupalGet('admin/config/media/captions-transcripts-ai');
    $session = $this->assertSession();
    $session->optionExists('provider', 'captions_test__segments');
    $session->fieldExists('audio_fields[video]');

    $this->submitForm(['max_file_size' => 'lots'], 'Save configuration');
    $session->pageTextContains('Enter a size such as 25 MB.');

    $this->submitForm([
      'provider' => 'captions_test__segments',
      'max_file_size' => '10 MB',
      'max_line_length' => 32,
      'max_lines' => 1,
      'auto_draft' => TRUE,
    ], 'Save configuration');
    $session->pageTextContains('The configuration options have been saved.');
    $config = $this->config('captions_transcripts_ai.settings');
    $this->assertSame('captions_test__segments', $config->get('provider'));
    $this->assertSame('10 MB', $config->get('max_file_size'));
    $this->assertSame(32, $config->get('max_line_length'));
    $this->assertSame(1, $config->get('max_lines'));
    $this->assertTrue($config->get('auto_draft'));
    $this->assertSame([], $config->get('audio_fields'));

    $this->drupalGet('admin/help/captions_transcripts_ai');
    $session->pageTextContains('Drafts are added as tracks waiting for review');
  }

  /**
   * Reviewers with the permission draft now, or at the next cron run.
   */
  public function testDrafting(): void {
    $this->config('captions_transcripts_ai.settings')->set('provider', 'captions_test__vtt')->save();
    $media = $this->createCaptionedMedia($this->videoType, []);
    $review = 'media/' . $media->id() . '/captions';

    // Reviewers without the drafting permission do not see the buttons.
    $this->drupalLogin($this->drupalCreateUser([
      'view media',
      'update any media',
      'review caption tracks',
      'access content',
    ]));
    $this->drupalGet($review);
    $this->assertSession()->buttonNotExists('Draft now');

    $this->drupalLogin($this->drupalCreateUser([
      'view media',
      'update any media',
      'review caption tracks',
      'access content',
      'request ai caption drafts',
    ]));
    $this->drupalGet($review);
    $session = $this->assertSession();
    $session->fieldValueEquals('langcode', 'en');

    $this->submitForm(['langcode' => 'not a tag'], 'Draft now');
    $session->pageTextContains('not a tag is not a valid language tag.');

    $this->submitForm(['langcode' => 'en'], 'Draft now');
    // The batch runs and returns here.
    $this->checkForMetaRefresh();
    $session->pageTextContains('Draft captions were added as');
    $session->pageTextContains('Waiting for review: hidden from visitors');
    $session->pageTextContains('Last draft');
    $this->assertCount(1, $this->loadMedia($media->id())->get('field_captions'));

    $this->submitForm(['langcode' => 'fr'], 'Draft at the next cron run');
    $session->pageTextContains('A draft will be made at the next cron run.');
    $session->pageTextContains('Draft requested');
    $this->assertSame(1, \Drupal::queue(DraftRunner::QUEUE)->numberOfItems());

    // Pressing again neither queues nor pays for a second draft.
    $this->submitForm(['langcode' => 'fr'], 'Draft at the next cron run');
    $session->pageTextContains('A draft is already waiting for the next cron run.');
    $this->assertSame(1, \Drupal::queue(DraftRunner::QUEUE)->numberOfItems());
    $this->submitForm(['langcode' => 'en'], 'Draft now');
    $this->checkForMetaRefresh();
    $session->pageTextContains('A draft in this language is already waiting for review.');
    $this->assertCount(1, $this->loadMedia($media->id())->get('field_captions'));
  }

  /**
   * A failed draft says why on the review screen.
   */
  public function testFailureMessage(): void {
    $this->config('captions_transcripts_ai.settings')->set('provider', 'captions_test__plain')->save();
    $media = $this->createCaptionedMedia($this->videoType, []);
    $this->drupalLogin($this->drupalCreateUser([
      'view media',
      'update any media',
      'review caption tracks',
      'access content',
      'request ai caption drafts',
    ]));
    $this->drupalGet('media/' . $media->id() . '/captions');
    $this->submitForm([], 'Draft now');
    $this->checkForMetaRefresh();
    $session = $this->assertSession();
    $session->pageTextContains('The speech-to-text provider returned text without timing');
    $session->pageTextContains('The last draft');
    $this->assertTrue($this->loadMedia($media->id())->get('field_captions')->isEmpty());
  }

  /**
   * Drush drafts now or queues, and fails for what it cannot draft.
   */
  public function testDrush(): void {
    $this->config('captions_transcripts_ai.settings')->set('provider', 'captions_test__vtt')->save();
    $first = $this->createCaptionedMedia($this->videoType, []);
    $second = $this->createCaptionedMedia($this->videoType, []);

    $this->drush('captions-transcripts:ai-draft', [(string) $first->id()]);
    $this->assertStringContainsString('Media ' . $first->id() . ': Draft captions were added as', $this->getErrorOutput());
    $this->assertStringNotContainsString('<em', $this->getErrorOutput());
    $this->assertCount(1, $this->loadMedia($first->id())->get('field_captions'));

    $this->drush('ct-ai-draft', [(string) $second->id()], ['queue' => NULL, 'langcode' => 'fr']);
    $this->assertStringContainsString('Queued a draft for media ' . $second->id() . '.', $this->getErrorOutput());
    $this->assertSame(1, \Drupal::queue(DraftRunner::QUEUE)->numberOfItems());

    $this->drush('ct-ai-draft', ['999999'], [], NULL, NULL, 1);
    $this->assertStringContainsString('No media item 999999.', $this->getErrorOutput());

    $this->config('captions_transcripts_ai.settings')->set('provider', 'captions_test__plain')->save();
    $this->drush('ct-ai-draft', [(string) $second->id()], [], NULL, NULL, 1);
    $this->assertStringContainsString('returned text without timing', $this->getErrorOutput());
  }

  /**
   * The status report says when no provider can draft captions.
   */
  public function testStatusReport(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer site configuration']));
    $this->drupalGet('admin/reports/status');
    $session = $this->assertSession();
    $session->pageTextContains('No speech-to-text provider');
    $session->linkByHrefExists('admin/config/media/captions-transcripts-ai');

    $this->config('captions_transcripts_ai.settings')->set('provider', 'captions_test__vtt')->save();
    $this->drupalGet('admin/reports/status');
    $session->pageTextNotContains('No speech-to-text provider');
  }

}
