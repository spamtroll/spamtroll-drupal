<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Service;

/**
 * Immutable value object describing a single log row.
 */
final class LogEntry {

  /**
   * Constructs a LogEntry.
   *
   * @param string $source
   *   Origin of the scanned content (comment, registration, ...).
   * @param string $status
   *   Verdict returned by the API: safe, suspicious or blocked.
   * @param string $action
   *   Action taken locally: allow, moderate or block.
   * @param float $score
   *   Raw additive score as returned by the API.
   * @param string $contentHash
   *   Keyed hash of the scanned content, for deduplication.
   * @param string $ip
   *   Client IP address captured from the request.
   * @param string $email
   *   Email address submitted with the request.
   * @param string $username
   *   Username submitted with the request.
   * @param array<int, string> $symbols
   *   Symbols returned by the API.
   * @param int|null $created
   *   Unix timestamp, or NULL to use the current time.
   */
  public function __construct(
    public readonly string $source,
    public readonly string $status,
    public readonly string $action,
    public readonly float $score,
    public readonly string $contentHash,
    public readonly string $ip = '',
    public readonly string $email = '',
    public readonly string $username = '',
    public readonly array $symbols = [],
    public readonly ?int $created = NULL,
  ) {}

}
