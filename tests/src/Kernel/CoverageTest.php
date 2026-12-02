<?php

declare(strict_types=1);

namespace Drupal\Tests\captions_transcripts\Kernel;

use Drupal\captions_transcripts\CaptionCoverage;
use Drupal\captions_transcripts\Hook\QueryHooks;
use Drupal\captions_transcripts\Hook\RequirementsHooks;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\media\Entity\Media;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests caption coverage counts, queries and status report entries.
 */
#[CoversClass(CaptionCoverage::class)]
#[CoversClass(QueryHooks::class)]
#[CoversClass(RequirementsHooks::class)]
#[Group('captions_transcripts')]
#[RunTestsInSeparateProcesses]
final class CoverageTest extends CaptionsKernelTestBase {

  /**
   * Media are sorted into reviewed, waiting and missing, in SQL and in PHP.
   */
  public function testStatuses(): void {
    $this->setCurrentUser($this->createUser(['view media', 'access content']));
    $audio_type = $this->createMediaType('audio_file', ['id' => 'audio', 'label' => 'Audio']);
    // A second field storage, to check the status spans fields.
    $this->createCaptionField('audio', 'field_audio_captions');

    $reviewed = $this->createVttFile(static::captionsVtt(), 'reviewed.vtt');
    $draft = $this->createVttFile(static::captionsVtt(), 'draft.vtt');
    $chapters = $this->createVttFile(static::chaptersVtt(), 'chapters.vtt');

    $complete = $this->createCaptionedMedia($this->videoType, [
      static::track($reviewed),
      static::track($draft, 'captions', 'fr', FALSE),
    ]);
    $waiting = $this->createCaptionedMedia($this->videoType, [static::track($draft, reviewed: FALSE)]);
    // Reviewed chapters alone are not captions.
    $chapters_only = $this->createCaptionedMedia($this->videoType, [static::track($chapters, 'chapters')]);
    $missing = $this->createCaptionedMedia($this->videoType, []);
    $audio = $this->createCaptionedMedia($audio_type, [], ['field_audio_captions' => [static::track($reviewed, 'subtitles')]]);
    $audio_missing = $this->createCaptionedMedia($audio_type, []);

    $coverage = \Drupal::service(CaptionCoverage::class);
    $this->assertSame(['audio' => ['field_audio_captions'], 'video' => ['field_captions']], $coverage->captionFieldsByType());
    $this->assertSame(CaptionCoverage::COMPLETE, $coverage->status($complete));
    $this->assertSame(CaptionCoverage::DRAFT, $coverage->status($waiting));
    $this->assertSame(CaptionCoverage::DRAFT, $coverage->status($chapters_only));
    $this->assertSame(CaptionCoverage::MISSING, $coverage->status($missing));
    $this->assertSame(CaptionCoverage::COMPLETE, $coverage->status($audio));

    $ids = function (?string $status, array $types = []) use ($coverage): array {
      $query = $coverage->query($status, array_values(array_map('strval', $types)));
      $this->assertNotNull($query);
      $result = $query->execute();
      $this->assertIsArray($result);
      return array_map('intval', array_values($result));
    };
    $this->assertEqualsCanonicalizing([(int) $complete->id(), (int) $audio->id()], $ids(CaptionCoverage::COMPLETE));
    $this->assertEqualsCanonicalizing([(int) $waiting->id(), (int) $chapters_only->id()], $ids(CaptionCoverage::DRAFT));
    $this->assertEqualsCanonicalizing([(int) $missing->id(), (int) $audio_missing->id()], $ids(CaptionCoverage::MISSING));
    $this->assertCount(6, $ids(NULL));
    $this->assertSame([CaptionCoverage::COMPLETE => 2, CaptionCoverage::DRAFT => 2, CaptionCoverage::MISSING => 2], $coverage->counts());

    // Limiting to a type.
    $this->assertSame([(int) $audio_missing->id()], $ids(CaptionCoverage::MISSING, ['audio']));
    $this->assertNull($coverage->query(NULL, ['image']));
  }

