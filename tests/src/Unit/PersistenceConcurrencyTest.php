<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\State\StateInterface;
use Drupal\spamtroll\Service\ActionMap;
use Drupal\spamtroll\Service\CircuitBreaker;
use Drupal\spamtroll\Service\ClientFactory;
use Drupal\spamtroll\Service\LogEntry;
use Drupal\spamtroll\Service\Logger as ScanLogger;
use Drupal\spamtroll\Service\Scanner;
use Drupal\Tests\spamtroll\Support\ApiFixtures;
use Drupal\Tests\spamtroll\Support\ArrayState;
use Drupal\Tests\spamtroll\Support\RecordingHttpClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Quota and circuit counters keep every increment under concurrency.
 *
 * Both counters are a read, an increment and a write against State. Two
 * requests interleaving those steps lose one of the increments. The proof
 * here is a State double that refuses counter writes made without holding
 * the lock and counts counter reads made without it: if the production code
 * ever performed its read-modify-write outside the lock, these tests would
 * fail. A contended lock and the public 402 scan path are covered too, and
 * persistence never touches editable config, so a scan cannot overwrite an
 * admin save.
 *
 * @covers \Drupal\spamtroll\Service\Scanner
 * @covers \Drupal\spamtroll\Service\CircuitBreaker
 */
final class PersistenceConcurrencyTest extends TestCase {

  /**
   * Three transport failures open the circuit with no increment lost.
   */
  public function testBreakerIncrementsHoldTheLock(): void {
    $lock = new EnforcingLock();
    $state = new GuardedState($lock->isHeld(...));
    $breaker = new CircuitBreaker($state, static fn (): int => 1787572800, $lock);

    $breaker->recordFailure(CircuitBreaker::KIND_TRANSPORT);
    $breaker->recordFailure(CircuitBreaker::KIND_TRANSPORT);
    $breaker->recordFailure(CircuitBreaker::KIND_TRANSPORT);

    $record = $state->raw()[CircuitBreaker::STATE_KEY];
    self::assertSame(3, $record['failures'], 'All three increments landed.');
    self::assertSame(CircuitBreaker::KIND_TRANSPORT, $record['kind']);
    self::assertSame(1787572800 + 300, $record['open_until']);
    self::assertSame(0, $state->unlockedReads, 'Every counter read held the lock.');
    self::assertSame(
      [CircuitBreaker::LOCK_NAME, CircuitBreaker::LOCK_NAME, CircuitBreaker::LOCK_NAME],
      $lock->acquisitions,
    );
    self::assertCount(3, $lock->releases, 'Every acquisition is released.');
  }

  /**
   * A lock held by another request waits and then still records.
   */
  public function testBreakerUpdateSurvivesContention(): void {
    $lock = new EnforcingLock(contended: TRUE);
    $state = new GuardedState($lock->isHeld(...));
    $breaker = new CircuitBreaker($state, static fn (): int => 1787572800, $lock);

    $breaker->recordFailure(CircuitBreaker::KIND_RATE_LIMITED, 60);

    $record = $state->raw()[CircuitBreaker::STATE_KEY];
    self::assertSame(1787572800 + 60, $record['open_until'], 'The update was not skipped.');
    self::assertSame(1, $lock->waits, 'The loser waited for the holder.');
    self::assertCount(1, $lock->releases, 'The retried acquisition is released.');
  }

