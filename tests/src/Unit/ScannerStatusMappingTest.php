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
use Drupal\Tests\spamtroll\Support\ApiFixtures;
use Drupal\Tests\spamtroll\Support\ArrayState;
use Drupal\Tests\spamtroll\Support\RecordingHttpClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Spamtroll\Sdk\Http\HttpResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The backend's verdict decides, not a second opinion computed locally.
 *
 * The module used to throw the `status` field away and recompute the
 * decision from `spam_score`: normalise it as min(1.0, raw / 30) and compare
 * against local thresholds of 0.7 and 0.4. The backend's own thresholds are
 * 15.0 and 5.0 on the raw scale, so the two disagreed by 21.0 and 12.0
 * respectively — enough that content the backend had explicitly marked
 * `blocked` was merely held for moderation, and content marked `suspicious`
 * was let straight through.
 *
 * Worse, the disagreement was invisible to the operator. The backend lets a
 * plan override its spam threshold per platform, so an administrator could
 * lower it in the Spamtroll dashboard, watch the API start returning
 * `blocked`, and see the site carry on publishing.
 *
 * @covers \Drupal\spamtroll\Service\Scanner
 */
#[CoversClass(Scanner::class)]
final class ScannerStatusMappingTest extends TestCase {

  /**
   * Backend verdicts and the action they must produce.
   *
   * The scores are chosen to disagree with the old local thresholds, which
   * is the whole point: 16 normalises to 0.53 and used to fall short of
   * 0.7, and 8 normalises to 0.27 and used to fall short of 0.4.
   *
   * @return array<string, array{0: array<string, mixed>, 1: string, 2: float}>
   *   Rows of [response body, expected action, expected logged score].
   */
  public static function verdicts(): array {
    return [
      'blocked just over the backend threshold' => [
        ApiFixtures::verdictBody('blocked', 16.0, ['BAYES_99']),
        Scanner::ACTION_BLOCK,
        16.0,
      ],
      'blocked well over the backend threshold' => [
        ApiFixtures::verdictBody('blocked', 25.0, ['BAYES_99', 'URI_BL']),
        Scanner::ACTION_BLOCK,
        25.0,
      ],
      'suspicious' => [
        ApiFixtures::verdictBody('suspicious', 8.0, ['MAYBE']),
        Scanner::ACTION_MODERATE,
        8.0,
      ],
      'safe despite a high raw score' => [
        ApiFixtures::verdictBody('safe', 20.0),
        Scanner::ACTION_ALLOW,
        20.0,
      ],
      'no status field at all' => [
        ['success' => TRUE, 'data' => ['spam_score' => 25.0]],
        Scanner::ACTION_ALLOW,
        25.0,
      ],
      'a status this version has never heard of' => [
        ApiFixtures::verdictBody('quarantined', 25.0),
        Scanner::ACTION_ALLOW,
        25.0,
      ],
    ];
  }

  /**
   * The action follows the backend's status, whatever the score says.
   *
   * @param array<string, mixed> $body
   *   Response body.
   * @param string $expectedAction
   *   Action the module must take.
   * @param float $expectedScore
   *   Score the local log must record.
   */
  #[DataProvider('verdicts')]
  public function testActionFollowsBackendStatus(array $body, string $expectedAction, float $expectedScore): void {
    $log = $this->recordingScanLogger();
    $scanner = $this->buildScanner($body, $log);

    $result = $scanner->checkComment('payload', 'alice', 'alice@example.com');

    self::assertSame($expectedAction, $result->action);
  }

  /**
   * The local log keeps the raw score, on the same scale as the dashboard.
   *
   * Storing the normalised value made every row incomparable with the
   * thresholds an operator sets in the Spamtroll dashboard, and the column's
   * own description in hook_schema() claimed a 0.0-1.0 range that the
   * backend never uses.
   *
   * @param array<string, mixed> $body
   *   Response body.
   * @param string $expectedAction
   *   Unused here; the provider is shared.
   * @param float $expectedScore
   *   Score the local log must record.
   */
  #[DataProvider('verdicts')]
  public function testLogRecordsTheRawScore(array $body, string $expectedAction, float $expectedScore): void {
    $log = $this->recordingScanLogger();
    $scanner = $this->buildScanner($body, $log);

    $scanner->checkComment('payload', 'alice', 'alice@example.com');

    self::assertCount(1, $log->entries);
    self::assertSame($expectedScore, $log->entries[0]->score);
  }