  /**
   * Media on a type with no caption field are counted, not forgotten.
   *
   * A deploy gate on "missing" alone would pass a site whose video type was
   * never set up.
   */
  public function testUnconfiguredMedia(): void {
    $coverage = \Drupal::service(CaptionCoverage::class);
    $this->assertSame(0, $coverage->unconfiguredCount());
    $type = $this->createMediaType('audio_file', ['id' => 'podcast', 'label' => 'Podcast']);
    $values = $this->mediaValues($type, []);
    unset($values['field_captions']);
    Media::create($values)->save();
    Media::create($values)->save();
    $this->assertSame(2, $coverage->unconfiguredCount());
    // The video type with its field still counts as configured.
    $this->createCaptionedMedia($this->videoType, []);
    $this->assertSame(2, $coverage->unconfiguredCount());
  }

  /**
   * Unpublished media are only counted for those who may see them.
   */
  public function testAccess(): void {
    $this->createCaptionedMedia($this->videoType, [], ['status' => FALSE]);
    $coverage = \Drupal::service(CaptionCoverage::class);
    $this->setCurrentUser($this->createUser(['view media']));
    $this->assertSame(0, $coverage->counts()[CaptionCoverage::MISSING]);
    $this->setCurrentUser($this->createUser(['view media', 'view own unpublished media']));
    $this->assertSame(0, $coverage->counts()[CaptionCoverage::MISSING]);
    $this->setCurrentUser($this->createUser(['administer media']));
    $this->assertSame(1, $coverage->counts()[CaptionCoverage::MISSING]);
    // Owners see their own unpublished media.
    $owner = $this->createUser(['view own unpublished media']);
    $this->createCaptionedMedia($this->videoType, [], ['status' => FALSE, 'uid' => $owner->id()]);
    $this->setCurrentUser($owner);
    $this->assertSame(1, $coverage->counts()[CaptionCoverage::MISSING]);
    // Without any view permission, nothing.
    $this->setCurrentUser($this->createUser([]));
    $this->assertSame([CaptionCoverage::COMPLETE => 0, CaptionCoverage::DRAFT => 0, CaptionCoverage::MISSING => 0], $coverage->counts());
  }

  /**
   * Misconfiguration shows on the status report.
   */
  public function testRequirements(): void {
    $this->setCurrentUser($this->createUser(['administer media']));
    $this->createMediaType('audio_file', ['id' => 'podcast', 'label' => 'Podcast']);
    $this->createMediaType('oembed:video', ['id' => 'remote', 'label' => 'Remote video']);
    $this->createMediaType('image', ['id' => 'picture', 'label' => 'Picture']);

    $hooks = \Drupal::service(RequirementsHooks::class);
    $requirements = $hooks->runtime();
    $this->assertSame(RequirementSeverity::Warning, $requirements['captions_transcripts_fields']['severity']);
    $fields = $this->renderDescription($requirements['captions_transcripts_fields']['description']);
    $this->assertStringContainsString('Set up captions for Podcast', $fields);
    $this->assertStringContainsString('/admin/structure/media/manage/podcast/captions', $fields);
    $this->assertStringNotContainsString('Picture', $fields);
    $this->assertSame(RequirementSeverity::Info, $requirements['captions_transcripts_remote']['severity']);
    $this->assertStringContainsString('Remote video', $this->renderDescription($requirements['captions_transcripts_remote']['description']));
    // The test field stores drafts in public files.
    $this->assertSame(RequirementSeverity::Warning, $requirements['captions_transcripts_storage']['severity']);
    $this->assertStringContainsString('field_captions', (string) $requirements['captions_transcripts_storage']['description']);
    // The video display still uses core's player.
    $this->assertStringContainsString('Video', (string) $requirements['captions_transcripts_display']['description']);
    $this->assertArrayHasKey('captions_transcripts_coverage', $requirements);

    // Configured properly, those warnings go.
    \Drupal::service('entity_display.repository')->getViewDisplay('media', 'video')
      ->setComponent('field_media_video_file', [
        'type' => 'captions_transcripts_video',
        'settings' => ['caption_field' => 'field_captions'],
      ])
      ->save();
    $requirements = $hooks->runtime();
    $this->assertArrayNotHasKey('captions_transcripts_display', $requirements);
    $this->assertSame(RequirementSeverity::OK, $requirements['captions_transcripts_coverage']['severity']);
  }

  /**
   * Renders a requirement description, which may be a render array.
   */
  private function renderDescription(mixed $description): string {
    if (is_array($description)) {
      return (string) \Drupal::service('renderer')->renderInIsolation($description);
    }
    return (string) $description;
  }

}
