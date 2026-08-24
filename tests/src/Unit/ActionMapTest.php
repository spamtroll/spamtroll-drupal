<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\spamtroll\Service\ActionMap;
use Drupal\spamtroll\Service\Verdict;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Every configurable action must mean what its label says.
 *
 * The mapping used to be two ad-hoc conditionals, and both were wrong in
 * ways that cancelled out only for the default settings:
 *
 *   action_blocked = 'unpublish' returned the literal string 'unpublish',
 *   which matched neither isBlocked() nor isModerated() — so a site that
 *   had chosen "save as unpublished" for spam published it instead.
 *
 *   action_suspicious = 'allow' fell into a `!== 'block'` branch and came
 *   back as MODERATE — so a site that had chosen "log only" for borderline
 *   content blocked the account of anyone who tripped it.
 *
 * Both are the same mistake: deriving an action from a configuration string
 * by comparing against one value at a time, so an unhandled value produces
 * whatever the last branch happened to return.
 *
 * @covers \Drupal\spamtroll\Service\ActionMap
 */
#[CoversClass(ActionMap::class)]
#[Group('spamtroll_failopen')]
final class ActionMapTest extends TestCase {

  /**
   * Every verdict against every configurable choice.
   *
   * @return array<string, array{0: string, 1: string, 2: string}>
   *   Rows of [backend status, configured choice, expected action].
   */
  public static function combinations(): array {
    return [
      'blocked + block' => ['blocked', 'block', Verdict::ACTION_BLOCK],
      'blocked + unpublish' => ['blocked', 'unpublish', Verdict::ACTION_MODERATE],
      'blocked + allow' => ['blocked', 'allow', Verdict::ACTION_ALLOW],
      'suspicious + unpublish' => ['suspicious', 'unpublish', Verdict::ACTION_MODERATE],
      'suspicious + allow' => ['suspicious', 'allow', Verdict::ACTION_ALLOW],
      'suspicious + block' => ['suspicious', 'block', Verdict::ACTION_BLOCK],
    ];
  }

  /**
   * Each combination produces the action its label promises.
   */
  #[DataProvider('combinations')]
  public function testEveryCombination(string $status, string $choice, string $expected): void {
    $map = $this->buildMap(
      blocked: $status === 'blocked' ? $choice : 'block',
      suspicious: $status === 'suspicious' ? $choice : 'unpublish',
    );

    self::assertSame($expected, $map->forStatus($status));
  }

  /**
   * A verdict the module does not recognise allows.
   */
  public function testUnknownStatusAllows(): void {
    $map = $this->buildMap();

    self::assertSame(Verdict::ACTION_ALLOW, $map->forStatus('safe'));
    self::assertSame(Verdict::ACTION_ALLOW, $map->forStatus('quarantined'));
    self::assertSame(Verdict::ACTION_ALLOW, $map->forStatus(''));
  }

  /**
   * Configuration nobody offers falls back to the safe end of the scale.
   *
   * A value can arrive through drush cset or a config import without ever
   * passing the form's #options, and the answer must still be a real action
   * rather than the raw string.
   */
  public function testUnrecognisedChoiceFallsBack(): void {
    $map = $this->buildMap(blocked: 'quarantine', suspicious: 'shadowban');

    self::assertSame(Verdict::ACTION_BLOCK, $map->forStatus('blocked'));
    self::assertSame(Verdict::ACTION_MODERATE, $map->forStatus('suspicious'));
  }

  /**
   * Missing configuration falls back the same way.
   */
  public function testMissingChoiceFallsBack(): void {
    $map = $this->buildMap(blocked: NULL, suspicious: NULL);

    self::assertSame(Verdict::ACTION_BLOCK, $map->forStatus('blocked'));
    self::assertSame(Verdict::ACTION_MODERATE, $map->forStatus('suspicious'));
  }

  /**
   * Every offered choice resolves to a real action.
   *
   * This is the assertion that will not rot: adding a fourth choice to the
   * form without teaching the map about it fails here rather than in
   * production, where the symptom would be spam quietly getting published.
   */
  public function testEveryOfferedChoiceMapsToAnAction(): void {
    $actions = [Verdict::ACTION_ALLOW, Verdict::ACTION_MODERATE, Verdict::ACTION_BLOCK];

    self::assertNotSame([], ActionMap::choices());

    foreach (ActionMap::choices() as $choice) {
      $blocked = $this->buildMap(blocked: $choice)->forStatus('blocked');
      $suspicious = $this->buildMap(suspicious: $choice)->forStatus('suspicious');

      self::assertContains($blocked, $actions, sprintf('Choice "%s" produced "%s" for a blocked verdict.', $choice, $blocked));
      self::assertContains($suspicious, $actions, sprintf('Choice "%s" produced "%s" for a suspicious verdict.', $choice, $suspicious));
    }
  }

  /**
   * Builds a map over the given configuration.
   *
   * @param string|null $blocked
   *   Value of action_blocked.
   * @param string|null $suspicious
   *   Value of action_suspicious.
   *
   * @return \Drupal\spamtroll\Service\ActionMap
   *   The map under test.
   */
  private function buildMap(?string $blocked = 'block', ?string $suspicious = 'unpublish'): ActionMap {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(static fn (string $key): mixed => match ($key) {
      'action_blocked' => $blocked,
      'action_suspicious' => $suspicious,
      default => NULL,
    });

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->with('spamtroll.settings')->willReturn($config);

    return new ActionMap($configFactory);
  }

}
