<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\WebVtt;

/**
 * Checks BCP 47 language tags for well-formedness.
 *
 * The HTML track element's srclang and the <lang> spans of WebVTT both need a
 * valid BCP 47 tag. This checks the RFC 5646 section 2.1 syntax; it does not
 * look subtags up in the IANA registry, so "xx-YY" passes if it is shaped
 * right. That matches what browsers do with srclang.
 *
 * @see https://www.rfc-editor.org/rfc/rfc5646#section-2.1
 */
final class LanguageTag {

  /**
   * The RFC 5646 langtag production, case-insensitive.
   */
  private const LANGTAG = '(?:[a-z]{2,3}(?:-[a-z]{3}){0,3}|[a-z]{4}|[a-z]{5,8})'
    . '(?:-[a-z]{4})?'
    . '(?:-(?:[a-z]{2}|[0-9]{3}))?'
    . '(?:-(?:[a-z0-9]{5,8}|[0-9][a-z0-9]{3}))*'
    . '(?:-[a-wyz0-9](?:-[a-z0-9]{2,8})+)*'
    . '(?:-x(?:-[a-z0-9]{1,8})+)?';

  /**
   * A private-use tag on its own.
   */
  private const PRIVATE_USE = 'x(?:-[a-z0-9]{1,8})+';

  /**
   * Grandfathered tags, which do not follow the langtag production.
   */
  private const GRANDFATHERED = [
    'en-gb-oed', 'i-ami', 'i-bnn', 'i-default', 'i-enochian', 'i-hak',
    'i-klingon', 'i-lux', 'i-mingo', 'i-navajo', 'i-pwn', 'i-tao', 'i-tay',
    'i-tsu', 'sgn-be-fr', 'sgn-be-nl', 'sgn-ch-de', 'art-lojban',
    'cel-gaulish', 'no-bok', 'no-nyn', 'zh-guoyu', 'zh-hakka', 'zh-min',
    'zh-min-nan', 'zh-xiang',
  ];

  /**
   * Whether a string is a well-formed BCP 47 language tag.
   */
  public static function isWellFormed(string $tag): bool {
    if ($tag === '' || strlen($tag) > 255) {
      return FALSE;
    }
    if (in_array(strtolower($tag), self::GRANDFATHERED, TRUE)) {
      return TRUE;
    }
    return (bool) preg_match('/^(?:' . self::LANGTAG . '|' . self::PRIVATE_USE . ')$/i', $tag);
  }

  /**
   * Gets the primary language subtag, lowercased ("pt" for "pt-BR").
   */
  public static function primary(string $tag): string {
    return strtolower(explode('-', $tag, 2)[0]);
  }

  /**
   * Languages written right to left, by primary subtag.
   */
  private const RTL_LANGUAGES = [
    'ar', 'arc', 'arz', 'azb', 'bal', 'bgn', 'bqi', 'ckb', 'dv', 'fa', 'glk',
    'he', 'hnd', 'iw', 'ji', 'khw', 'ks', 'lki', 'lrc', 'mzn', 'nqo', 'pbt',
    'pbu', 'pnb', 'prs', 'ps', 'pst', 'sd', 'sdh', 'skr', 'syr', 'ug', 'ur',
    'ydd', 'yi', 'yih',
  ];

  /**
   * Scripts written right to left, by script subtag.
   */
  private const RTL_SCRIPTS = [
    'adlm', 'arab', 'hebr', 'mand', 'mend', 'nkoo', 'rohg', 'samr', 'syrc',
    'thaa',
  ];

  /**
   * Gets the writing direction of a language tag.
   *
   * A script subtag decides when present ("az-Arab" is right to left,
   * "ku-Latn" left to right); otherwise the language does.
   *
   * @return string
   *   Either "rtl" or "ltr".
   */
  public static function direction(string $tag): string {
    $subtags = explode('-', strtolower(trim($tag)));
    foreach (array_slice($subtags, 1) as $subtag) {
      if ($subtag === 'x' || strlen($subtag) === 1) {
        break;
      }
      if (strlen($subtag) === 4 && ctype_alpha($subtag)) {
        return in_array($subtag, self::RTL_SCRIPTS, TRUE) ? 'rtl' : 'ltr';
      }
    }
    return in_array($subtags[0], self::RTL_LANGUAGES, TRUE) ? 'rtl' : 'ltr';
  }

  /**
   * Whether two tags name the same language, as HTML compares srclang.
   *
   * Tags are compared case-insensitively; "en" and "en-US" differ.
   */
  public static function same(string $a, string $b): bool {
    return strtolower(trim($a)) === strtolower(trim($b));
  }

}