  /**
   * Five 402s through scan() count five quota skips, all under the lock.
   */
  public function testQuotaIncrementsAccumulateThroughPublicScanPath(): void {
    $lock = new EnforcingLock();
    $quotaState = new GuardedState($lock->isHeld(...));
    $now = 1787572800;
    $breaker = new CircuitBreaker(new ArrayState(), static function () use (&$now): int {
      return $now;
    });
    $http = RecordingHttpClient::respondingWith(402, ApiFixtures::quotaBody());
    $scanner = $this->buildScanner($http, $quotaState, $lock, $breaker);

    for ($i = 0; $i < 5; $i++) {
      $verdict = $scanner->checkComment('buy cheap pills now', 'spammer', 'spam@example.com');
      self::assertSame(Scanner::ACTION_ALLOW, $verdict->action);
      self::assertSame('quota', $verdict->reason);
      // Re-arm the breaker so the next 402 reaches the quota counter.
      $now += 901;
    }

    $stored = $quotaState->raw()['spamtroll.quota_skipped_log'];
    self::assertSame(5, $stored['days'][gmdate('Y-m-d')], 'No skip was lost.');
    self::assertSame(200, $stored['last_usage']['current'], 'The usage block is kept.');
    self::assertSame(0, $quotaState->unlockedReads, 'Every quota read held the lock.');
    self::assertCount(5, $lock->acquisitions, 'Each skip acquired the quota lock.');
    self::assertSame(
      [Scanner::QUOTA_LOCK_NAME],
      array_unique($lock->acquisitions),
      'Quota bookkeeping uses its own lock, not the breaker one.',
    );
    self::assertCount(5, $lock->releases, 'Every acquisition is released.');
  }

  /**
   * Scans persist to State only, never to editable config.
   */
  public function testPersistenceNeverTouchesEditableConfig(): void {
    $quotaState = new ArrayState();
    $breakerState = new ArrayState();
    $http = RecordingHttpClient::respondingWith(402, ApiFixtures::quotaBody());
    $configFactory = $this->configFactory();
    $configFactory->expects(self::never())->method('getEditable');
    $breaker = new CircuitBreaker($breakerState);
    $scanner = $this->buildScanner($http, $quotaState, NULL, $breaker, $configFactory);

    $scanner->checkComment('buy cheap pills now', 'spammer', 'spam@example.com');

    self::assertArrayHasKey('spamtroll.quota_skipped_log', $quotaState->all());
    self::assertArrayHasKey(CircuitBreaker::STATE_KEY, $breakerState->all());
  }

  /**
   * Builds a scanner over the given transport and quota store.
   */
  private function buildScanner(
    RecordingHttpClient $http,
    StateInterface $quotaState,
    ?LockBackendInterface $lock,
    CircuitBreaker $breaker,
    ?ConfigFactoryInterface $configFactory = NULL,
  ): Scanner {
    $configFactory = $configFactory ?? $this->configFactory();
    $clientFactory = new ClientFactory($configFactory, $http);
    $requestStack = new RequestStack();
    $requestStack->push(Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.7']));

    return new Scanner(
      $clientFactory,
      $this->buildStubLogger(),
      $configFactory,
      new NullLogger(),
      $requestStack,
      $quotaState,
      $breaker,
      $http,
      new ActionMap($configFactory),
      $lock,
    );
  }

  /**
   * Config factory with the shipped defaults.
   */
  private function configFactory(): ConfigFactoryInterface {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(static function (string $key) {
      return match ($key) {
        'api_key' => 'test-key',
        'api_url' => 'https://api.spamtroll.io/api/v1',
        'timeout' => 5,
        'action_blocked' => 'block',
        'action_suspicious' => 'unpublish',
        default => NULL,
      };
    });

    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')->with('spamtroll.settings')->willReturn($config);
    return $factory;
  }

  /**
   * Scan logger that drops entries instead of touching the database.
   */
  private function buildStubLogger(): ScanLogger {
    return new class() extends ScanLogger {

      /**
       * Constructs a stub logger with no database connection.
       */
      public function __construct() {
      }

      /**
       * Drops the entry.
       */
      public function log(LogEntry $entry): void {
      }

      /**
       * Removes nothing.
       */
      public function cleanup(int $days): int {
        return 0;
      }

      /**
       * Returns nothing.
       */
      public function recent(int $limit = 100): array {
        return [];
      }

    };
  }

}

/**
 * A lock backend that records every acquisition and enforces holding.
 */
final class EnforcingLock implements LockBackendInterface {

  /**
   * Lock names acquired, in order.
   *
   * @var array<int, string>
   */
  public array $acquisitions = [];

  /**
   * Lock names released, in order.
   *
   * @var array<int, string>
   */
  public array $releases = [];

  /**
   * Times wait() was called.
   */
  public int $waits = 0;

