<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Kernel;

use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItem;
use Drupal\captions_transcripts\Plugin\Field\FieldType\CaptionTrackItemList;
use Drupal\captions_transcripts\Plugin\Validation\Constraint\CaptionTrackConstraintValidator;
use Drupal\captions_transcripts\Plugin\Validation\Constraint\CaptionTrackListConstraintValidator;
use Drupal\captions_transcripts\Plugin\Validation\Constraint\WebVttFileConstraintValidator;
use Drupal\file\Entity\File;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\media\Entity\Media;
use Drupal\media\MediaInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the caption track field: storage, settings and validation.
 */
#[CoversClass(CaptionTrackItem::class)]
#[CoversClass(CaptionTrackItemList::class)]
#[CoversClass(CaptionTrackConstraintValidator::class)]
#[CoversClass(CaptionTrackListConstraintValidator::class)]
#[CoversClass(WebVttFileConstraintValidator::class)]
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class CaptionTrackFieldTest extends CaptionsKernelTestBase {

  /**
   * Gets "path: message" for each violation of a media item.
   *
   * @return list<string>
   *   The violations.
   */
  private function violations(MediaInterface $media): array {
    $messages = [];
    foreach ($media->validate() as $violation) {
      $messages[] = $violation->getPropertyPath() . ': ' . html_entity_decode(strip_tags((string) $violation->getMessage()));
    }
    return $messages;
  }

  /**
   * Builds an unsaved media item with tracks.
   *
   * @param list<array<string, mixed>> $tracks
   *   Track values.
   */
  private function media(array $tracks): MediaInterface {
    return Media::create($this->mediaValues($this->videoType, $tracks));
  }

  /**
   * A valid track saves, loads and keeps every property.
   */
  public function testStorage(): void {
    $file = $this->createVttFile(static::captionsVtt());
    $media = $this->createCaptionedMedia($this->videoType, [
      static::track($file, 'subtitles', ' fr-CA ', TRUE, '  Français ', TRUE),
    ]);
    $media = $this->loadMedia($media->id());
    $items = $media->get('field_captions');
    $this->assertInstanceOf(CaptionTrackItemList::class, $items);
    $item = $items->first();
    $this->assertInstanceOf(CaptionTrackItem::class, $item);
    $this->assertSame((string) $file->id(), (string) $item->target_id);
    $this->assertSame('subtitles', $item->get('kind')->getValue());
    // Trimmed on save.
    $this->assertSame('fr-CA', $item->get('srclang')->getValue());
    $this->assertSame('Français', $item->get('label')->getValue());
    $this->assertTrue((bool) $item->get('is_default')->getValue());
    $this->assertTrue($item->isReviewed());
    // The file is in use, so it is permanent.
    $reloaded = File::load($file->id());
    $this->assertNotNull($reloaded);
    $this->assertTrue($reloaded->isPermanent());
  }

  /**
   * The field's defaults: WebVTT only, every kind, reviewed for reviewers.
   */
  public function testSettings(): void {
    $field = $this->captionFieldConfig();
    $this->assertSame('vtt', $field->getSetting('file_extensions'));
    $this->assertSame('2 MB', $field->getSetting('max_filesize'));
    $this->assertSame(['captions', 'subtitles', 'descriptions', 'chapters'], $field->getSetting('kinds'));
    $this->assertSame('captions', $field->getSetting('default_kind'));
    $this->assertTrue($field->getSetting('reviewed_default'));
    $this->assertArrayNotHasKey('description_field', $field->getSettings());

    // Upload validators always restrict to WebVTT, whatever the setting says.
    $field->setSetting('file_extensions', 'txt html');
    $field->save();
    $item = $this->media([])->get('field_captions')->appendItem();
    $this->assertInstanceOf(CaptionTrackItem::class, $item);
    $validators = $item->getUploadValidators();
    $this->assertSame(['extensions' => 'vtt'], $validators['FileExtension']);
    $this->assertArrayHasKey('CaptionsTranscriptsWebVtt', $validators);
    $this->assertSame(2 * 1024 * 1024, $validators['FileSizeLimit']['fileLimit']);

    // Storage prefers private files when the site has them.
    $storage = FieldStorageConfig::loadByName('media', 'field_captions');
    $this->assertInstanceOf(FieldStorageConfig::class, $storage);
    $this->assertSame('public', $storage->getSetting('uri_scheme'));
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    \Drupal::service('kernel')->rebuildContainer();
    $this->assertSame('private', CaptionTrackItem::defaultStorageSettings()['uri_scheme']);
  }

  /**
   * Upload validation rejects broken files with line numbers.
   */
  public function testFileValidation(): void {
    $this->setUpReviewer();
    $good = $this->createVttFile(static::captionsVtt());
    $this->assertSame([], $this->violations($this->media([static::track($good)])));

    $bad = $this->createVttFile("WEBVTT\n\n00:00:01,000 --> 00:00:02,000\nComma\n\nStray words\n", 'bad.vtt');
    $messages = $this->violations($this->media([static::track($bad)]));
    // Whole-file problems first, then by line.
    $this->assertCount(3, $messages);
    $this->assertStringContainsString('The file has no cues.', $messages[0]);
    $this->assertStringContainsString('Line 3: 00:00:01,000 --> 00:00:02,000 uses a comma before the milliseconds', $messages[1]);
    $this->assertStringContainsString('Line 6: Stray words is not part of any cue', $messages[2]);

    $srt = $this->createVttFile("1\n00:00:01,000 --> 00:00:02,000\nHi\n", 'srt.vtt');
    $messages = $this->violations($this->media([static::track($srt)]));
    $this->assertStringContainsString('This looks like a SubRip (.srt) file', $messages[0]);

    // Warnings alone do not block saving.
    $warnings = $this->createVttFile("WEBVTT\nKind: captions\n\n00:00.000 --> 00:01.000\n<font>Old style</font>\n", 'warn.vtt');
    $this->assertSame([], $this->violations($this->media([static::track($warnings)])));
  }

  /**
   * Kind, language and label are checked per track.
   */
  public function testTrackValidation(): void {
    $this->setUpReviewer();
    $file = $this->createVttFile(static::captionsVtt());
    $field = $this->captionFieldConfig();
    $field->setSetting('kinds', ['captions', 'subtitles']);
    $field->save();

    $media = $this->media([
      ['srclang' => ''] + static::track($file),
      ['srclang' => 'en_US'] + static::track($file, 'subtitles'),
      static::track($file, 'chapters'),
      ['label' => str_repeat('x', 256)] + static::track($file, 'captions', 'fr'),
    ]);
    $this->assertSame([
      'field_captions.0.srclang: Enter the language of the track, such as en or fr-CA.',
      'field_captions.1.srclang: en_US is not a valid language tag. Use a BCP 47 tag such as en, en-US or es-419.',
      'field_captions.2.kind: The kind chapters is not allowed for this field.',
      'field_captions.3.label: The label may be at most 255 characters.',
    ], $this->violations($media));
  }

  /**
   * HTML's rules across tracks: one default per group, no two the same.
   */
  public function testListValidation(): void {
    $this->setUpReviewer();
    $file = $this->createVttFile(static::captionsVtt());
    $media = $this->media([
      static::track($file, 'captions', 'en', TRUE, '', TRUE),
      // Subtitles share the default group with captions.
      static::track($file, 'subtitles', 'fr', TRUE, '', TRUE),
      // A default in another group is fine.
      static::track($file, 'chapters', 'en', TRUE, '', TRUE),
      // Same kind, language and label as the first, compared without case.
      static::track($file, 'captions', 'EN', TRUE, ''),
      // A different label makes it distinguishable.
      static::track($file, 'captions', 'en', TRUE, 'English, simplified'),
    ]);
    $this->assertSame([
      'field_captions.1.is_default: Only one captions or subtitles track can be the default.',
      'field_captions.3.label: Two captions tracks in EN have the same label. Give each a different label so viewers can tell them apart.',
    ], $this->violations($media));
  }

  /**
   * Only reviewers can mark tracks reviewed, through any save path.
   */
  public function testReviewPermission(): void {
    $file = $this->createVttFile(static::captionsVtt());
    $second = $this->createVttFile(static::captionsVtt(), 'second.vtt');
    $editor = $this->createUser(['access content', 'update any media', 'view media']);
    $reviewer = $this->createUser(['access content', 'update any media', 'view media', 'review caption tracks']);

    // An editor cannot add a reviewed track.
    $this->setCurrentUser($editor);
    $media = $this->media([static::track($file, reviewed: TRUE)]);
    $this->assertSame(['field_captions.0.reviewed: You do not have permission to mark caption tracks as reviewed.'], $this->violations($media));
    // But can add one for review.
    $media = $this->media([static::track($file, reviewed: FALSE)]);
    $this->assertSame([], $this->violations($media));
    $media->save();

    // A reviewer approves it.
    $this->setCurrentUser($reviewer);
    $media = $this->loadMedia($media->id());
    $this->firstTrack($media)->set('reviewed', TRUE);
    $this->assertSame([], $this->violations($media));
    $media->save();

    // The editor can still change other things and add a draft, and the
    // reviewed track stays reviewed.
    $this->setCurrentUser($editor);
    $media = $this->loadMedia($media->id());
    $media->setName('Acme rocket tour, updated');
    $media->get('field_captions')->appendItem(static::track($second, 'captions', 'fr', FALSE));
    $this->assertSame([], $this->violations($media));
    // Swapping the reviewed track's file is a new, unreviewed upload.
    $this->firstTrack($media)->set('target_id', $second->id());
    $this->assertSame(['field_captions.0.reviewed: You do not have permission to mark caption tracks as reviewed.'], $this->violations($media));
  }

  /**
   * A reviewed track's kind and language were reviewed with its file.
   *
   * Spanish subtitles relabeled as English, or captions turned into
   * descriptions or chapters, are not what the reviewer approved: they reach
   * other visitors, other transcripts and other parts of the page.
   */
  public function testReviewedTrackKeepsItsKindAndLanguage(): void {
    $file = $this->createVttFile(static::captionsVtt());
    $editor = $this->createUser(['access content', 'update any media', 'view media']);
    $this->setUpReviewer();
    $media = $this->media([static::track($file, 'captions', 'en', TRUE, 'English')]);
    $media->save();

    $this->setCurrentUser($editor);
    $violation = 'field_captions.0.reviewed: You do not have permission to mark caption tracks as reviewed.';
    foreach (['srclang' => 'es', 'kind' => 'descriptions'] as $property => $value) {
      $media = $this->loadMedia($media->id());
      $this->firstTrack($media)->set($property, $value);
      $this->assertSame([$violation], $this->violations($media), $property);
      // Unreviewed, the change is the editor's to make.
      $this->firstTrack($media)->set('reviewed', FALSE);
      $this->assertSame([], $this->violations($media), $property);
    }

    // The label, the default flag and the language tag's case are not part
    // of what was reviewed.
    $media = $this->loadMedia($media->id());
    $this->firstTrack($media)->set('label', 'English (US)');
    $this->firstTrack($media)->set('is_default', TRUE);
    $this->firstTrack($media)->set('srclang', 'EN');
    $this->assertSame([], $this->violations($media));
  }

  /**
   * Sample values are valid tracks, for devel generate and tests.
   */
  public function testSampleValue(): void {
    $this->setUpReviewer();
    $media = $this->media([]);
    $media->get('field_captions')->generateSampleItems(2);
    $this->assertSame([], $this->violations($media));
    $this->assertFalse($this->firstTrack($media)->isReviewed());
  }

  /**
   * Makes the current user a reviewer, so permission checks pass.
   */
  private function setUpReviewer(): void {
    $this->setCurrentUser($this->createUser([
      'access content',
      'review caption tracks',
      'update any media',
      'view media',
    ]));
  }

}
