<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Service;

/**
 * Outcome of a single Spamtroll scan.
 */
final class CheckResult {

  /**
   * Constructs a CheckResult.
   *
   * @param string $action
   *   One of Scanner::ACTION_*.
   * @param float $score
   *   Normalized spam score in 0.0–1.0.
   * @param string $status
   *   One of Scanner::STATUS_*.
   * @param array<int, string> $symbols
   *   Symbols returned by the API.
   */
  public function __construct(
    public readonly string $action,
    public readonly float $score,
    public readonly string $status,
    public readonly array $symbols = [],
  ) {}

  /**
   * Convenience constructor for the fail-open path.
   */
  public static function allow(): self {
    return new self(Scanner::ACTION_ALLOW, 0.0, Scanner::STATUS_SAFE, []);
  }

  /**
   * TRUE when the content should be rejected outright.
   */
  public function isBlocked(): bool {
    return $this->action === Scanner::ACTION_BLOCK;
  }

  /**
   * TRUE when the content should be held for moderation.
   */
  public function isModerated(): bool {
    return $this->action === Scanner::ACTION_MODERATE;
  }

}
