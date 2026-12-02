/**
 * @file
 * Shows and hides transcripts, and links them to their media player.
 *
 * Without this script a transcript is simply shown in full. With it, the
 * heading becomes a disclosure button, paragraph times become buttons that
 * play the media from that point, and the words being spoken are marked with
 * aria-current="time" so they can be highlighted without being announced.
 */

((Drupal, once) => {
  let idCounter = 0;

  /**
   * Gives an element an id if it has none.
   *
   * Ids are made here rather than on the server: a transcript can come from
   * the render cache more than once on a page, and ids must stay unique.
   *
   * @param {HTMLElement} element
   *   The element.
   *
   * @return {string}
   *   The element's id.
   */
  function ensureId(element) {
    if (!element.id) {
      idCounter += 1;
      element.id = `captions-transcripts-body-${idCounter}`;
    }
    return element.id;
  }

  /**
   * Shows or hides a transcript body.
   *
   * Hidden bodies use hidden="until-found" where supported, so that the
   * browser's find-in-page still searches them and reveals a match.
   *
   * @param {HTMLElement} button
   *   The disclosure button.
   * @param {HTMLElement} body
   *   The transcript body.
   * @param {boolean} expanded
   *   Whether to show the body.
   */
  function setExpanded(button, body, expanded) {
    button.setAttribute('aria-expanded', expanded ? 'true' : 'false');
    if (expanded) {
      body.removeAttribute('hidden');
    } else if ('onbeforematch' in document.body) {
      body.setAttribute('hidden', 'until-found');
    } else {
      body.hidden = true;
    }
  }

  /**
   * Turns the heading into a button that shows and hides the body.
   *
   * @param {HTMLElement} transcript
   *   The transcript wrapper.
   */
  function setUpDisclosure(transcript) {
    const heading = transcript.querySelector(
      '[data-captions-transcripts-heading]',
    );
    const body = transcript.querySelector('[data-captions-transcripts-body]');
    if (!heading || !body) {
      return;
    }
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'captions-transcripts-transcript__toggle';
    button.setAttribute('aria-controls', ensureId(body));
    while (heading.firstChild) {
      button.appendChild(heading.firstChild);
    }
    heading.appendChild(button);
    setExpanded(
      button,
      body,
      transcript.dataset.captionsTranscriptsCollapsible !== 'collapsed',
    );
    button.addEventListener('click', () => {
      setExpanded(
        button,
        body,
        button.getAttribute('aria-expanded') !== 'true',
      );
    });
    body.addEventListener('beforematch', () => {
      setExpanded(button, body, true);
    });
  }

  /**
   * Finds the player a transcript belongs to.
   *
   * The nearest one wins, so a page that shows the same media twice pairs
   * each transcript with its own player.
   *
   * @param {HTMLElement} transcript
   *   The transcript wrapper.
   * @param {string} key
   *   The media key shared by the player and the transcript.
   *
   * @return {HTMLMediaElement|null}
   *   The player, or null when there is none.
   */
  function findMedia(transcript, key) {
    const selector = `[data-captions-transcripts-media="${CSS.escape(key)}"]`;
    let ancestor = transcript.parentElement;
    while (ancestor) {
      const media = ancestor.querySelector(selector);
      if (media instanceof HTMLMediaElement) {
        return media;
      }
      ancestor = ancestor.parentElement;
    }
    return null;
  }

  /**
   * Makes paragraph times play the media, and follows playback.
   *
   * @param {HTMLElement} transcript
   *   The transcript wrapper.
   * @param {HTMLMediaElement} media
   *   The player.
   */
  function setUpPlayback(transcript, media) {
    transcript
      .querySelectorAll('[data-captions-transcripts-time]')
      .forEach((time) => {
        const start = parseFloat(time.dataset.captionsTranscriptsTime);
        if (Number.isNaN(start)) {
          return;
        }
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'captions-transcripts-transcript__seek';
        button.setAttribute(
          'aria-label',
          // The visible time comes first, so voice control users can say what
          // they see (WCAG 2.5.3).
          Drupal.t('@time, play from here', {
            '@time': time.textContent.trim(),
          }),
        );
        while (time.firstChild) {
          button.appendChild(time.firstChild);
        }
        time.appendChild(button);
        button.addEventListener('click', () => {
          media.currentTime = start;
          const playing = media.play();
          // Browsers may refuse to play, for example without a user gesture;
          // the seek has still happened, so there is nothing to report.
          if (playing && typeof playing.catch === 'function') {
            playing.catch(() => {});
          }
        });
      });

    const cues = Array.from(
      transcript.querySelectorAll('[data-captions-transcripts-start]'),
    ).map((element) => ({
      element,
      start: parseFloat(element.dataset.captionsTranscriptsStart),
      end: parseFloat(element.dataset.captionsTranscriptsEnd),
    }));
    let current = [];
    const follow = () => {
      const now = media.currentTime;
      const active = cues.filter((cue) => cue.start <= now && now < cue.end);
      current.forEach((cue) => {
        if (!active.includes(cue)) {
          cue.element.removeAttribute('aria-current');
        }
      });
      active.forEach((cue) => {
        cue.element.setAttribute('aria-current', 'time');
      });
      current = active;
    };
    media.addEventListener('timeupdate', follow);
    media.addEventListener('seeked', follow);
    transcript.classList.add('is-linked');
  }

  /**
   * Enhances transcripts.
   *
   * @type {Drupal~behavior}
   *
   * @prop {Drupal~behaviorAttach} attach
   *   Adds the disclosure button and the links to the player.
   */
  Drupal.behaviors.captionsTranscripts = {
    attach(context) {
      once(
        'captions-transcripts',
        '[data-captions-transcripts-transcript]',
        context,
      ).forEach((transcript) => {
        if (transcript.dataset.captionsTranscriptsCollapsible) {
          setUpDisclosure(transcript);
        }
        const key = transcript.dataset.captionsTranscriptsFor;
        const media = key ? findMedia(transcript, key) : null;
        if (media) {
          setUpPlayback(transcript, media);
        }
      });
    },
  };
})(Drupal, once);
