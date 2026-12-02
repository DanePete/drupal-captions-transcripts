<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\Access;

use Drupal\captions_transcripts\CaptionTrackLocator;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Routing\Access\AccessInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\file\FileInterface;

/**
 * Decides who may fetch a caption track file through the track route.
 *
 * A reviewed track is available to anyone who may view the host entity and
 * the caption field. A track nobody has reviewed is only for people who may
 * review captions and edit the entity, so drafts never reach visitors.
 *
 * Parameters come from the route match rather than typed arguments, because
 * the host entity's type is itself a route parameter.
 */
final class TrackAccessCheck implements AccessInterface {

  public function __construct(
    protected CaptionTrackLocator $locator,
  ) {}

  /**
   * Checks access to a track.
   */
  public function access(RouteMatchInterface $route_match, AccountInterface $account): AccessResultInterface {
    $entity = $route_match->getParameter('entity');
    $file = $route_match->getParameter('file');
    $field_name = (string) $route_match->getRawParameter('field_name');
    if (!$entity instanceof FieldableEntityInterface || !$file instanceof FileInterface) {
      return AccessResult::forbidden('No such track.')->setCacheMaxAge(0);
    }
    return $this->locator->trackAccess($entity, $field_name, $file, $account);
  }

}
