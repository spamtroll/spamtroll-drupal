<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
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
use GuzzleHttp\Psr7\Exception\MalformedUriException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Spamtroll\Sdk\Exception\AuthenticationException;
use Spamtroll\Sdk\Exception\ConnectionException;
use Spamtroll\Sdk\Exception\NotConfiguredException;
use Spamtroll\Sdk\Exception\ServerException;
use Spamtroll\Sdk\Exception\SpamtrollException;
use Spamtroll\Sdk\Exception\TimeoutException;
use Spamtroll\Sdk\Http\HttpResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The scanner must never throw, whatever the failure and wherever it starts.
 *
 * The presave hook runs inside the transaction opened by
 * SqlContentEntityStorage::save(). Verified in Drupal 10.5.10 and 11.4.5:
 * EntityStorageBase::doPreSave() calls invokeHook('presave'), and save()
 * wraps the whole thing in `try { … } catch (\Exception) { rollBack();
 * throw new EntityStorageException(); }`. Anything escaping this class
 * therefore does not merely get logged — it destroys the registration or
 * the comment the visitor just submitted. \Error is not even caught there,
 * so it takes the transaction down through the destructor.
 *
 * The provider deliberately mixes three families:
 *  - SDK exceptions, which the pre-fix code already handled;
 *  - MalformedUriException, which Guzzle raises for a URL like "http://" and
 *    which does NOT implement GuzzleException (it extends
 *    \InvalidArgumentException), so it slipped through every catch in the
 *    chain — this is the exact vector the audit measured;
 *  - plain \Error descendants, which no `catch (\Exception)` anywhere in the
 *    chain, including core's own, will stop.
 *
 * And three origins, because a catch around the HTTP call alone is not
 * enough: the pre-fix code reached Drupal state and the log table outside
 * any try block at all.
 */
#[CoversClass(Scanner::class)]
#[Group('spamtroll_failopen')]
final class ScannerNeverThrowsTest extends TestCase {

  /**
   * Every throwable the scanner could plausibly meet.
   *
   * @return array<string, array{0: \Throwable}>
   *   Named rows for the data provider.
   */
  public static function throwables(): array {
    return [
      'MalformedUriException (not a GuzzleException)' => [new MalformedUriException('Malformed URI: http://')],
      'RuntimeException' => [new \RuntimeException('boom')],
      'TypeError' => [new \TypeError('Argument #1 must be of type string')],
      'ArgumentCountError' => [new \ArgumentCountError('Too few arguments')],
      'Error' => [new \Error('fatal')],
      'DivisionByZeroError' => [new \DivisionByZeroError('Division by zero')],
      'SpamtrollException' => [new SpamtrollException('sdk failure', 0)],
      'ConnectionException' => [ConnectionException::fromMessage('connection refused')],
      'TimeoutException' => [TimeoutException::afterSeconds(3)],
      'ServerException' => [new ServerException('Scan failed', 500)],
      'AuthenticationException' => [AuthenticationException::invalidApiKey()],
      'NotConfiguredException' => [NotConfiguredException::create()],
    ];
  }

  /**
   * A throwable raised by the HTTP transport never escapes the scanner.
   */
  #[DataProvider('throwables')]
  public function testTransportThrowableIsContained(\Throwable $error): void {
    $scanner = $this->buildScanner(http: RecordingHttpClient::throwing($error));

    $result = $scanner->checkComment('buy cheap pills', 'spammer', 'spam@example.com');

    self::assertSame(Scanner::ACTION_ALLOW, $result->action);
  }

  /**
   * A throwable raised while writing the local log never escapes.
   *
   * Logger::log() sat outside the try block, and its own catch only covered
   * DatabaseException — so an unwrapped \PDOException, or an
   * \InvalidArgumentException from the query builder after a half-applied
   * hook_update_N, aborted the entity save on a scan that had already
   * succeeded.
   */
  #[DataProvider('throwables')]
  public function testLogWriteThrowableIsContained(\Throwable $error): void {
    $scanner = $this->buildScanner(
      http: new RecordingHttpClient([
        new HttpResponse(200, (string) json_encode(ApiFixtures::verdictBody('safe', 1.0))),
      ]),
      scanLogger: $this->throwingScanLogger($error),
    );

    $result = $scanner->checkComment('hello world', 'alice', 'alice@example.com');

    self::assertSame(Scanner::ACTION_ALLOW, $result->action);
  }

