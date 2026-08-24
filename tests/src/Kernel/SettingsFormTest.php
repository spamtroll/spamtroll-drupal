<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Kernel;

use Drupal\KernelTests\KernelTestBase;

/**
 * Verifies the settings config object loads with the shipped defaults.
 *
 * @group spamtroll
 */
final class SettingsFormTest extends KernelTestBase {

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
  }

  /**
   * Default config shipped.
   */
  public function testDefaultConfigShipped(): void {
    $config = $this->config('spamtroll.settings');
    self::assertSame('', $config->get('api_key'));
    self::assertSame('https://api.spamtroll.io/api/v1', $config->get('api_url'));
    self::assertSame(5, (int) $config->get('timeout'));
    self::assertSame(0.7, (float) $config->get('spam_threshold'));
    self::assertSame(0.4, (float) $config->get('suspicious_threshold'));
    self::assertTrue((bool) $config->get('check_comments'));
    self::assertTrue((bool) $config->get('check_user_register'));
    self::assertSame('block', $config->get('action_blocked'));
    self::assertSame('unpublish', $config->get('action_suspicious'));
    self::assertSame(30, (int) $config->get('log_retention_days'));
  }

}
