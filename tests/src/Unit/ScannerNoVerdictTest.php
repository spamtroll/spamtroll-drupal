<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\spamtroll\Service\ActionMap;
use Drupal\spamtroll\Service\CircuitBreaker;
use Drupal\spamtroll\Service\ClientFactory;
use Drupal\spamtroll\Service\LogEntry;
use Drupal\spamtroll\Service\Logger as ScanLogger;
use Drupal\spamtroll\Service\Scanner;
use Drupal\spamtroll\Service\Verdict;
use Drupal\Tests\spamtroll\Support\ArrayState;
use Drupal\Tests\spamtroll\Support\RecordingHttpClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Spamtroll\Sdk\Http\HttpResponse;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * A 200 response with no verdict is not a successful scan.
 *
 * A captive portal, WAF or misrouted proxy answers 200 with HTML or an empty
 * body. The SDK decodes that to an empty payload and getStatus() falls back
 * to `safe`, so treating success as a verdict recorded "scanned, safe",
 * reset the circuit breaker and wrote a clean row for content nobody
 * scanned. It must fail open like every other failure, without the success
 * bookkeeping.
 *
 * @group spamtroll_failopen
 *
 * @covers \Drupal\spamtroll\Service\Scanner
 */
final class ScannerNoVerdictTest extends TestCase {

  /**
   * Response shapes that carry no verdict.
   *
   * @return array<string, array{0: \Spamtroll\Sdk\Http\HttpResponse}>
   *   Named HTTP responses.
   */
  public static function noVerdictResponses(): array {
    return [
      'empty body' => [new HttpResponse(200, '')],
      'HTML captive portal' => [new HttpResponse(200, '<html><body>captive portal</body></html>')],
      'JSON with an empty data object' => [new HttpResponse(200, '{"success":true,"data":{}}')],
    ];
  }

  /**
   * No verdict fails open, logs a warning and leaves no scan row.
   *
   * @param \Spamtroll\Sdk\Http\HttpResponse $response
   *   Response returned by the API.
   *
   * @dataProvider noVerdictResponses
   */
  public function testNoVerdictIsNotScanned(HttpResponse $response): void {
    $state = new ArrayState();
    $breaker = new CircuitBreaker($state);
    // Two transport blips are already on record: a bogus success would clear
    // them, while counting this as a failure opens the circuit.
    $breaker->recordFailure(CircuitBreaker::KIND_TRANSPORT);
    $breaker->recordFailure(CircuitBreaker::KIND_TRANSPORT);
    self::assertFalse($breaker->isOpen());

    $log = $this->recordingScanLogger();
    $warnings = [];
    $logger = $this->createMock(LoggerInterface::class);
    $logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
      $warnings[] = $message;
    });

    $http = new RecordingHttpClient([$response]);
    $scanner = $this->buildScanner($http, $log, $logger, $breaker, $state);
    $verdict = $scanner->checkComment('payload', 'alice', 'alice@example.com');

    self::assertSame(Scanner::ACTION_ALLOW, $verdict->action);
    self::assertSame(Verdict::REASON_NO_VERDICT, $verdict->reason);
    self::assertTrue($verdict->wasSkipped());
    self::assertSame([], $log->entries, 'A scan that produced no verdict must not be logged as scanned.');
    self::assertNotEmpty($warnings);
    self::assertStringContainsString('without a verdict', $warnings[0]);
    self::assertTrue($breaker->isOpen(), 'A 200 without a verdict counts as a failure, not a success.');
    self::assertSame(CircuitBreaker::KIND_TRANSPORT, $breaker->reason());
  }

  /**
   * Builds a Scanner wired to the given doubles.
   *
   * @param \Drupal\Tests\spamtroll\Support\RecordingHttpClient $http
   *   Transport double.
   * @param \Drupal\spamtroll\Service\Logger $log
   *   Local scan log double.
   * @param \Psr\Log\LoggerInterface $logger
   *   Watchdog logger double.
   * @param \Drupal\spamtroll\Service\CircuitBreaker $breaker
   *   Circuit breaker under test.
   * @param \Drupal\Tests\spamtroll\Support\ArrayState $state
   *   Shared breaker state.
   *
   * @return \Drupal\spamtroll\Service\Scanner
   *   The scanner under test.
   */
  private function buildScanner(
    RecordingHttpClient $http,
    ScanLogger $log,
    LoggerInterface $logger,
    CircuitBreaker $breaker,
    ArrayState $state,
  ): Scanner {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(static fn (string $key): mixed => match ($key) {
      'api_key' => 'st_live_secret',
      'api_url' => 'https://api.spamtroll.io/api/v1',
      'timeout' => 3,
      'action_blocked' => 'block',
      'action_suspicious' => 'unpublish',
      default => NULL,
    });
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->with('spamtroll.settings')->willReturn($config);

    return new Scanner(
      new ClientFactory($configFactory, $http),
      $log,
      $configFactory,
      $logger,
      new RequestStack(),
      $state,
      $breaker,
      $http,
      new ActionMap($configFactory),
    );
  }

  /**
   * A local log that keeps what it was handed.
   */
  private function recordingScanLogger(): ScanLogger {
    return new class() extends ScanLogger {

      /**
       * Rows handed to log().
       *
       * @var array<int, \Drupal\spamtroll\Service\LogEntry>
       */
      public array $entries = [];

      /**
       * Skips the parent constructor; no database is needed here.
       */
      public function __construct() {}

      /**
       * {@inheritdoc}
       */
      public function log(LogEntry $entry): void {
        $this->entries[] = $entry;
      }

    };
  }

}
