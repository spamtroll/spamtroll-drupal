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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The audit's fail-open matrix, as something that runs.
 *
 * The audit established the module's behaviour for every response shape the
 * backend produces by running a script once and writing the results into a
 * table. A table in a document cannot fail a build. This is the same matrix
 * with the two corrected rows — a `blocked` verdict at raw 16 must block, a
 * `suspicious` verdict at raw 8 must be held — expressed so that it does.
 *
 * Each row asserts four things, because "fails open" alone is too weak a
 * claim to protect anything:
 *
 *   1. scan() does not throw, whatever came back;
 *   2. the action matches the decision column;
 *   3. at most one HTTP request was made, which is the K2 regression guard;
 *   4. the recorded reason names the actual failure, so an operator reading
 *      the log can tell a revoked key from a network outage.
 *
 * @group spamtroll_failopen
 */
#[CoversClass(Scanner::class)]
#[Group('spamtroll_failopen')]
final class FailOpenMatrixTest extends TestCase {

  /**
   * Every row of the matrix.
   *
   * @return array<string, array{0: \Spamtroll\Sdk\Http\HttpResponse|\Throwable, 1: string, 2: string, 3: int}>
   *   Rows of [outcome, expected action, expected reason, max HTTP calls].
   */
  public static function matrix(): array {
    $rows = [];
    foreach (ApiFixtures::matrix() as $label => $row) {
      $rows[$label] = [$row['outcome'], $row['action'], $row['reason'], $row['maxCalls']];
    }
    return $rows;
  }

  /**
   * A response shape decides the action, the reason and the request count.
   *
   * @param \Spamtroll\Sdk\Http\HttpResponse|\Throwable $outcome
   *   What the transport does.
   * @param string $expectedAction
   *   Action the module must take.
   * @param string $expectedReason
   *   Reason the verdict must carry.
   * @param int $maxCalls
   *   Most HTTP requests the module may make.
   */
  #[DataProvider('matrix')]
  public function testMatrixRow(mixed $outcome, string $expectedAction, string $expectedReason, int $maxCalls): void {
    $http = new RecordingHttpClient([$outcome]);
    $scanner = $this->buildScanner($http);

    $verdict = $scanner->checkComment('buy cheap pills now', 'spammer', 'spam@example.com');

    self::assertSame($expectedAction, $verdict->action);
    self::assertSame($expectedReason, $verdict->reason);
    self::assertLessThanOrEqual(
      $maxCalls,
      $http->calls,
      sprintf('%d HTTP requests for one submission.', $http->calls),
    );
  }

  /**
   * No row of the matrix ever raises anything.
   *
   * Stated separately from the action assertion because a throw and a wrong
   * action are different failures: one loses the visitor's submission, the
   * other merely mishandles it.
   *
   * @param \Spamtroll\Sdk\Http\HttpResponse|\Throwable $outcome
   *   What the transport does.
   * @param string $expectedAction
   *   Unused; the provider is shared.
   * @param string $expectedReason
   *   Unused; the provider is shared.
   * @param int $maxCalls
   *   Unused; the provider is shared.
   */
  #[DataProvider('matrix')]
  public function testMatrixRowNeverThrows(mixed $outcome, string $expectedAction, string $expectedReason, int $maxCalls): void {
    $scanner = $this->buildScanner(new RecordingHttpClient([$outcome]));

    $verdict = $scanner->checkUserRegistration('spammer', 'spam@example.com');

    self::assertNotNull($verdict);
  }

  /**
   * Builds a scanner over the given transport with the shipped defaults.
   *
   * @param \Drupal\Tests\spamtroll\Support\RecordingHttpClient $http
   *   Transport double.
   *
   * @return \Drupal\spamtroll\Service\Scanner
   *   The scanner under test.
   */
  private function buildScanner(RecordingHttpClient $http): Scanner {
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

    $state = new ArrayState();

    return new Scanner(
      new ClientFactory($configFactory, $http),
      $this->silentScanLogger(),
      $configFactory,
      new NullLogger(),
      new RequestStack(),
      $state,
      new CircuitBreaker($state),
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

}
