<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Http\ClientFactory as DrupalClientFactory;
use Drupal\spamtroll\Service\ActionMap;
use Drupal\spamtroll\Service\CircuitBreaker;
use Drupal\spamtroll\Service\ClientFactory;
use Drupal\spamtroll\Service\DrupalHttpClient;
use Drupal\spamtroll\Service\LogEntry;
use Drupal\spamtroll\Service\Logger as ScanLogger;
use Drupal\spamtroll\Service\Scanner;
use Drupal\Tests\spamtroll\Support\ApiFixtures;
use Drupal\Tests\spamtroll\Support\ArrayState;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as Psr7Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * An unreachable API must cost the visitor seconds, not tens of seconds.
 *
 * The audit measured the worst case at 16.5 s: three SDK attempts, each
 * allowed the full 5 s timeout, with 0.5 s and 1.0 s of backoff in between.
 * All of it synchronous, inside hook_entity_presave(), inside the open
 * transaction of an entity save. The module was formally fail-open and
 * practically a denial of service — 16.5 s per registration exhausts the
 * database connection pool and pins every PHP-FPM worker.
 *
 * @group spamtroll_failopen
 */
#[CoversClass(Scanner::class)]
#[Group('spamtroll_failopen')]
final class ScannerLatencyTest extends TestCase {

  /**
   * Number of requests the transport was asked to make.
   */
  private int $attempts = 0;

  /**
   * A blackholed API is abandoned inside the configured budget.
   *
   * Each attempt burns more than the whole budget, so if the SDK still made
   * three of them the elapsed time would be at least three times over.
   */
  public function testWorstCaseStaysWithinTheBudget(): void {
    $scanner = $this->buildScanner(timeout: 2, sleepSeconds: 2.2);

    $started = hrtime(TRUE);
    $result = $scanner->checkComment('buy cheap pills', 'spammer', 'spam@example.com');
    $elapsed = (hrtime(TRUE) - $started) / 1_000_000_000;

    self::assertSame(Scanner::ACTION_ALLOW, $result->action);
    self::assertSame(1, $this->attempts, 'A synchronous scan must make exactly one attempt.');
    self::assertLessThan(
      3.0,
      $elapsed,
      sprintf('A 2 s budget must not turn into %.1f s of the visitor waiting.', $elapsed),
    );
  }

  /**
   * Once the circuit is open no further request leaves the site at all.
   */
  public function testOpenCircuitMakesNoRequests(): void {
    $state = new ArrayState();
    $breaker = new CircuitBreaker($state);
    $breaker->recordFailure(CircuitBreaker::KIND_RATE_LIMITED, 120);

    $scanner = $this->buildScanner(breaker: $breaker, state: $state);

    for ($i = 0; $i < 100; $i++) {
      $result = $scanner->checkComment('buy cheap pills ' . $i, 'spammer', 'spam@example.com');
      self::assertSame(Scanner::ACTION_ALLOW, $result->action);
    }

    self::assertSame(0, $this->attempts, 'An open circuit must not touch the network.');
  }

  /**
   * A 429 opens the circuit for as long as Retry-After asked.
   */
  public function testRateLimitOpensTheCircuitForTheRequestedTime(): void {
    $state = new ArrayState();
    $breaker = new CircuitBreaker($state);

    $scanner = $this->buildScanner(
      breaker: $breaker,
      state: $state,
      responses: [
        new Psr7Response(
          429,
          ['Retry-After' => '120', 'X-RateLimit-Limit' => '100', 'X-RateLimit-Remaining' => '0'],
          (string) json_encode(ApiFixtures::limiterBody()),
        ),
      ],
    );

    $result = $scanner->checkComment('buy cheap pills', 'spammer', 'spam@example.com');

    self::assertSame(Scanner::ACTION_ALLOW, $result->action);
    self::assertTrue($breaker->isOpen(), 'A 429 must stop the site feeding the limiter.');
    self::assertSame(CircuitBreaker::KIND_RATE_LIMITED, $breaker->reason());
    self::assertEqualsWithDelta(time() + 120, $breaker->openUntil(), 2.0);
  }

  /**
   * The quota reset time from a 402 body drives the cooldown.
   */
  public function testQuotaOpensTheCircuitUntilTheReportedReset(): void {
    $state = new ArrayState();
    $breaker = new CircuitBreaker($state);

    $body = ApiFixtures::quotaBody();
    $body['error']['usage']['reset_at'] = gmdate('Y-m-d\TH:i:s\Z', time() + 1800);

    $scanner = $this->buildScanner(
      breaker: $breaker,
      state: $state,
      responses: [new Psr7Response(402, [], (string) json_encode($body))],
    );

    $scanner->checkComment('buy cheap pills', 'spammer', 'spam@example.com');

    self::assertTrue($breaker->isOpen());
    self::assertSame(CircuitBreaker::KIND_QUOTA, $breaker->reason());
    self::assertEqualsWithDelta(time() + 1800, $breaker->openUntil(), 5.0);
  }

