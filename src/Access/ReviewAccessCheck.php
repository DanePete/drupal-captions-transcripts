<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Access;

use Drupal\captions_transcripts\CaptionTrackLocator;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Routing\Access\AccessInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;

/**
 * Gates the caption review screens of a media item.
 *
 * Reviewers need the review permission and edit access to the media, and
 * the media type must have a caption field. On the cue editor, the file
 * must also be a track of the named field.
 */
final class ReviewAccessCheck implements AccessInterface {

  public function __construct(
    protected CaptionTrackLocator $locator,
  ) {}

  /**
   * Checks access to a review screen.
   */
  public function access(RouteMatchInterface $route_match, AccountInterface $account): AccessResultInterface {
    $media = $route_match->getParameter('media');
    if (!$media instanceof MediaInterface) {
      return AccessResult::neutral();
    }
    $fields = $this->locator->captionFields($media);
    $result = AccessResult::allowedIfHasPermission($account, CaptionTrackLocator::REVIEW_PERMISSION)
      ->andIf($media->access('update', $account, TRUE))
      ->andIf(AccessResult::allowedIf($fields !== []))
      ->addCacheableDependency($media);

    $file = $route_match->getParameter('file');
    if ($file === NULL || !$result->isAllowed()) {
      return $result;
    }
    $field_name = (string) $route_match->getRawParameter('field_name');
    $found = FALSE;
    if ($file instanceof FileInterface && in_array($field_name, $fields, TRUE)) {
      $found = $this->locator->findItem($media, $field_name, $file) !== NULL;
      if (!$found && ($latest = $this->locator->latestRevision($media))) {
        $found = $this->locator->findItem($latest, $field_name, $file) !== NULL;
      }
    }
    $result = $result->andIf(AccessResult::allowedIf($found));
    if ($file instanceof FileInterface) {
      $result->addCacheableDependency($file);
    }
    return $result;
  }

}
