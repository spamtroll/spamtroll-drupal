<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Unit;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Site\Settings;
use Drupal\spamtroll\Service\AccessBypass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Some content does not need to be asked about.
 *
 * @covers \Drupal\spamtroll\Service\AccessBypass
 */
#[CoversClass(AccessBypass::class)]
final class AccessBypassTest extends TestCase {

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    // Settings is a process-wide singleton, so a test that changes it has to
    // put it back or the next one inherits a switched-off module.
    new Settings([]);
    parent::tearDown();
  }

  /**
   * Permissions that exempt their holder, per entity type.
   *
   * @return array<string, array{0: string, 1: string}>
   *   Rows of [entity type, permission].
   */
  public static function trustedPermissions(): array {
    return [
      'user + administer users' => ['user', 'administer users'],
      'user + bypass spamtroll' => ['user', 'bypass spamtroll'],
      'comment + administer comments' => ['comment', 'administer comments'],
      'comment + skip comment approval' => ['comment', 'skip comment approval'],
      'comment + bypass spamtroll' => ['comment', 'bypass spamtroll'],
    ];
  }

  /**
   * Someone already trusted with the entity type is not screened.
   */
  #[DataProvider('trustedPermissions')]
  public function testTrustedPermissionsBypass(string $entityType, string $permission): void {
    $this->pretendThisIsWebRequest();
    $bypass = new AccessBypass($this->accountWith([$permission]));

    self::assertTrue($bypass->applies($entityType));
  }

  /**
   * An ordinary visitor is screened.
   */
  public function testAnonymousVisitorIsScanned(): void {
    $this->pretendThisIsWebRequest();
    $bypass = new AccessBypass($this->accountWith([]));

    self::assertFalse($bypass->applies('user'));
    self::assertFalse($bypass->applies('comment'));
  }

  /**
   * A permission over one entity type does not exempt another.
   */
  public function testPermissionsDoNotCrossEntityTypes(): void {
    $this->pretendThisIsWebRequest();

    self::assertFalse((new AccessBypass($this->accountWith(['administer comments'])))->applies('user'));
    self::assertFalse((new AccessBypass($this->accountWith(['administer users'])))->applies('comment'));
  }

  /**
   * An entity type the module does not screen is left alone.
   */
  public function testUnknownEntityTypeIsNotBypassedByPermission(): void {
    $this->pretendThisIsWebRequest();
    $bypass = new AccessBypass($this->accountWith(['administer users']));

    self::assertFalse($bypass->applies('node'));
  }

  /**
   * The settings.php killswitch stops everything.
   *
   * The point of putting it in settings.php rather than in configuration is
   * that it works when the database is the problem, and that it cannot be
   * exported into config/sync and applied to another environment by accident.
   */
  public function testKillswitchStopsEverything(): void {
    new Settings([AccessBypass::KILLSWITCH => TRUE]);
    $bypass = new AccessBypass($this->accountWith([]));

    self::assertTrue($bypass->applies('user'));
    self::assertTrue($bypass->applies('comment'));
  }

  /**
   * Whether CLI work is scanned is decided in settings.php.
   *
   * The default is not to scan. A migration of ten thousand accounts would
   * otherwise become ten thousand synchronous requests, exceed the 100/min
   * rate limit within seconds, exhaust the daily plan quota, and leave the
   * site's real traffic unscanned for the rest of the day — the opposite of
   * what scanning the import was meant to achieve.
   */
  public function testCliIsSkippedUnlessOptedIn(): void {
    if (PHP_SAPI !== 'cli') {
      self::markTestSkipped('This assertion only means anything under the CLI SAPI.');
    }

    new Settings([]);
    self::assertTrue((new AccessBypass($this->accountWith([])))->applies('user'));

    new Settings([AccessBypass::SCAN_CLI => TRUE]);
    self::assertFalse((new AccessBypass($this->accountWith([])))->applies('user'));
  }

  /**
   * Neutralises the CLI arm so the permission logic is what is measured.
   *
   * The test runner is itself a CLI process, so without this every
   * assertion about permissions would pass for the wrong reason.
   */
  private function pretendThisIsWebRequest(): void {
    new Settings([AccessBypass::SCAN_CLI => TRUE]);
  }

  /**
   * Builds an account holding exactly the listed permissions.
   *
   * @param array<int, string> $permissions
   *   Permissions the account has.
   *
   * @return \Drupal\Core\Session\AccountProxyInterface
   *   The account double.
   */
  private function accountWith(array $permissions): AccountProxyInterface {
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('hasPermission')->willReturnCallback(
      static fn (string $permission): bool => in_array($permission, $permissions, TRUE),
    );

    return $account;
  }

}