  /**
   * The quota bookkeeping on HTTP 402 never escapes either.
   *
   * The quota bookkeeping reached Drupal state directly and statically,
   * outside the try block, so a write failure in the key-value store cost the
   * visitor their comment for the sole reason that the site had run out of
   * billing quota — the one moment when letting content through matters most.
   *
   * @param \Throwable $error
   *   Throwable the state write should raise.
   */
  #[DataProvider('throwables')]
  public function testQuotaBookkeepingThrowableIsContained(\Throwable $error): void {
    $state = $this->createMock(StateInterface::class);
    $state->method('get')->willReturn([]);
    $state->method('set')->willThrowException(
      $error instanceof \Exception ? $error : new \RuntimeException('state write failed', 0, $error),
    );

    $scanner = $this->buildScanner(
      http: new RecordingHttpClient([
        new HttpResponse(402, (string) json_encode(ApiFixtures::quotaBody())),
      ]),
      state: $state,
    );

    $result = $scanner->checkComment('hello world', 'alice', 'alice@example.com');

    self::assertSame(Scanner::ACTION_ALLOW, $result->action);
  }

  /**
   * A registration is contained on exactly the same terms as a comment.
   */
  #[DataProvider('throwables')]
  public function testRegistrationThrowableIsContained(\Throwable $error): void {
    $scanner = $this->buildScanner(http: RecordingHttpClient::throwing($error));

    $result = $scanner->checkUserRegistration('spammer', 'spam@example.com');

    self::assertSame(Scanner::ACTION_ALLOW, $result->action);
  }

  /**
   * An api_url that is not a URL is treated as "not configured", not as spam.
   *
   * The settings form validates the field with '#type' => 'url', but the
   * config value is reachable through drush cset, a config import and a
   * settings.php override, none of which go through the form. ClientConfig
   * only rtrim()s it, so "http://" reaches Guzzle and raises
   * MalformedUriException.
   */
  public function testMalformedApiUrlDoesNotReachTheTransport(): void {
    $http = new RecordingHttpClient();
    $scanner = $this->buildScanner(http: $http, apiUrl: 'http://');

    $result = $scanner->checkComment('hello world', 'alice', 'alice@example.com');

    self::assertSame(Scanner::ACTION_ALLOW, $result->action);
    self::assertSame(0, $http->calls, 'A malformed base URL must short-circuit before the transport.');
  }

  /**
   * Builds a Scanner wired to the given doubles.
   *
   * @param \Drupal\Tests\spamtroll\Support\RecordingHttpClient $http
   *   Transport double.
   * @param \Drupal\spamtroll\Service\Logger|null $scanLogger
   *   Local log double, or NULL for a silent one.
   * @param string $apiUrl
   *   Configured API base URL.
   * @param \Drupal\Core\State\StateInterface|null $state
   *   Key-value state double, or NULL for a silent one.
   *
   * @return \Drupal\spamtroll\Service\Scanner
   *   The scanner under test.
   */
  private function buildScanner(
    RecordingHttpClient $http,
    ?ScanLogger $scanLogger = NULL,
    string $apiUrl = 'https://api.spamtroll.io/api/v1',
    ?StateInterface $state = NULL,
  ): Scanner {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(static fn (string $key): mixed => match ($key) {
      'api_key' => 'test-key',
      'api_url' => $apiUrl,
      'timeout' => 3,
      'action_blocked' => 'block',
      'action_suspicious' => 'unpublish',
      default => NULL,
    });

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->with('spamtroll.settings')->willReturn($config);

    $requestStack = new RequestStack();
    $requestStack->push(Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.7']));

    return new Scanner(
      new ClientFactory($configFactory, $http),
      $scanLogger ?? $this->silentScanLogger(),
      $configFactory,
      new NullLogger(),
      $requestStack,
      $state ?? $this->createMock(StateInterface::class),
      new CircuitBreaker(new ArrayState()),
      $http,
      new ActionMap($configFactory),
    );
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

  /**
   * A local log that fails the way a broken schema would.
   */
  private function throwingScanLogger(\Throwable $error): ScanLogger {
    return new class($error) extends ScanLogger {

      /**
       * Constructs the double.
       *
       * @param \Throwable $error
       *   Throwable to raise from log().
       */
      public function __construct(private readonly \Throwable $error) {}

      /**
       * {@inheritdoc}
       */
      public function log(LogEntry $entry): void {
        throw $this->error;
      }

    };
  }

}
