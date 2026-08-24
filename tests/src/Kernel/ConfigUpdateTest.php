<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Kernel;

use Drupal\KernelTests\KernelTestBase;

/**
 * The update hooks have to run against a site that predates them.
 *
 * @group spamtroll
 */
final class ConfigUpdateTest extends KernelTestBase {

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
   * A timeout beyond the new ceiling is brought down to it.
   */
  public function testUpdate10001ClampsAnOversizedTimeout(): void {
    $this->config('spamtroll.settings')->set('timeout', 45)->save();

    $message = spamtroll_update_10001();

    self::assertSame(10, (int) $this->config('spamtroll.settings')->get('timeout'));
    self::assertStringContainsString('45', $message);
  }

  /**
   * A timeout already within range is left exactly as the operator set it.
   */
  public function testUpdate10001LeavesAnAcceptableTimeoutAlone(): void {
    $this->config('spamtroll.settings')->set('timeout', 5)->save();

    spamtroll_update_10001();

    self::assertSame(5, (int) $this->config('spamtroll.settings')->get('timeout'));
  }

  /**
   * The local thresholds are removed and the message names their old values.
   *
   * Sites that had tuned these deliberately need to know the tuning is gone
   * and where it moved to, which is why the message is not generic.
   */
  public function testUpdate10002RemovesThresholds(): void {
    $this->writeLegacyThresholds(0.9, 0.6);

    $message = spamtroll_update_10002();

    $config = $this->config('spamtroll.settings');
    self::assertNull($config->get('spam_threshold'));
    self::assertNull($config->get('suspicious_threshold'));
    self::assertStringContainsString('0.9', $message);
    self::assertStringContainsString('0.6', $message);
  }

  /**
   * Writes the pre-update shape of the config object.
   *
   * It has to go through the raw storage: the keys have already been
   * dropped from the schema, and KernelTestBase validates every save
   * against it, so Config::save() would refuse to produce the very state
   * the update hook exists to clean up.
   *
   * @param float $spam
   *   Legacy spam threshold.
   * @param float $suspicious
   *   Legacy suspicious threshold.
   */
  private function writeLegacyThresholds(float $spam, float $suspicious): void {
    $storage = $this->container->get('config.storage');
    $data = $storage->read('spamtroll.settings');
    $data['spam_threshold'] = $spam;
    $data['suspicious_threshold'] = $suspicious;
    $storage->write('spamtroll.settings', $data);
    $this->container->get('config.factory')->reset('spamtroll.settings');
  }

  /**
   * Running it twice is harmless.
   */
  public function testUpdate10002IsIdempotent(): void {
    spamtroll_update_10002();
    $message = spamtroll_update_10002();

    self::assertStringContainsString('no local thresholds', $message);
  }

  /**
   * The shipped defaults no longer carry thresholds at all.
   */
  public function testShippedConfigHasNoThresholds(): void {
    $config = $this->config('spamtroll.settings');

    self::assertNull($config->get('spam_threshold'));
    self::assertNull($config->get('suspicious_threshold'));
  }

  /**
   * Config schema and the shipped defaults agree.
   *
   * KernelTestBase checks this on every config save, so a key left in the
   * schema after being dropped from the defaults would surface here.
   */
  public function testShippedConfigMatchesItsSchema(): void {
    $this->config('spamtroll.settings')->set('timeout', 4)->save();

    self::assertSame(4, (int) $this->config('spamtroll.settings')->get('timeout'));
  }

}
