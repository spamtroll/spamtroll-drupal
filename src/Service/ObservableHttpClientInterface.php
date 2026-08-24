<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Service;

use Spamtroll\Sdk\Http\HttpClientInterface;

/**
 * An SDK transport that also reports what it saw and respects a deadline.
 *
 * The SDK's Client::dispatch() collapses a response into
 * [success, code, decoded, error]; the HTTP headers do not cross that
 * boundary, so Retry-After and the X-RateLimit-* family are unreachable
 * through checkSpam(). The SDK's retry loop is likewise blind to wall-clock
 * time — it counts attempts, not seconds.
 *
 * Both gaps are closed here rather than in the SDK, because the transport
 * adapter belongs to this module while the SDK is shared by six plugins.
 * The scanner holds the same singleton instance the SDK was handed, so
 * reading the headers straight after the call is safe.
 */
interface ObservableHttpClientInterface extends HttpClientInterface {

  /**
   * Sets a hard wall-clock deadline for subsequent calls.
   *
   * @param float|null $deadline
   *   A value from hrtime(TRUE), or NULL to remove the deadline.
   */
  public function setDeadline(?float $deadline): void;

  /**
   * Headers of the most recent response.
   *
   * @return array<string, string>
   *   Header values keyed by lowercased name.
   */
  public function getLastHeaders(): array;

}
