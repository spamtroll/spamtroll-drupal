<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Spamtroll\Sdk\Response\CheckSpamResponse;

/**
 * The single place where a backend verdict becomes a local action.
 *
 * There used to be no such place: two conditionals worked it out inline,
 * comparing the configured string against one value at a time, and each got
 * a different case wrong. Choosing "save as unpublished" for spam returned
 * the raw string 'unpublish', which matched neither isBlocked() nor
 * isModerated(), so the spam was published. Choosing "log only" for
 * suspicious content fell through a `!== 'block'` branch into MODERATE, so
 * the account of anyone borderline was blocked.
 *
 * Both follow from the same shape. A table cannot have that shape: an
 * unlisted value has no branch to fall into, it simply is not in the table.
 */
final class ActionMap {

  public const CHOICE_BLOCK = 'block';
  public const CHOICE_UNPUBLISH = 'unpublish';
  public const CHOICE_ALLOW = 'allow';

  /**
   * Configurable choice to the action it performs.
   *
   * The keys are what appears in configuration and in the form's #options;
   * the values are what the rest of the module acts on. Nothing else may
   * translate between the two.
   */
  private const CANONICAL = [
    self::CHOICE_BLOCK => Verdict::ACTION_BLOCK,
    self::CHOICE_UNPUBLISH => Verdict::ACTION_MODERATE,
    self::CHOICE_ALLOW => Verdict::ACTION_ALLOW,
  ];

  /**
   * Which config key holds the choice for each backend verdict.
   */
  private const SETTING_FOR_STATUS = [
    CheckSpamResponse::STATUS_BLOCKED => 'action_blocked',
    CheckSpamResponse::STATUS_SUSPICIOUS => 'action_suspicious',
  ];

  /**
   * What to do when configuration names a choice that does not exist.
   *
   * Not "allow": a value can only get here through drush cset or a config
   * import, and silently downgrading a site's spam handling because someone
   * mistyped a setting would be the same class of failure as the defect
   * this class replaces.
   */
  private const FALLBACK_FOR_STATUS = [
    CheckSpamResponse::STATUS_BLOCKED => Verdict::ACTION_BLOCK,
    CheckSpamResponse::STATUS_SUSPICIOUS => Verdict::ACTION_MODERATE,
  ];

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Returns the action configured for a backend verdict.
   *
   * @param string $status
   *   The verdict the API returned.
   *
   * @return string
   *   One of the Verdict::ACTION_* constants.
   */
  public function forStatus(string $status): string {
    $setting = self::SETTING_FOR_STATUS[$status] ?? NULL;
    if ($setting === NULL) {
      // 'safe', and anything a newer backend might introduce. An older site
      // must not start rejecting registrations over a word it cannot read.
      return Verdict::ACTION_ALLOW;
    }

    $choice = (string) $this->configFactory->get('spamtroll.settings')->get($setting);

    return self::CANONICAL[$choice] ?? self::FALLBACK_FOR_STATUS[$status];
  }

  /**
   * The choices an operator may pick from.
   *
   * @return array<int, string>
   *   Configuration values, in the order they should be offered.
   */
  public static function choices(): array {
    return array_keys(self::CANONICAL);
  }

}