  /**
   * Whether the lock is currently held.
   */
  private bool $held = FALSE;

  /**
   * Whether the first acquire() must fail, simulating a competing request.
   */
  private bool $contended;

  /**
   * Constructs an EnforcingLock.
   *
   * @param bool $contended
   *   Fail the first acquire() so the caller exercises wait-and-retry.
   */
  public function __construct(bool $contended = FALSE) {
    $this->contended = $contended;
  }

  /**
   * Whether the lock is currently held by this request.
   */
  public function isHeld(): bool {
    return $this->held;
  }

  /**
   * {@inheritdoc}
   */
  public function acquire($name, $timeout = 30.0) {
    if ($this->held) {
      return FALSE;
    }
    if ($this->contended) {
      $this->contended = FALSE;
      return FALSE;
    }
    $this->held = TRUE;
    $this->acquisitions[] = $name;
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function lockMayBeAvailable($name) {
    return !$this->held;
  }

  /**
   * {@inheritdoc}
   */
  public function wait($name, $delay = 30) {
    $this->waits++;
  }

  /**
   * {@inheritdoc}
   */
  public function release($name) {
    $this->held = FALSE;
    $this->releases[] = $name;
  }

  /**
   * {@inheritdoc}
   */
  public function releaseAll($lockId = NULL) {
  }

  /**
   * {@inheritdoc}
   */
  public function getLockId() {
    return 'test-lock';
  }

}

/**
 * A State double that refuses counter writes made without holding the lock.
 *
 * Reads of a guarded key made without the lock do not throw — production
 * status checks read without locking on purpose — but each one is counted so
 * a test can prove the read-modify-write cycle stayed inside the lock.
 */
final class GuardedState implements StateInterface {

  /**
   * State keys whose increments must be serialized.
   *
   * @var array<int, string>
   */
  private const GUARDED_KEYS = [CircuitBreaker::STATE_KEY, 'spamtroll.quota_skipped_log'];

  /**
   * Counter reads made without holding the lock.
   */
  public int $unlockedReads = 0;

  /**
   * The store.
   *
   * @var array<string, mixed>
   */
  private array $values = [];

  /**
   * Reports whether the lock is currently held.
   *
   * @var callable
   */
  private $isHeld;

  /**
   * Constructs a GuardedState.
   *
   * @param callable $isHeld
   *   Returns TRUE while the caller holds the serialization lock.
   */
  public function __construct(callable $isHeld) {
    $this->isHeld = $isHeld;
  }

  /**
   * {@inheritdoc}
   */
  public function get($key, $default = NULL) {
    if (in_array($key, self::GUARDED_KEYS, TRUE) && !($this->isHeld)()) {
      $this->unlockedReads++;
    }
    return $this->values[$key] ?? $default;
  }

  /**
   * {@inheritdoc}
   */
  public function getMultiple(array $keys) {
    $found = [];
    foreach ($keys as $key) {
      if (array_key_exists($key, $this->values)) {
        $found[$key] = $this->get($key);
      }
    }
    return $found;
  }

  /**
   * {@inheritdoc}
   */
  public function set($key, $value) {
    if (in_array($key, self::GUARDED_KEYS, TRUE) && !($this->isHeld)()) {
      throw new \LogicException(sprintf('Unserialized write to "%s"; acquire the lock first.', $key));
    }
    $this->values[$key] = $value;
  }

  /**
   * {@inheritdoc}
   */
  public function setMultiple(array $data) {
    foreach ($data as $key => $value) {
      $this->set($key, $value);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function delete($key) {
    unset($this->values[$key]);
  }

  /**
   * {@inheritdoc}
   */
  public function deleteMultiple(array $keys) {
    foreach ($keys as $key) {
      $this->delete($key);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function resetCache() {
  }

  /**
   * {@inheritdoc}
   */
  public function getValuesSetDuringRequest(string $key): ?array {
    return NULL;
  }

  /**
   * Everything currently stored, for assertions.
   *
   * @return array<string, mixed>
   *   The store.
   */
  public function raw(): array {
    return $this->values;
  }

}
