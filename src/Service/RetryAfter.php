<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Service;

/**
 * Parses the Retry-After header in both forms RFC 7231 allows.
 *
 * Section 7.1.3 permits either delta-seconds or an HTTP-date, and the
 * backend emits both depending on which layer answered: the rate limiter
 * writes seconds derived from a Redis TTL, while an intermediary — a CDN, a
 * WAF, an nginx error page — may well write a date. A parser that handles
 * only one of the two silently falls back to a default and keeps hammering a
 * limiter that has already said no.
 *
 * The result is clamped rather than trusted. An hour is long enough that a
 * misconfigured proxy cannot switch the module off for a day, and one second
 * keeps a zero or negative value from producing an already-expired breaker.
 */
final class RetryAfter {

  public const MIN_SECONDS = 1;
  public const MAX_SECONDS = 3600;

  /**
   * Returns the delay in seconds, or NULL when the header is unusable.
   *
   * @param string|null $header
   *   Raw header value.
   * @param int|null $now
   *   Reference timestamp for the HTTP-date form; defaults to time().
   *
   * @return int|null
   *   Seconds to wait, clamped to [1, 3600], or NULL.
   */
  public static function parse(?string $header, ?int $now = NULL): ?int {
    if ($header === NULL) {
      return NULL;
    }

    $value = trim($header);
    if ($value === '') {
      return NULL;
    }

    // delta-seconds: a bare non-negative integer.
    if (preg_match('/^\d+$/', $value) === 1) {
      return self::clamp((int) $value);
    }

    // HTTP-date. strtotime() understands all three formats RFC 7231 lists
    // (IMF-fixdate, RFC 850 and asctime), which is more than a hand-rolled
    // format list would — but it is also far too willing: it reads "-30" as
    // a relative offset and "1.5" as a clock time, so a malformed header
    // would come back as a confident, wrong delay. Every legal HTTP-date
    // carries a day or month name, so requiring a letter separates the two
    // cases without narrowing the accepted formats.
    if (preg_match('/[A-Za-z]/', $value) !== 1) {
      return NULL;
    }

    $timestamp = strtotime($value);
    if ($timestamp === FALSE) {
      return NULL;
    }

    return self::clamp($timestamp - ($now ?? time()));
  }

  /**
   * Clamps a delay into the accepted window.
   */
  private static function clamp(int $seconds): int {
    return max(self::MIN_SECONDS, min(self::MAX_SECONDS, $seconds));
  }

}
