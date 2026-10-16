<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Service;

use Drupal\Core\Lock\LockBackendInterface;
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

  /**
   * Timestamp of the last authentication or authorisation refusal.
   *
   * Kept in state (rather than recomputed) so an operator can see when a
   * revoked key or a disabled platform started leaving the site unprotected,
   * and cleared by reset() and hook_uninstall() so it never outlives the
   * module's own state. There is deliberately no reader method: the only
   * in-module surface that could show it is the settings form, which is a
   * separate change; until then the refusal is surfaced where it already
   * is — the error-level watchdog entry and the open circuit's 'auth'
   * reason — and the raw timestamp stays inspectable via the state store.
   */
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
   * Lock name guarding the circuit record's read-modify-write cycle.
   *
   * The transport-failure counter is a read, an increment and a write. Two
   * requests interleaving those steps lose one of the increments and the
   * circuit opens a request late. Holding this lock across the whole cycle
   * serializes the increments.
   */
  public const LOCK_NAME = 'spamtroll.circuit_breaker';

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
    private readonly ?LockBackendInterface $lock = NULL,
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
    $this->withLock(function (): void {
      $stored = $this->read();
      if ($stored === []) {
        return;
      }
      $this->state->delete(self::STATE_KEY);
    });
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
    if ($kind === self::KIND_AUTH) {
      $this->state->set(self::AUTH_FAILURE_KEY, $this->now());
    }

    $this->withLock(function () use ($kind, $seconds): void {
      $stored = $this->read();
      $now = $this->now();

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
    });
  }

  /**
   * Forgets everything, for uninstall and for the "test connection" button.
   *
   * Both keys: the auth-failure timestamp is circuit state too, and leaving
   * it behind would report a stale refusal long after the operator fixed the
   * key and re-tested the connection.
   */
  public function reset(): void {
    $this->state->delete(self::STATE_KEY);
    $this->state->delete(self::AUTH_FAILURE_KEY);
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
   * Runs work while holding the circuit lock, when one is available.
   *
   * Without a lock (unit tests, and any caller that has not wired one) the
   * work runs directly, exactly as before. When acquiring fails twice — the
   * lock is held by a request that outlives the wait — the work still runs:
   * a possibly lost increment is better than a lost submission, and the scan
   * stays fail-open either way.
   *
   * @param \Closure $work
   *   The read-modify-write cycle to serialize.
   */
  private function withLock(\Closure $work): void {
    if ($this->lock === NULL) {
      $work();
      return;
    }
    $attempts = 0;
    do {
      if ($this->lock->acquire(self::LOCK_NAME)) {
        try {
          $work();
        }
        finally {
          $this->lock->release(self::LOCK_NAME);
        }
        return;
      }
      $this->lock->wait(self::LOCK_NAME);
      $attempts++;
    } while ($attempts < 2);
    $work();
  }

  /**
   * Current wall-clock time, overridable so tests need not sleep.
   */
  private function now(): int {
    return $this->clock === NULL ? time() : (int) ($this->clock)();
  }

}
