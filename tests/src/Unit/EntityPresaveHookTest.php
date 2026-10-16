<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\spamtroll\Hook\EntityPresaveHook;
use Drupal\spamtroll\Service\AccessBypass;
use Drupal\spamtroll\Service\ActionMap;
use Drupal\spamtroll\Service\CircuitBreaker;
use Drupal\spamtroll\Service\ClientFactory;
use Drupal\spamtroll\Service\LogEntry;
use Drupal\spamtroll\Service\Logger as ScanLogger;
use Drupal\spamtroll\Service\Scanner;
use Drupal\Tests\spamtroll\Support\ApiFixtures;
use Drupal\Tests\spamtroll\Support\ArrayState;
use Drupal\Tests\spamtroll\Support\FakePresaveComment;
use Drupal\Tests\spamtroll\Support\FakePresaveCommentWithoutAuthorEmail;
use Drupal\Tests\spamtroll\Support\FakePresaveUser;
use Drupal\Tests\spamtroll\Support\RecordingHttpClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * What the presave hook sends to the API and what it holds back.
 *
 * @covers \Drupal\spamtroll\Hook\EntityPresaveHook
 */
final class EntityPresaveHookTest extends TestCase {

  /**
   * Collected hook audit log entries, as [message, context] pairs.
   *
   * @var array<int, array{0: string, 1: array<string, mixed>}>
   */
  private array $notices = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The runner is itself a CLI process, which the bypass would skip.
    new Settings([AccessBypass::SCAN_CLI => TRUE]);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    // Settings is a process-wide singleton; see AccessBypassTest.
    new Settings([]);
    parent::tearDown();
  }

  /**
   * An anonymous comment is scanned with the submitter's own address.
   *
   * The owner of an anonymous comment is uid 0, whose user entity carries
   * no address — reading it first scanned every anonymous comment with an
   * empty email.
   */
  public function testAnonymousCommentSendsAuthorEmail(): void {
    $http = RecordingHttpClient::respondingWith(200, ApiFixtures::verdictBody('blocked', 16));
    $hook = $this->buildHook($http);
    $comment = new FakePresaveComment();
    $comment->authorName = 'Anonymous reader';
    $comment->authorEmail = 'anon@example.com';
    $comment->ownerEmail = '';

    $hook->handle($comment);

    self::assertTrue($comment->unpublished);
    $payload = $http->lastRequestPayload();
    self::assertIsArray($payload);
    self::assertSame('anon@example.com', $payload['email'] ?? NULL);
  }

  /**
   * An authenticated comment still uses the owner's address.
   *
   * Logged-in comments carry an empty mail field, so the owner address is
   * the fallback, not the other way round.
   */
  public function testAuthenticatedCommentFallsBackToOwnerEmail(): void {
    $http = RecordingHttpClient::respondingWith(200, ApiFixtures::verdictBody('blocked', 16));
    $hook = $this->buildHook($http);
    $comment = new FakePresaveComment();
    $comment->authorName = 'member';
    $comment->authorEmail = '';
    $comment->ownerEmail = 'member@example.com';

    $hook->handle($comment);

    $payload = $http->lastRequestPayload();
    self::assertIsArray($payload);
    self::assertSame('member@example.com', $payload['email'] ?? NULL);
  }

  /**
   * A comment without an author-email method still scans with the owner.
   *
   * The hook must not assume every comment implementation exposes the mail
   * field the same way.
   */
  public function testCommentWithoutAuthorEmailMethodUsesOwnerEmail(): void {
    $http = RecordingHttpClient::respondingWith(200, ApiFixtures::verdictBody('blocked', 16));
    $hook = $this->buildHook($http);
    $comment = new FakePresaveCommentWithoutAuthorEmail();
    $comment->authorName = 'member';
    $comment->ownerEmail = 'member@example.com';

    $hook->handle($comment);

    $payload = $http->lastRequestPayload();
    self::assertIsArray($payload);
    self::assertSame('member@example.com', $payload['email'] ?? NULL);
  }

  /**
   * Block and moderate hold a comment the same way, but say so differently.
   *
   * Unpublished is the moderation queue: presave exposes no stronger state,
   * so both actions converge there while the audit trail keeps them apart.
   */
  public function testBlockedAndModeratedCommentsShareTheHoldState(): void {
    $expectations = [
      'blocked' => 'spam',
      'suspicious' => 'suspicious',
    ];

    foreach ($expectations as $status => $kind) {
      $http = RecordingHttpClient::respondingWith(200, ApiFixtures::verdictBody($status, 16));
      $hook = $this->buildHook($http);
      $comment = new FakePresaveComment();
      $comment->authorName = 'Someone';
      $comment->authorEmail = 'someone@example.com';

      $this->notices = [];
      $hook->handle($comment);

      self::assertTrue($comment->unpublished, "A $status comment must be held.");
      self::assertCount(1, $this->notices, "A $status comment must leave exactly one audit entry.");
      self::assertSame($kind, $this->notices[0][1]['@kind'] ?? NULL);
    }
  }

  /**
   * Block and moderate hold a registration the same way, but say so too.
   *
   * Blocked is the only hold state a user entity has, so both actions
   * converge there while the audit trail keeps them apart.
   */
  public function testBlockedAndModeratedUsersShareTheHoldState(): void {
    $expectations = [
      'blocked' => 'spam',
      'suspicious' => 'suspicious',
    ];

    foreach ($expectations as $status => $kind) {
      $http = RecordingHttpClient::respondingWith(200, ApiFixtures::verdictBody($status, 16));
      $hook = $this->buildHook($http);
      $user = new FakePresaveUser();
      $user->accountName = 'new_visitor';
      $user->email = 'visitor@example.com';

      $this->notices = [];
      $hook->handle($user);

      self::assertTrue($user->blocked, "A $status registration must be held.");
      self::assertCount(1, $this->notices, "A $status registration must leave exactly one audit entry.");
      self::assertSame($kind, $this->notices[0][1]['@kind'] ?? NULL);
    }
  }

  /**
   * Builds the hook around a scanner wired to the given transport.
   *
   * @param \Drupal\Tests\spamtroll\Support\RecordingHttpClient $http
   *   Transport serving the canned verdict.
   *
   * @return \Drupal\spamtroll\Hook\EntityPresaveHook
   *   The hook under test.
   */
  private function buildHook(RecordingHttpClient $http): EntityPresaveHook {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(static fn (string $key): mixed => match ($key) {
      'api_key' => 'test-key',
      'api_url' => 'https://api.spamtroll.io/api/v1',
      'timeout' => 5,
      'check_user_register' => TRUE,
      'check_comments' => TRUE,
      'action_blocked' => 'block',
      'action_suspicious' => 'unpublish',
      default => NULL,
    });
    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory->method('get')->with('spamtroll.settings')->willReturn($config);

    $request_stack = new RequestStack();
    $request_stack->push(Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.7']));

    $scanner = new Scanner(
      new ClientFactory($config_factory, $http),
      $this->buildStubLogger(),
      $config_factory,
      new NullLogger(),
      $request_stack,
      $this->createMock(StateInterface::class),
      new CircuitBreaker(new ArrayState()),
      $http,
      new ActionMap($config_factory),
    );

    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('hasPermission')->willReturn(FALSE);

    $logger = $this->createMock(LoggerInterface::class);
    $logger->method('notice')->willReturnCallback(
      /**
       * Records the audit entry.
       */
      function (string $message, array $context = []): void {
        $this->notices[] = [$message, $context];
      }
    );

    return new EntityPresaveHook($scanner, $config_factory, $logger, new AccessBypass($account));
  }

  /**
   * A scan logger that swallows the entries.
   *
   * @return \Drupal\spamtroll\Service\Logger
   *   The stub logger.
   */
  private function buildStubLogger(): ScanLogger {
    return new class() extends ScanLogger {

      /**
       * Constructs a stub logger.
       */
      public function __construct() {}

      /**
       * Swallows the entry.
       */
      public function log(LogEntry $entry): void {}

    };
  }

}
