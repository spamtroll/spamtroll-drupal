# Spamtroll for Drupal

Real-time anti-spam protection for Drupal 10 and 11, powered by the
[Spamtroll](https://spamtroll.io) API.

The module screens new user registrations and new comments through the
Spamtroll service and applies a configurable action (allow / hold for
moderation / block) based on the returned spam score.

## Scan limits

See [Limits and quotas](https://spamtroll.io/faq#limits) for current scan allowances, reset times and
request limits.

## Requirements

| | Drupal 10 | Drupal 11 |
| --- | --- | --- |
| PHP 8.2 | supported | not possible — Drupal 11 requires PHP 8.3 |
| PHP 8.3, 8.4 | supported | supported |

Drupal 10 stopped receiving security updates on 11 December 2026. The module
still works and is tested on it, but its core depends on libraries with known
advisories, so upgrading to Drupal 11 is strongly recommended.

That PHP 8.2 gap is Drupal's constraint, not this module's: `drupal/core`
11.x declares `"php": ">=8.3.0"`, so a site on PHP 8.2 cannot run Drupal
11 with or without Spamtroll.

The module's own baseline is PHP **8.2**, declared in `composer.json`,
and CI tests all three supported combinations above.

Create a Drupal integration in the [Spamtroll setup wizard](https://spamtroll.io/dashboard/setup) and copy its platform API key.

## Installation

Download the [module release archive](https://github.com/spamtroll/spamtroll-drupal/releases/latest).
Extract its `spamtroll/` directory into `web/modules/custom/` or the equivalent
directory for your document root. From the project root, install the SDK
before enabling the module.

```bash
composer require spamtroll/php-sdk:^0.9
```

Enable **Spamtroll** under **Extend**, or run `vendor/bin/drush en spamtroll`
if the project has Drush.

The site's Composer autoloader provides the SDK. Never copy this repository's
development `vendor/` directory into a live module installation.
To build the archive from source, run `bash dev/build-release.sh`.

Spamtroll depends only on `spamtroll/php-sdk`, not on Drupal core's pinned HTML
or mail packages, so `composer require spamtroll/php-sdk` works on a site using
`drupal/core-recommended` as well. Current core-recommended releases (for
example 11.5.1) pin `masterminds/html5` to an affected release from the
2026-12-28 advisories. That is a core-recommended constraint, not a Spamtroll
one: the module still installs, but `composer audit` will report the site's
own pinned dependency until Drupal ships an updated release (or the project
requires `drupal/core` instead of `drupal/core-recommended`).

## Configuration

Open **Configuration → System → Spamtroll**
(`/admin/config/system/spamtroll`), paste your platform API key and save.

| Setting | Default | Description |
| --- | --- | --- |
| API key | _empty_ | Your Spamtroll API key. The module is inactive until this is set. |
| API base URL | `https://api.spamtroll.io/api/v1` | Override only for self-hosted deployments. |
| HTTP timeout | `3` s | The whole budget for the scan. The visitor waits for it, so keep it short; when it runs out the content goes through unscanned. |
| Scan new user registrations | yes | Disable to opt out of registration screening. |
| Scan new comments | yes | Disable to opt out of comment screening. |
| Action — spam | `block` | Either reject the submission or save it as unpublished. |
| Action — suspicious | `unpublish` | Either save as unpublished or allow but log only. |
| Log retention | `30` days | `spamtroll_log` rows older than this are pruned by cron. Set to `0` to keep them forever. |

The settings form also exposes a **Test connection** button that calls
`GET /scan/status` and reports back whether the API answered.

## Verify the first scan

Run **Test connection**, then submit a benign comment or new user registration
through an enabled surface. Use a regular account or a guest to avoid trusted
role bypass. Check **Reports → Spamtroll activity log** and confirm the first
scan in the Spamtroll dashboard.

## Where the spam threshold lives

In the Spamtroll dashboard, per platform — not in this module.

The API returns a verdict (`safe`, `suspicious`, `blocked`) alongside a
raw score, and the module acts on the verdict. Earlier versions ignored
it and recomputed the decision locally against thresholds of their own,
on a rescaled score; because the backend decides on the raw scale, the
two disagreed, and lowering the threshold in the dashboard changed what
the API said without changing what the site did. There is now one
threshold, in one place.

What the module still decides is what to *do* with each verdict — see
**Actions** in the settings form.

## Who gets scanned

Not everyone. A scan costs the visitor latency and the site a unit of its
scan quota, so it is only worth spending where the answer is not
already known:

| Skipped | Why |
| --- | --- |
| Anything run from the CLI — drush, migrations, cron from the shell | A bulk import would exhaust the rate limit and the scan quota in seconds, leaving real traffic unscanned. Set `$settings['spamtroll_scan_cli'] = TRUE;` to opt back in. |
| Users with **Bypass Spamtroll screening** | For editors and other trusted roles. |
| Users with `administer users` (accounts) | They are already authorised over the thing being created. |
| Users with `administer comments` or `skip comment approval` | As above, for comments. |

To switch scanning off entirely without uninstalling the module — during
a migration, or while investigating an incident — add this to
`settings.php`:

```php
$settings['spamtroll_disabled'] = TRUE;
```

It is deliberately not a configuration setting: it has to work when the
database is the problem, and it must not be exported into `config/sync`
and applied to another environment by accident.

## Activity log

Scan results are recorded in the `spamtroll_log` table and exposed under
**Reports → Spamtroll activity log** (`/admin/reports/spamtroll`).

## Fail-open guarantee

If the Spamtroll API is unreachable for any reason — network timeout,
DNS failure, HTTP 5xx, malformed response, missing API key, exhausted
quota, rate limit, revoked key — the module **always** lets the content
through. Only an explicit verdict from a successful API response can
stop a registration or hide a comment: `blocked` and `suspicious` each
drive their own configurable action, and everything else allows.

The guarantee is structural rather than a matter of remembering to catch
things. `Scanner::scan()` cannot throw, and every hook in
`spamtroll.module` wraps its body in `try/catch (\Throwable)` — including
the container lookup, which no guard inside the service could cover.
This matters more than it sounds: `hook_entity_presave()` runs inside the
transaction of the entity save, so an escaping exception does not degrade
spam protection, it deletes the visitor's submission.

After a refusal the module stops asking until the API says it is worth
asking again — honouring `Retry-After` on a 429 and the reported reset
time on a quota error. Repeating those requests cannot change the
answer, and the content is allowed through either way.

Every fallback is recorded in Drupal's logger channel `spamtroll` so
operators can investigate without users being penalized.

## Development

```bash
composer install
composer phpcs
composer phpstan
composer test            # unit suite
composer test:failopen   # the fail-open gate on its own
```

The unit suite under `tests/src/Unit/` runs straight from the module
checkout — it never boots Drupal, and everything that decides whether
content is allowed through is covered there.

Kernel and functional tests need a real site, because a stub entity
proves nothing about how the module behaves against a real `User` or
`Comment`. Build one and copy the module into it:

```bash
composer create-project drupal/recommended-project:^11.4 site --no-install
cd site
# The template supplies the layout, but drupal/core-recommended pins
# masterminds/html5 to an affected 2.12.x; require drupal/core directly.
composer remove --no-update drupal/core-recommended
composer require --no-update drupal/core:^11.4
rm composer.lock
composer config --no-plugins allow-plugins.symfony/runtime false
composer update --prefer-dist
composer require --dev drupal/core-dev:^11.4 -W
composer require spamtroll/php-sdk
mkdir -p web/modules/custom web/sites/default/files web/sites/simpletest/browser_output
rsync -a --exclude vendor --exclude .git /path/to/spamtroll-drupal/ \
  web/modules/custom/spamtroll/

SIMPLETEST_DB="sqlite://localhost/sites/default/files/.sqlite" \
BROWSERTEST_OUTPUT_DIRECTORY="$PWD/web/sites/simpletest/browser_output" \
SYMFONY_DEPRECATIONS_HELPER=weak \
php vendor/bin/phpunit -c web/core \
  web/modules/custom/spamtroll/tests/src/Kernel
```

Three details are load-bearing.

**No `drupal/core-recommended` in the test site.** It pins
`masterminds/html5` to `~2.12.0` on Drupal 11.5.1, which the 2026-12-28
advisories block as vulnerable. Requiring `drupal/core` directly lets Composer
resolve the patched 2.15.x while keeping the rest of the recommended-project
layout and scaffolding. CI builds the site the same way.

**Core's own `phpunit.xml.dist`, not one of ours.** Drupal 10 pins PHPUnit
9 and Drupal 11.4 pins PHPUnit 11; the two disagree about whether paths
in a config file are relative to the file or to the working directory,
and about the config schema itself. Core's config is the only one that
works on both, so the module does not ship a second one.

**The module must arrive without its own `vendor/`.** It contains
`drupal/core`, and Drupal's test bootstrap scans the modules tree, so a
symlinked checkout that has had `composer install` run in it gets a
second copy of core autoloaded — which surfaces as the database driver
failing to implement its own interface. Copy rather than symlink, or
symlink a checkout that has no `vendor/`.

Functional tests additionally need `SIMPLETEST_BASE_URL` and a web
server; `php -S 127.0.0.1:8080 -t web web/.ht.router.php` is enough. CI
does all of this against the newest Drupal 10 and 11 — see
`.github/workflows/qa.yml`.

### Which PHPUnit

Three of them, depending on where the tests run, and the suite is written
to survive all three.

| | PHPUnit | Why |
| --- | --- | --- |
| Unit, PHP 8.2 | 9.6 | Only Drupal 10 resolves on 8.2, and it pins `sebastian/diff` to `^4`, which excludes PHPUnit 10.5 |
| Unit, PHP 8.3+ | 10.5 | Drupal 11 allows `sebastian/diff ^5` |
| Kernel, in a site | 9.6 or 11.5 | Whatever `drupal/core-dev` pins for that branch |

The consequence for anyone adding a test here: use the `@dataProvider`,
`@covers` and `@group` **annotations**, not the PHPUnit attributes.
Attributes do not exist in PHPUnit 9, which ignores them in silence — a
data-provider test then runs once with no arguments and fails on the
argument count rather than on anything to do with the code. For the same
reason `phpunit.xml.dist` is restricted to elements both majors accept;
PHPUnit 9 refuses a 10.x configuration outright, with "Could not read".

`composer.json` says nothing about this, deliberately. Its `require.php`
describes the module's own code, and a `conflict` entry would be a false
statement — the module does not conflict with anything. The combination
that cannot exist is Drupal 11 on PHP 8.2, and `drupal/core` already
declares that itself.

### The fail-open gate

Tests carrying `@group spamtroll_failopen` encode the one promise the
module cannot break: an unreachable or misbehaving API must never stop a
registration or a comment from being saved. CI runs them as a separate
required check so a regression is visible even in a change that "does
not touch the scanner".

## License

MIT — see [`LICENSE`](LICENSE).
