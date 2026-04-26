<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Service;

/**
 * Immutable value object describing a single log row.
 */
final class LogEntry {

  /**
   * @param array<int, string> $symbols
   *   Symbols returned by the API.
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
