<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\FunctionalJavascript\Ai;

use Drupal\captions_transcripts_ai\DraftRunner;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\media\MediaTypeInterface;
use Drupal\Tests\captions_transcripts\Traits\AiDependencyTrait;
use Drupal\Tests\captions_transcripts\Traits\CaptionsTestTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Drives the AI drafting forms at a person's pace: type, then press at once.
 */
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class AiFormsAtPersonPaceTest extends WebDriverTestBase {

  use AiDependencyTrait;
  use CaptionsTestTrait;
  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'key',
    'ai',
    'captions_transcripts',
    'captions_transcripts_ai',
    'captions_transcripts_ai_test',
    'media',
    'file',
    'field',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The video media type.
   */
  protected MediaTypeInterface $videoType;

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
    $this->videoType = $this->createMediaType('video_file', ['id' => 'video', 'label' => 'Video']);
    $this->createCaptionField('video', 'field_captions', 'private');
  }

  /**
   * The settings form saves the value typed last.
   */
  public function testSettingsForm(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'administer captions transcripts ai',
      'access administration pages',
    ]));
    $this->drupalGet('admin/config/media/captions-transcripts-ai');
    $page = $this->getSession()->getPage();
    $session = $this->assertSession();

    $page->fillField('max_file_size', 'lots');
    $page->pressButton('Save configuration');
    $this->assertTrue($session->waitForText('Enter a size such as 25 MB.'));

    $page->selectFieldOption('provider', 'captions_test__segments');
    $page->fillField('max_file_size', '12 MB');
    $page->fillField('max_lines', '1');
    $page->pressButton('Save configuration');
    $this->assertTrue($session->waitForText('The configuration options have been saved.'));
    // The browser saved it in another process; forget what this one cached.
    $this->refreshVariables();
    $config = $this->config('captions_transcripts_ai.settings');
    $this->assertSame('captions_test__segments', $config->get('provider'));
    $this->assertSame('12 MB', $config->get('max_file_size'));
    $this->assertSame(1, $config->get('max_lines'));
  }

  /**
   * Typing a language and pressing a draft button at once uses that language.
   */
  public function testDraftLater(): void {
    $this->config('captions_transcripts_ai.settings')->set('provider', 'captions_test__vtt')->save();
    $media = $this->createCaptionedMedia($this->videoType, []);
    $this->drupalLogin($this->drupalCreateUser([
      'view media',
      'update any media',
      'review caption tracks',
      'access content',
      'request ai caption drafts',
    ]));
    $this->drupalGet('media/' . $media->id() . '/captions');
    $page = $this->getSession()->getPage();
    $session = $this->assertSession();

    $page->fillField('langcode', 'fr');
    $page->pressButton('Draft at the next cron run');
    $this->assertTrue($session->waitForText('A draft will be made at the next cron run.'));
    $item = \Drupal::queue(DraftRunner::QUEUE)->claimItem();
    $this->assertInstanceOf(\stdClass::class, $item);
    $this->assertSame('fr', $item->data['langcode']);
  }

}
