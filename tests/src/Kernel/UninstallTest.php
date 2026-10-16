<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Kernel;

use Drupal\KernelTests\KernelTestBase;

/**
 * Uninstall leaves no state behind.
 *
 * State is the module's scratchpad: uninstall removes the configuration and
 * the schema-defined tables by itself, but the circuit record, the
 * auth-failure timestamp and the quota counts would otherwise orphan.
 *
 * @group spamtroll
 */
final class UninstallTest extends KernelTestBase {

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

    $this->installConfig(['spamtroll']);
    require_once $this->root . '/' . $this->container->get('extension.list.module')->getPath('spamtroll') . '/spamtroll.install';
  }

  /**
   * Every spamtroll state key is gone after uninstall.
   */
  public function testUninstallRemovesAllStateKeys(): void {
    $state = $this->container->get('state');
    $state->set('spamtroll.circuit', ['kind' => 'auth', 'open_until' => 1787572800]);
    $state->set('spamtroll.last_auth_failure', 1787572800);
    $state->set('spamtroll.quota_skipped_log', ['days' => ['2026-10-16' => 3]]);

    spamtroll_uninstall();

    self::assertNull($state->get('spamtroll.circuit'));
    self::assertNull($state->get('spamtroll.last_auth_failure'));
    self::assertNull($state->get('spamtroll.quota_skipped_log'));
  }

  /**
   * Running it twice is harmless.
   */
  public function testUninstallIsIdempotent(): void {
    spamtroll_uninstall();
    spamtroll_uninstall();

    self::assertNull($this->container->get('state')->get('spamtroll.circuit'));
  }

}
