<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Kernel;

use Drupal\Component\Utility\Html;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\MediaTypeInterface;
use Drupal\Tests\captions_transcripts\Traits\CaptionsTestTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Sets up media with a caption field for kernel tests.
 */
abstract class CaptionsKernelTestBase extends KernelTestBase {

  use CaptionsTestTrait;
  use MediaTypeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'captions_transcripts',
    'field',
    'file',
    'image',
    'media',
    'system',
    'user',
  ];

  /**
   * A video media type with a caption field.
   */
  protected MediaTypeInterface $videoType;

  /**
   * Runs an XPath query on the content set with setRawContent().
   *
   * @return list<\SimpleXMLElement>
   *   The matching elements.
   */
  protected function nodes(string $xpath): array {
    // Core's own xpath() is deprecated on 11.5 and its replacement does not
    // exist on 11.3 or 11.4, so parse the raw content here.
    $element = simplexml_import_dom(Html::load($this->getRawContent()));
    $this->assertInstanceOf(\SimpleXMLElement::class, $element);
    $nodes = $element->xpath($xpath);
    $this->assertIsArray($nodes);
    return array_values($nodes);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['field', 'system', 'image', 'file', 'media']);
    // User 1 is the super user; tests use other accounts.
    $this->createUser();

    $this->videoType = $this->createMediaType('video_file', ['id' => 'video', 'label' => 'Video']);
    $this->createCaptionField('video');
  }

}
