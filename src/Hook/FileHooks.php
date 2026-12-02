<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Hook;

use Drupal\captions_transcripts\CaptionTrackLocator;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\file\FileInterface;

/**
 * Keeps caption drafts private and caption files correctly typed.
 */
final class FileHooks {

  public function __construct(
    protected CaptionTrackLocator $locator,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_access() for file entities.
   *
   * The file module lets anyone who may view an entity download the private
   * files it references. A caption track nobody has reviewed must not reach
   * visitors that way, nor through JSON:API or REST, so file access refuses
   * it to everyone but reviewers who may edit the media.
   */
  #[Hook('file_access')]
  public function fileAccess(FileInterface $file, string $operation, AccountInterface $account): AccessResultInterface {
    return $this->locator->fileAccess($file, $operation, $account);
  }

  /**
   * Implements hook_ENTITY_TYPE_presave() for file entities.
   *
   * Browsers only accept tracks served as text/vtt. Core maps the extension
   * already; this keeps it so if a site's MIME map says otherwise.
   */
  #[Hook('file_presave')]
  public function filePresave(FileInterface $file): void {
    if (strtolower(pathinfo((string) $file->getFilename(), PATHINFO_EXTENSION)) === 'vtt' && $file->getMimeType() !== 'text/vtt') {
      $file->setMimeType('text/vtt');
    }
  }

}