  /**
   * The status the backend sent is what gets logged, verbatim.
   */
  public function testLogRecordsTheBackendStatus(): void {
    $log = $this->recordingScanLogger();
    $scanner = $this->buildScanner(ApiFixtures::verdictBody('blocked', 16.0), $log);

    $scanner->checkComment('payload', 'alice', 'alice@example.com');

    self::assertSame('blocked', $log->entries[0]->status);
  }

  /**
   * The two combinations the module used to get exactly backwards.
   *
   * Measured against the pre-fix code:
   *
   *   action_blocked = 'unpublish', verdict blocked
   *     -> action 'unpublish', isBlocked() false, isModerated() false
   *        so the caller did nothing and the spam was published
   *
   *   action_suspicious = 'allow', verdict suspicious
   *     -> action 'moderate', isModerated() true
   *        so a legitimate visitor's account was blocked
   *
   * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
   *   Rows of [status, action_blocked, action_suspicious, expected action].
   */
  public static function configuredActions(): array {
    return [
      'spam, held for moderation' => ['blocked', 'unpublish', 'unpublish', Scanner::ACTION_MODERATE],
      'spam, rejected' => ['blocked', 'block', 'unpublish', Scanner::ACTION_BLOCK],
      'spam, log only' => ['blocked', 'allow', 'unpublish', Scanner::ACTION_ALLOW],
      'suspicious, log only' => ['suspicious', 'block', 'allow', Scanner::ACTION_ALLOW],
      'suspicious, held' => ['suspicious', 'block', 'unpublish', Scanner::ACTION_MODERATE],
      'suspicious, rejected' => ['suspicious', 'unpublish', 'block', Scanner::ACTION_BLOCK],
    ];
  }

  /**
   * The configured action is the one that happens.
   *
   * @param string $status
   *   Verdict the API returns.
   * @param string $blocked
   *   Value of action_blocked.
   * @param string $suspicious
   *   Value of action_suspicious.
   * @param string $expected
   *   Action the module must take.
   */
  #[DataProvider('configuredActions')]
  public function testConfiguredActionIsTheOneTaken(string $status, string $blocked, string $suspicious, string $expected): void {
    $scanner = $this->buildScanner(
      ApiFixtures::verdictBody($status, 25.0),
      $this->recordingScanLogger(),
      $blocked,
      $suspicious,
    );

    $verdict = $scanner->checkComment('payload', 'alice', 'alice@example.com');

    self::assertSame($expected, $verdict->action);
    self::assertSame($expected === Scanner::ACTION_BLOCK, $verdict->isBlocked());
    self::assertSame($expected === Scanner::ACTION_MODERATE, $verdict->isModerated());
  }

  /**
   * Builds a scanner answering with the given body.
   *
   * @param array<string, mixed> $body
   *   Response body.
   * @param \Drupal\spamtroll\Service\Logger $log
   *   Local log double.
   * @param string $blocked
   *   Value of action_blocked.
   * @param string $suspicious
   *   Value of action_suspicious.
   *
   * @return \Drupal\spamtroll\Service\Scanner
   *   The scanner under test.
   */
  private function buildScanner(
    array $body,
    ScanLogger $log,
    string $blocked = 'block',
    string $suspicious = 'unpublish',
  ): Scanner {
    $http = new RecordingHttpClient([new HttpResponse(200, (string) json_encode($body))]);

    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(static fn (string $key): mixed => match ($key) {
      'api_key' => 'st_live_secret',
      'api_url' => 'https://api.spamtroll.io/api/v1',
      'timeout' => 3,
      'action_blocked' => $blocked,
      'action_suspicious' => $suspicious,
      default => NULL,
    });
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->with('spamtroll.settings')->willReturn($config);

    $requestStack = new RequestStack();
    $requestStack->push(Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.7']));

    $state = new ArrayState();

    return new Scanner(
      new ClientFactory($configFactory, $http),
      $log,
      $configFactory,
      new NullLogger(),
      $requestStack,
      $state,
      new CircuitBreaker($state),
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
