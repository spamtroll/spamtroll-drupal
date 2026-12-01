<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Service;

use Drupal\Core\State\StateInterface;

/**
 * Stops the site from paying for an outage it already knows about.
 *
 * Without this, every failure mode costs the full latency budget on every
 * single submission: a revoked key means each registration waits for a 401
 * it will get again; a 429 means the site keeps feeding the very limiter
 * that is rejecting it; an exhausted scan quota can lead to repeated pointless
 * round trips. The scan is fail-open either way, so those round trips buy
 * nothing at all — they only slow the visitor down and keep a database
 * transaction open while they wait.
 *
 * State rather than cache on purpose: a cache flush during an incident would
 * reopen the floodgates, and this is exactly the kind of small dynamic value
 * the key-value store exists for.
 */
final class CircuitBreaker {

  public const STATE_KEY = 'spamtroll.circuit';
  public const AUTH_FAILURE_KEY = 'spamtroll.last_auth_failure';

  /**
   * Consecutive transport failures before the circuit opens.
   */
  public const FAILURE_THRESHOLD = 3;

  public const KIND_RATE_LIMITED = 'rate_limited';
  public const KIND_AUTH = 'auth';
  public const KIND_QUOTA = 'quota';
  public const KIND_TRANSPORT = 'transport';

  /**
   * How long each failure kind keeps the circuit open, in seconds.
   */
  private const DEFAULT_COOLDOWN = [
    self::KIND_RATE_LIMITED => 60,
    self::KIND_AUTH => 300,
    self::KIND_QUOTA => 900,
    self::KIND_TRANSPORT => 300,
  ];

  public function __construct(
    private readonly StateInterface $state,
    private readonly ?\Closure $clock = NULL,
  ) {}

  /**
   * TRUE while the circuit is open and no request should be attempted.
   */
  public function isOpen(): bool {
    return $this->openUntil() > $this->now();
  }

  /**
   * Timestamp the circuit stays shut until, or 0 when it is closed.
   */
  public function openUntil(): int {
    $stored = $this->read();
    $until = isset($stored['open_until']) && is_int($stored['open_until']) ? $stored['open_until'] : 0;
    return $until > $this->now() ? $until : 0;
  }

  /**
   * Why the circuit is open, or an empty string when it is closed.
   */
  public function reason(): string {
    if (!$this->isOpen()) {
      return '';
    }
    $stored = $this->read();
    return isset($stored['kind']) && is_string($stored['kind']) ? $stored['kind'] : self::KIND_TRANSPORT;
  }

  /**
   * Records a successful call, closing the circuit and clearing the counter.
   */
  public function recordSuccess(): void {
    $stored = $this->read();
    if ($stored === []) {
      return;
    }
    $this->state->delete(self::STATE_KEY);
  }

  /**
   * Records a failure and opens the circuit when the kind warrants it.
   *
   * Transport failures are counted rather than acted on immediately: a
   * single timeout is ordinary internet weather, three in a row is an
   * outage. Everything else is a statement from the server about its own
   * state, and repeating the request cannot change the answer, so those open
   * the circuit on the first occurrence.
   *
   * @param string $kind
   *   One of the KIND_* constants.
   * @param int|null $seconds
   *   Cooldown the server asked for, if any; NULL uses the default.
   */
  public function recordFailure(string $kind, ?int $seconds = NULL): void {
    $stored = $this->read();
    $now = $this->now();

    if ($kind === self::KIND_AUTH) {
      $this->state->set(self::AUTH_FAILURE_KEY, $now);
    }

    if ($kind === self::KIND_TRANSPORT) {
      $failures = (isset($stored['failures']) && is_int($stored['failures']) ? $stored['failures'] : 0) + 1;
      if ($failures < self::FAILURE_THRESHOLD) {
        $this->write(['failures' => $failures]);
        return;
      }
      $this->write([
        'failures' => $failures,
        'kind' => $kind,
        'open_until' => $now + ($seconds ?? self::DEFAULT_COOLDOWN[$kind]),
      ]);
      return;
    }

    $cooldown = $seconds ?? (self::DEFAULT_COOLDOWN[$kind] ?? self::DEFAULT_COOLDOWN[self::KIND_TRANSPORT]);
    $this->write([
      'failures' => 0,
      'kind' => $kind,
      'open_until' => $now + max(RetryAfter::MIN_SECONDS, min(RetryAfter::MAX_SECONDS, $cooldown)),
    ]);
  }

  /**
   * Timestamp of the last authentication or authorisation refusal, or 0.
   */
  public function lastAuthFailure(): int {
    $value = $this->state->get(self::AUTH_FAILURE_KEY, 0);
    return is_int($value) ? $value : 0;
  }

  /**
   * Forgets everything, for uninstall and for the "test connection" button.
   */
  public function reset(): void {
    $this->state->delete(self::STATE_KEY);
  }

  /**
   * Reads the stored circuit record.
   *
   * @return array<string, mixed>
   *   The record, or an empty array.
   */
  private function read(): array {
    $stored = $this->state->get(self::STATE_KEY, []);
    return is_array($stored) ? $stored : [];
  }

  /**
   * Persists a circuit record.
   *
   * @param array<string, mixed> $record
   *   The record to store.
   */
  private function write(array $record): void {
    $this->state->set(self::STATE_KEY, $record);
  }

  /**
   * Current wall-clock time, overridable so tests need not sleep.
   */
  private function now(): int {
    return $this->clock === NULL ? time() : (int) ($this->clock)();
  }

}
