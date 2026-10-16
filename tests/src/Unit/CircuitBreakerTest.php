<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Unit;

use Drupal\spamtroll\Service\CircuitBreaker;
use Drupal\Tests\spamtroll\Support\ArrayState;
use PHPUnit\Framework\TestCase;

/**
 * The breaker's job is to stop paying for an answer already received.
 *
 * @covers \Drupal\spamtroll\Service\CircuitBreaker
 */
final class CircuitBreakerTest extends TestCase {

  private const NOW = 1787572800;

  /**
   * Failure kinds and how long each keeps the circuit open.
   *
   * @return array<string, array{0: string, 1: ?int, 2: int}>
   *   Rows of [kind, requested seconds, expected cooldown].
   */
  public static function firstFailures(): array {
    return [
      '429 with Retry-After: 120' => [CircuitBreaker::KIND_RATE_LIMITED, 120, 120],
      '429 without Retry-After' => [CircuitBreaker::KIND_RATE_LIMITED, NULL, 60],
      '403 FORBIDDEN' => [CircuitBreaker::KIND_AUTH, NULL, 300],
      '401 UNAUTHORIZED' => [CircuitBreaker::KIND_AUTH, NULL, 300],
      '402 with reset_at 6 h out' => [CircuitBreaker::KIND_QUOTA, 21600, 3600],
      '402 without reset_at' => [CircuitBreaker::KIND_QUOTA, NULL, 900],
    ];
  }

  /**
   * A statement from the server opens the circuit immediately.
   *
   * @dataProvider firstFailures
   */
  public function testServerRefusalOpensTheCircuitAtOnce(string $kind, ?int $seconds, int $expected): void {
    $state = new ArrayState();
    $breaker = new CircuitBreaker($state, static fn (): int => self::NOW);

    $breaker->recordFailure($kind, $seconds);

    self::assertTrue($breaker->isOpen());
    self::assertSame(self::NOW + $expected, $breaker->openUntil());
    self::assertSame($kind, $breaker->reason());
  }

  /**
   * A single transport blip is not an outage; three in a row are.
   *
   * Opening on the first timeout would switch spam protection off for five
   * minutes every time a packet went missing.
   */
  public function testTransportFailuresOpenOnlyAfterThreeInSuccession(): void {
    $state = new ArrayState();
    $breaker = new CircuitBreaker($state, static fn (): int => self::NOW);

    $breaker->recordFailure(CircuitBreaker::KIND_TRANSPORT);
    self::assertFalse($breaker->isOpen(), 'One timeout is ordinary internet weather.');

    $breaker->recordFailure(CircuitBreaker::KIND_TRANSPORT);
    self::assertFalse($breaker->isOpen());

    $breaker->recordFailure(CircuitBreaker::KIND_TRANSPORT);
    self::assertTrue($breaker->isOpen(), 'Three consecutive failures are an outage.');
    self::assertSame(self::NOW + 300, $breaker->openUntil());
  }

  /**
   * A success in between resets the count.
   */
  public function testSuccessClearsTheFailureCount(): void {
    $state = new ArrayState();
    $breaker = new CircuitBreaker($state, static fn (): int => self::NOW);

    $breaker->recordFailure(CircuitBreaker::KIND_TRANSPORT);
    $breaker->recordFailure(CircuitBreaker::KIND_TRANSPORT);
    $breaker->recordSuccess();
    $breaker->recordFailure(CircuitBreaker::KIND_TRANSPORT);

    self::assertFalse($breaker->isOpen(), 'The counter must start over after a success.');
  }

  /**
   * The circuit closes by itself once the cooldown has passed.
   */
  public function testTheCircuitClosesWhenTheCooldownExpires(): void {
    $state = new ArrayState();
    $now = self::NOW;
    $breaker = new CircuitBreaker($state, static function () use (&$now): int {
      return $now;
    });

    $breaker->recordFailure(CircuitBreaker::KIND_RATE_LIMITED, 60);
    self::assertTrue($breaker->isOpen());

    $now = self::NOW + 59;
    self::assertTrue($breaker->isOpen());

    $now = self::NOW + 60;
    self::assertFalse($breaker->isOpen(), 'The breaker must not need a cron run to recover.');
    self::assertSame('', $breaker->reason());
  }

  /**
   * An authentication refusal is timestamped for the status report.
   *
   * A revoked key leaves the site quietly unprotected, which is the one
   * failure mode an operator has no other way of noticing.
   */
  public function testAuthFailureIsTimestamped(): void {
    $state = new ArrayState();
    $breaker = new CircuitBreaker($state, static fn (): int => self::NOW);

    self::assertNull($state->get(CircuitBreaker::AUTH_FAILURE_KEY));

    $breaker->recordFailure(CircuitBreaker::KIND_AUTH);

    self::assertSame(self::NOW, $state->get(CircuitBreaker::AUTH_FAILURE_KEY));
  }

  /**
   * Reset forgets the auth-failure timestamp along with the circuit record.
   *
   * Otherwise a stale refusal would keep reporting itself long after the
   * operator fixed the key and re-tested the connection.
   */
  public function testResetClearsAuthFailureStateToo(): void {
    $state = new ArrayState();
    $breaker = new CircuitBreaker($state, static fn (): int => self::NOW);

    $breaker->recordFailure(CircuitBreaker::KIND_AUTH);
    self::assertSame(self::NOW, $state->get(CircuitBreaker::AUTH_FAILURE_KEY));

    $breaker->reset();

    self::assertNull($state->get(CircuitBreaker::STATE_KEY));
    self::assertNull($state->get(CircuitBreaker::AUTH_FAILURE_KEY));
  }

  /**
   * A cooldown longer than an hour is capped.
   */
  public function testCooldownIsCapped(): void {
    $state = new ArrayState();
    $breaker = new CircuitBreaker($state, static fn (): int => self::NOW);

    $breaker->recordFailure(CircuitBreaker::KIND_QUOTA, 86400);

    self::assertSame(self::NOW + 3600, $breaker->openUntil());
  }

  /**
   * Junk in the state store does not make the breaker misbehave.
   */
  public function testCorruptStateIsTreatedAsClosed(): void {
    $state = new ArrayState([CircuitBreaker::STATE_KEY => 'not an array']);
    $breaker = new CircuitBreaker($state, static fn (): int => self::NOW);

    self::assertFalse($breaker->isOpen());
    self::assertSame(0, $breaker->openUntil());
  }

}