  /**
   * A rejected key opens the circuit and is timestamped for the status page.
   */
  public function testRejectedKeyOpensTheCircuit(): void {
    $state = new ArrayState();
    $breaker = new CircuitBreaker($state);

    $scanner = $this->buildScanner(
      breaker: $breaker,
      state: $state,
      responses: [new Psr7Response(401, [], (string) json_encode(ApiFixtures::envelope('UNAUTHORIZED', 'Invalid API key')))],
    );

    $result = $scanner->checkComment('buy cheap pills', 'spammer', 'spam@example.com');

    self::assertSame(Scanner::ACTION_ALLOW, $result->action);
    self::assertTrue($breaker->isOpen());
    self::assertSame(CircuitBreaker::KIND_AUTH, $breaker->reason());
    self::assertGreaterThan(0, $breaker->lastAuthFailure());
  }

  /**
   * Response headers survive the trip, which is what makes Retry-After usable.
   *
   * The SDK reduces a response to [success, code, decoded, error] and drops
   * the headers, so the adapter has to keep them itself.
   */
  public function testHeadersArePropagated(): void {
    $adapter = $this->buildAdapter([
      new Psr7Response(429, ['Retry-After' => '120', 'X-RateLimit-Limit' => '100'], '{}'),
    ]);

    $response = $adapter->send('POST', 'https://api.spamtroll.io/api/v1/scan/check', [], '{}', 3);

    self::assertSame('120', $adapter->getLastHeaders()['retry-after'] ?? NULL);
    self::assertSame('100', $adapter->getLastHeaders()['x-ratelimit-limit'] ?? NULL);
    self::assertSame('120', $response->headers['retry-after'] ?? NULL);
  }

  /**
   * Builds a Scanner over a real adapter and a sleeping transport.
   *
   * The adapter is the real DrupalHttpClient rather than a double, because
   * the timeout split and the deadline live in it and a double would assert
   * nothing about them.
   *
   * @param int $timeout
   *   Configured budget in seconds.
   * @param float $sleepSeconds
   *   Wall-clock time each attempt should consume.
   * @param \Drupal\spamtroll\Service\CircuitBreaker|null $breaker
   *   Breaker to use, or NULL for a fresh closed one.
   * @param \Drupal\Tests\spamtroll\Support\ArrayState|null $state
   *   Backing store, or NULL for a fresh one.
   * @param array<int, \GuzzleHttp\Psr7\Response>|null $responses
   *   Canned responses; NULL means "hang for $sleepSeconds, then time out".
   *
   * @return \Drupal\spamtroll\Service\Scanner
   *   The scanner under test.
   */
  private function buildScanner(
    int $timeout = 3,
    float $sleepSeconds = 0.0,
    ?CircuitBreaker $breaker = NULL,
    ?ArrayState $state = NULL,
    ?array $responses = NULL,
  ): Scanner {
    $state = $state ?? new ArrayState();
    $adapter = $this->buildAdapter($responses, $sleepSeconds);

    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(static fn (string $key): mixed => match ($key) {
      'api_key' => 'st_live_secret',
      'api_url' => 'https://api.spamtroll.io/api/v1',
      'timeout' => $timeout,
      'action_blocked' => 'block',
      'action_suspicious' => 'unpublish',
      default => NULL,
    });
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->with('spamtroll.settings')->willReturn($config);

    $requestStack = new RequestStack();
    $requestStack->push(Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.7']));

    return new Scanner(
      new ClientFactory($configFactory, $adapter),
      $this->silentScanLogger(),
      $configFactory,
      new NullLogger(),
      $requestStack,
      $state,
      $breaker ?? new CircuitBreaker($state),
      $adapter,
      new ActionMap($configFactory),
    );
  }

  /**
   * Builds the real adapter over a Guzzle handler under our control.
   *
   * @param array<int, \GuzzleHttp\Psr7\Response>|null $responses
   *   Canned responses, or NULL to hang.
   * @param float $sleepSeconds
   *   Time each call should consume.
   *
   * @return \Drupal\spamtroll\Service\DrupalHttpClient
   *   The adapter.
   */
  private function buildAdapter(?array $responses = NULL, float $sleepSeconds = 0.0): DrupalHttpClient {
    if ($responses !== NULL) {
      $handler = new MockHandler($responses);
      $stack = HandlerStack::create($handler);
      $counting = function (callable $next) {
        return function (RequestInterface $request, array $options) use ($next) {
          $this->attempts++;
          return $next($request, $options);
        };
      };
    }
    else {
      // A handler that burns wall-clock time and then reports a timeout,
      // which is what a blackholed host looks like from PHP.
      $stack = HandlerStack::create(function (RequestInterface $request, array $options) use ($sleepSeconds) {
        usleep((int) round($sleepSeconds * 1_000_000));
        return Create::rejectionFor(new ConnectException(
          sprintf('cURL error 28: Operation timed out after %d milliseconds', (int) round($sleepSeconds * 1000)),
          $request,
        ));
      });
      $counting = function (callable $next) {
        return function (RequestInterface $request, array $options) use ($next) {
          $this->attempts++;
          return $next($request, $options);
        };
      };
    }

    $stack->push($counting);
    $guzzle = new GuzzleClient(['handler' => $stack]);

    $factory = $this->getMockBuilder(DrupalClientFactory::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['fromOptions'])
      ->getMock();
    $factory->method('fromOptions')->willReturn($guzzle);

    return new DrupalHttpClient($factory, new NullLogger());
  }

  /**
   * A local log that swallows everything.
   */
  private function silentScanLogger(): ScanLogger {
    return new class() extends ScanLogger {

      /**
       * Skips the parent constructor; no database is needed here.
       */
      public function __construct() {}

      /**
       * {@inheritdoc}
       */
      public function log(LogEntry $entry): void {}

    };
  }

}
