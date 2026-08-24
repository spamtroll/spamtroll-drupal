<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Service;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Site\Settings;

/**
 * Decides when a scan should not happen at all.
 *
 * Scanning everything is not the safe default it looks like. The module used
 * to call the API for every new user and every new comment regardless of who
 * created it, which means:
 *
 *  - an administrator adding an account at /admin/people/create had it
 *    screened, and could have their own colleague blocked by a false
 *    positive they then had to go and undo;
 *  - `drush migrate:import` of ten thousand accounts became ten thousand
 *    synchronous API calls, blowing through the 100/min rate limit within
 *    seconds and the daily plan quota shortly after — after which the site's
 *    real, human traffic went unscanned because the quota was gone;
 *  - a site could not be unstuck without uninstalling the module, since
 *    there was no way to switch scanning off from settings.php.
 *
 * Each of these is a case where the content's provenance already answers the
 * question the API would be asked.
 */
final class AccessBypass {

  /**
   * Key in settings.php that switches scanning off entirely.
   */
  public const KILLSWITCH = 'spamtroll_disabled';

  /**
   * Key in settings.php that opts CLI processes back into scanning.
   */
  public const SCAN_CLI = 'spamtroll_scan_cli';

  /**
   * Permission that exempts a role from screening.
   */
  public const BYPASS_PERMISSION = 'bypass spamtroll';

  /**
   * Permissions that already imply authority over the entity type.
   *
   * @var array<string, array<int, string>>
   */
  private const TRUSTED_WITH = [
    'user' => ['administer users'],
    'comment' => ['administer comments', 'skip comment approval'],
  ];

  public function __construct(
    private readonly AccountProxyInterface $currentUser,
  ) {}

  /**
   * TRUE when the entity should be saved without being scanned.
   *
   * @param string $entityType
   *   The entity type being saved.
   */
  public function applies(string $entityType): bool {
    if ((bool) Settings::get(self::KILLSWITCH, FALSE)) {
      return TRUE;
    }

    // Drush, cron run from the shell, migrations, tests. Opt-in rather than
    // opt-out because the failure mode of scanning a bulk import is not "a
    // slow import" — it is a burnt daily quota and a site left unprotected
    // against the traffic that actually matters.
    if (PHP_SAPI === 'cli' && !(bool) Settings::get(self::SCAN_CLI, FALSE)) {
      return TRUE;
    }

    if ($this->currentUser->hasPermission(self::BYPASS_PERMISSION)) {
      return TRUE;
    }

    foreach (self::TRUSTED_WITH[$entityType] ?? [] as $permission) {
      if ($this->currentUser->hasPermission($permission)) {
        return TRUE;
      }
    }

    return FALSE;
  }

}
