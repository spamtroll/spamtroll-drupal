<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\spamtroll\Support\ApiFixtures;
use Drupal\Tests\spamtroll\Support\RecordingHttpClient;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Spamtroll\Sdk\Http\HttpResponse;

/**
 * Content whose provenance already answers the question is not asked about.
 *
 * These run against real accounts and the real container, because the thing
 * being tested is who the current user is — which a unit test can only
 * assert about a mock of its own making.
 *
 * @group spamtroll
 */
final class BypassTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var array<int, string>
   */
  protected static $modules = ['system', 'user', 'spamtroll'];

  /**
   * The transport the module is wired to.
   */
  private RecordingHttpClient $http;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installSchema('spamtroll', ['spamtroll_log']);
    $this->installConfig(['spamtroll']);

    $this->config('spamtroll.settings')->set('api_key', 'st_live_secret')->save();

    // The test runner is a CLI process and the module skips CLI work by
    // default, so without this every assertion below would pass for the
    // wrong reason.
    $this->setSetting('spamtroll_scan_cli', TRUE);

    $this->http = new RecordingHttpClient([
      new HttpResponse(200, (string) json_encode(ApiFixtures::verdictBody('blocked', 25.0))),
    ]);
    $this->container->set('spamtroll.http_client', $this->http);
  }

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);

    // Keep the services that depend on the transport out of the compiled
    // container's shared instances, so replacing it in setUp() is honoured.
    foreach (['spamtroll.client_factory', 'spamtroll.scanner', 'spamtroll.entity_presave_hook'] as $id) {
      if ($container->hasDefinition($id)) {
        $definition = $container->getDefinition($id);
        $definition->setShared(FALSE);
      }
    }
  }

  /**
   * An ordinary registration is screened and acted upon.
   *
   * This is the control: without it, every other assertion here would also
   * hold for a module that had simply stopped working.
   */
  public function testOrdinaryRegistrationIsScanned(): void {
    $user = User::create(['name' => 'visitor', 'mail' => 'visitor@example.com', 'status' => 1]);
    $user->save();

    self::assertSame(1, $this->http->calls, 'A plain registration must be scanned.');
    self::assertFalse($user->isActive(), 'A blocked verdict must block the account.');
  }

  /**
   * An administrator creating an account does not spend a scan on it.
   */
  public function testAdministratorIsNotScanned(): void {
    $this->becomeUserWithPermissions(['administer users']);

    $user = User::create(['name' => 'colleague', 'mail' => 'colleague@example.com', 'status' => 1]);
    $user->save();

    self::assertSame(0, $this->http->calls, 'An account created by an administrator must not be scanned.');
    self::assertTrue($user->isActive(), 'And it must certainly not be blocked.');
  }

  /**
   * The bypass permission exempts whoever holds it.
   */
  public function testBypassPermissionIsHonoured(): void {
    $this->becomeUserWithPermissions(['bypass spamtroll']);

    $user = User::create(['name' => 'editor_created', 'mail' => 'ed@example.com', 'status' => 1]);
    $user->save();

    self::assertSame(0, $this->http->calls);
    self::assertTrue($user->isActive());
  }

  /**
   * The settings.php killswitch stops scanning without uninstalling anything.
   */
  public function testKillswitchStopsScanning(): void {
    $this->setSetting('spamtroll_disabled', TRUE);

    $user = User::create(['name' => 'visitor2', 'mail' => 'visitor2@example.com', 'status' => 1]);
    $user->save();

    self::assertSame(0, $this->http->calls);
    self::assertTrue($user->isActive());
  }

  /**
   * Becomes a user holding exactly the listed permissions.
   *
   * @param array<int, string> $permissions
   *   Permissions to grant.
   */
  private function becomeUserWithPermissions(array $permissions): void {
    $role = Role::create(['id' => 'trusted', 'label' => 'Trusted']);
    foreach ($permissions as $permission) {
      $role->grantPermission($permission);
    }
    $role->save();

    $account = User::create([
      'name' => 'staff',
      'mail' => 'staff@example.com',
      'status' => 1,
      'roles' => ['trusted'],
    ]);
    $account->save();

    // Creating that account went through the hook too; only what happens
    // afterwards is the subject.
    $this->http->calls = 0;

    $this->container->get('current_user')->setAccount($account);
  }

}
