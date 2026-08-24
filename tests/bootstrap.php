<?php

/**
 * @file
 * Bootstrap for the kernel and functional suites of the Spamtroll module.
 *
 * Kernel and functional tests only run inside a built Drupal site, because
 * they need core's own autoloader wiring (Drupal\Tests\<module> namespaces,
 * the deprecation bridge, the bootstrap error handler) on top of Composer's.
 *
 * Locating core by walking up from this file rather than by a fixed relative
 * path keeps the config working no matter where the site placed the module —
 * modules/custom, modules/contrib, or a symlink from a separate checkout,
 * which is what CI does and what a realpath()-based relative path would break.
 */

declare(strict_types=1);

$spamtroll_core_bootstrap = (static function (): string {
  $candidates = [];

  // A symlinked module resolves __DIR__ to the checkout, not to the site, so
  // the working directory (the site root, from where phpunit is invoked) has
  // to be searched as well.
  foreach ([__DIR__, getcwd() ?: __DIR__] as $start) {
    $dir = $start;
    while (TRUE) {
      $candidates[] = $dir . '/core/tests/bootstrap.php';
      $candidates[] = $dir . '/web/core/tests/bootstrap.php';
      $candidates[] = $dir . '/docroot/core/tests/bootstrap.php';
      $parent = dirname($dir);
      if ($parent === $dir) {
        break;
      }
      $dir = $parent;
    }
  }

  foreach ($candidates as $candidate) {
    if (is_file($candidate)) {
      return $candidate;
    }
  }

  fwrite(STDERR, <<<'TXT'

    Could not locate core/tests/bootstrap.php.

    The kernel and functional suites need a built Drupal site. Run them from
    the site root with the module linked into modules/custom, for example:

      php vendor/bin/phpunit -c web/modules/custom/spamtroll/phpunit.drupal.xml.dist

    See README.md, section "Development".

    TXT);
  exit(1);
})();

require $spamtroll_core_bootstrap;
