<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;

/**
 * A missing service must not take the site's registration form with it.
 *
 * This is the case a catch inside Scanner can never cover, and it is why the
 * guard has to live in the procedural hook rather than only in the service.
 * spamtroll_entity_presave() resolves 'spamtroll.entity_presave_hook' from
 * the container before any of the module's own code runs. If the service has
 * been renamed by a hook_update_N that half-applied, or services.yml has
 * drifted from the constructor it wires, the container raises
 * ServiceNotFoundException or ArgumentCountError at that line — outside every
 * try block the service layer could possibly own.
 *
 * @group spamtroll
 * @group spamtroll_failopen
 */
final class PresaveContainerFailureTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var array<int, string>
   */
  protected static $modules = ['system', 'user', 'spamtroll'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installSchema('spamtroll', ['spamtroll_log']);
    $this->installConfig(['spamtroll']);
  }

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);

    if ($container->hasDefinition('spamtroll.entity_presave_hook')) {
      $container->removeDefinition('spamtroll.entity_presave_hook');
    }
  }

  /**
   * Registration completes even with the hook service gone from the container.
   */
  public function testRegistrationSurvivesMissingService(): void {
    self::assertFalse(
      $this->container->has('spamtroll.entity_presave_hook'),
      'The test only proves anything while the service really is absent.',
    );

    $user = User::create([
      'name' => 'visitor_without_a_service',
      'mail' => 'noservice@example.com',
      'status' => 1,
    ]);

    $user->save();

    self::assertNotNull($user->id());
    self::assertTrue($user->isActive());
  }

}
