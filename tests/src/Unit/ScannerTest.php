<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\State\StateInterface;
use Drupal\spamtroll\Service\ClientFactory;
use Drupal\spamtroll\Service\LogEntry;
use Drupal\spamtroll\Service\Logger as ScanLogger;
use Drupal\spamtroll\Service\Scanner;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Spamtroll\Sdk\Client;
use Spamtroll\Sdk\ClientConfig;
use Spamtroll\Sdk\Exception\ConnectionException;
use Spamtroll\Sdk\Http\HttpClientInterface;
use Spamtroll\Sdk\Http\HttpResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @covers \Drupal\spamtroll\Service\Scanner
 */
final class ScannerTest extends TestCase {

  /**
   * Builds a Scanner around a stub HTTP client returning the given payload.
   */
  private function buildScanner(
    HttpClientInterface $http,
    LoggerInterface $logger = new NullLogger(),
    float $spam_threshold = 0.7,
    float $suspicious_threshold = 0.4,
    string $action_blocked = 'block',
    string $action_suspicious = 'unpublish',
    string $api_key = 'test-key',
    ?ScanLogger $scan_logger = NULL,
  ): Scanner {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(static function (string $key) use (
      $api_key, $spam_threshold, $suspicious_threshold, $action_blocked, $action_suspicious,
    ) {
      return match ($key) {
        'api_key' => $api_key,
        'api_url' => 'https://api.spamtroll.io/api/v1',
        'timeout' => 5,
        'spam_threshold' => $spam_threshold,
        'suspicious_threshold' => $suspicious_threshold,
        'action_blocked' => $action_blocked,
        'action_suspicious' => $action_suspicious,
        default => NULL,
      };
    });

    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory->method('get')->with('spamtroll.settings')->willReturn($config);

    // ClientFactory cannot easily be mocked because it's final, so build
    // a real one that uses our HTTP stub.
    $client_factory = new ClientFactory($config_factory, $http);

    $scan_logger = $scan_logger ?? $this->buildStubLogger();

    $request_stack = new RequestStack();
    $request_stack->push(Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.7']));

    return new Scanner(
      $client_factory,
      $scan_logger,
      $config_factory,
      $logger,
      $request_stack,
      $this->createMock(StateInterface::class),
    );
  }

  /**
   * Fail open when api key missing.
   */
  public function testFailOpenWhenApiKeyMissing(): void {
    $http = new class() implements HttpClientInterface {
      /**
       * TRUE once send() was entered.
       */
      public bool $called = FALSE;

      /**
       * Send.
       */
      public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse {
        $this->called = TRUE;
        return new HttpResponse(200, '{}');
      }

    };

    $scanner = $this->buildScanner($http, api_key: '');
    $result = $scanner->checkComment('buy cheap pills now', 'spammer', 'spam@example.com');

    self::assertSame(Scanner::ACTION_ALLOW, $result->action);
    self::assertSame(Scanner::STATUS_SAFE, $result->status);
    self::assertFalse($http->called, 'HTTP must not be called without an API key.');
  }

  /**
   * Fail open on connection failure.
   */
  public function testFailOpenOnConnectionFailure(): void {
    $http = new class() implements HttpClientInterface {

      /**
       * Send.
       */
      public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse {
        throw ConnectionException::fromMessage('host unreachable');
      }

    };

    $scanner = $this->buildScanner($http);
    $result = $scanner->checkComment('hello world', 'alice', 'alice@example.com');

    self::assertSame(Scanner::ACTION_ALLOW, $result->action);
  }

  /**
   * Fail open on http500.
   */
  public function testFailOpenOnHttp500(): void {
    $http = new class() implements HttpClientInterface {

      /**
       * Send.
       */
      public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse {
        return new HttpResponse(500, '{"error":"boom"}');
      }

    };

    // The SDK retries on 5xx — eventually it raises a ServerException
    // (a SpamtrollException) which the scanner must swallow.
    $scanner = $this->buildScanner($http);
    $result = $scanner->checkComment('hello', 'alice', 'alice@example.com');

    self::assertSame(Scanner::ACTION_ALLOW, $result->action);
  }

  /**
   * High score maps to block.
   */
  public function testHighScoreMapsToBlock(): void {
    // Raw 25 / denominator 30 = 0.83 → above default 0.7 spam threshold.
    $http = $this->staticHttp([
      'success' => TRUE,
      'data' => [
        'status' => 'blocked',
        'spam_score' => 25,
        'symbols' => ['BAYES_99', 'URI_BL'],
      ],
    ]);

    $scan_logger = $this->buildStubLogger();

    $scanner = $this->buildScanner($http, scan_logger: $scan_logger);
    $result = $scanner->checkComment('payload', 'alice', 'alice@example.com');

    self::assertSame(Scanner::ACTION_BLOCK, $result->action);
    self::assertSame(Scanner::STATUS_BLOCKED, $result->status);
    self::assertGreaterThan(0.7, $result->score);

    self::assertCount(1, $scan_logger->entries);
    $entry = $scan_logger->entries[0];
    self::assertSame(Scanner::STATUS_BLOCKED, $entry->status);
    self::assertSame(Scanner::ACTION_BLOCK, $entry->action);
    self::assertSame('203.0.113.7', $entry->ip);
    self::assertSame(['BAYES_99', 'URI_BL'], $entry->symbols);
  }

  /**
   * Suspicious score maps to moderate.
   */
  public function testSuspiciousScoreMapsToModerate(): void {
    // Raw 15 / 30 = 0.5 → between 0.4 and 0.7 → suspicious.
    $http = $this->staticHttp([
      'success' => TRUE,
      'data' => [
        'status' => 'suspicious',
        'spam_score' => 15,
        'symbols' => ['MAYBE'],
      ],
    ]);

    $scanner = $this->buildScanner($http);
    $result = $scanner->checkComment('payload', 'alice', 'alice@example.com');

    self::assertSame(Scanner::ACTION_MODERATE, $result->action);
    self::assertSame(Scanner::STATUS_SUSPICIOUS, $result->status);
  }

  /**
   * Low score maps to allow.
   */
  public function testLowScoreMapsToAllow(): void {
    $http = $this->staticHttp([
      'success' => TRUE,
      'data' => [
        'status' => 'safe',
        'spam_score' => 1,
        'symbols' => [],
      ],
    ]);

    $scanner = $this->buildScanner($http);
    $result = $scanner->checkComment('payload', 'alice', 'alice@example.com');

    self::assertSame(Scanner::ACTION_ALLOW, $result->action);
    self::assertSame(Scanner::STATUS_SAFE, $result->status);
  }

  /**
   * Empty content skips http.
   */
  public function testEmptyContentSkipsHttp(): void {
    $http = new class() implements HttpClientInterface {
      /**
       * TRUE once send() was entered.
       */
      public bool $called = FALSE;

      /**
       * Send.
       */
      public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse {
        $this->called = TRUE;
        return new HttpResponse(200, '{}');
      }

    };

    $scanner = $this->buildScanner($http);
    $result = $scanner->checkComment('   ', 'alice', 'alice@example.com');

    self::assertSame(Scanner::ACTION_ALLOW, $result->action);
    self::assertFalse($http->called);
  }

  /**
   * Test connection reports success.
   */
  public function testTestConnectionReportsSuccess(): void {
    $http = $this->staticHttp(['success' => TRUE, 'data' => ['ok' => TRUE]]);
    $scanner = $this->buildScanner($http);
    self::assertTrue($scanner->testConnection());
  }

  /**
   * Test connection reports failure on network error.
   */
  public function testTestConnectionReportsFailureOnNetworkError(): void {
    $http = new class() implements HttpClientInterface {

      /**
       * Send.
       */
      public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse {
        throw ConnectionException::fromMessage('dns failure');
      }

    };
    $scanner = $this->buildScanner($http);
    self::assertFalse($scanner->testConnection());
  }

  /**
   * Test connection fails without api key.
   */
  public function testTestConnectionFailsWithoutApiKey(): void {
    $http = $this->staticHttp([]);
    $scanner = $this->buildScanner($http, api_key: '');
    self::assertFalse($scanner->testConnection());
  }

  /**
   * Smoke test: verify ClientFactory builds a real Client with our config.
   */
  public function testClientFactoryBuildsConfiguredClient(): void {
    $http = $this->staticHttp(['success' => TRUE, 'data' => ['status' => 'safe', 'spam_score' => 0]]);

    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnMap([
      ['api_key', 'k'],
      ['api_url', 'https://example.test/api/v1'],
      ['timeout', 7],
    ]);
    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')->willReturn($config);

    $client_factory = new ClientFactory($factory, $http);
    $client = $client_factory->create();

    self::assertInstanceOf(Client::class, $client);
    self::assertTrue($client->isConfigured());
    $config_obj = $client->getConfig();
    self::assertInstanceOf(ClientConfig::class, $config_obj);
    self::assertSame('https://example.test/api/v1', $config_obj->baseUrl);
    self::assertSame(7, $config_obj->timeout);
  }

  /**
   * Returns a stub Logger that records the entries handed to log().
   */
  private function buildStubLogger(): ScanLogger {
    return new class() extends ScanLogger {
      /** @var array<int, LogEntry> */
      public array $entries = [];

      public function __construct() {
        // Skip parent constructor; we don't need a real DB connection.
      }

      /**
       * Log.
       */
      public function log(LogEntry $entry): void {
        $this->entries[] = $entry;
      }

      /**
       * Cleanup.
       */
      public function cleanup(int $days): int {
        return 0;
      }

      /**
       * Recent.
       */
      public function recent(int $limit = 100): array {
        return [];
      }

    };
  }

  /**
   * Tiny helper: an HTTP client that always returns the JSON-encoded payload.
   *
   * @param array<string, mixed> $payload
   *   Body the stub should return.
   *
   * @return \Spamtroll\Sdk\Http\HttpClientInterface
   *   The stub client.
   */
  private function staticHttp(array $payload): HttpClientInterface {
    return new class($payload) implements HttpClientInterface {
      /** @var array<string, mixed> */
      private array $payload;

      /**
       * Constructs the stub.
       *
       * @param array<string, mixed> $payload
       *   Body the stub should return.
       */
      public function __construct(array $payload) {
        $this->payload = $payload;
      }

      /**
       * Send.
       */
      public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse {
        return new HttpResponse(200, (string) json_encode($this->payload));
      }

    };
  }

}
