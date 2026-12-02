<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\WebVtt;

/**
 * How serious a WebVTT problem is.
 *
 * Errors are content that browsers drop or misplay, plus a few rules the
 * module enforces as policy (cue order, external resources in STYLE blocks).
 * Warnings are non-conforming syntax that browsers still render.
 */
enum Severity: string {

  case Error = 'error';
  case Warning = 'warning';

}
