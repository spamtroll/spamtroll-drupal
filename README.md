# Spamtroll for Drupal

Real-time anti-spam protection for Drupal 10 and 11, powered by the
[Spamtroll](https://spamtroll.io) API.

The module screens new user registrations and new comments through the
Spamtroll service and applies a configurable action (allow / hold for
moderation / block) based on the returned spam score.

## Requirements

- Drupal **10** or **11**
- PHP **8.1** or newer
- A Spamtroll API key — sign up at <https://spamtroll.io>

## Installation

```bash
composer require spamtroll/drupal
drush en spamtroll
```

Then visit **Configuration → System → Spamtroll**
(`/admin/config/system/spamtroll`) to paste your API key.

## Configuration

| Setting | Default | Description |
| --- | --- | --- |
| API key | _empty_ | Your Spamtroll API key. The module is inactive until this is set. |
| API base URL | `https://api.spamtroll.io/api/v1` | Override only for self-hosted deployments. |
| HTTP timeout | `5` s | Requests slower than this are aborted (and the content is allowed through — see below). |
| Spam threshold | `0.7` | Normalized scores at or above this value trigger the "spam" action. |
| Suspicious threshold | `0.4` | Normalized scores at or above this value trigger the "suspicious" action. |
| Scan new user registrations | yes | Disable to opt out of registration screening. |
| Scan new comments | yes | Disable to opt out of comment screening. |
| Action — spam | `block` | Either reject the submission or save it as unpublished. |
| Action — suspicious | `unpublish` | Either save as unpublished or allow but log only. |
| Log retention | `30` days | `spamtroll_log` rows older than this are pruned by cron. Set to `0` to keep them forever. |

The settings form also exposes a **Test connection** button that calls
`GET /scan/status` and reports back whether the API answered.

## Activity log

Scan results are recorded in the `spamtroll_log` table and exposed under
**Reports → Spamtroll activity log** (`/admin/reports/spamtroll`).

## Fail-open guarantee

If the Spamtroll API is unreachable for any reason — network timeout,
DNS failure, HTTP 5xx, malformed response, missing API key — the module
**always** lets the content through. Only an explicit "blocked" verdict
from a successful API response can stop a registration or hide a
comment. Every fallback is recorded in Drupal's logger channel
`spamtroll` so operators can investigate without users being penalized.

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
`Comment`. Build one and link the module into it:

```bash
composer create-project drupal/recommended-project:^11.4 site
cd site
composer config --no-plugins allow-plugins.symfony/runtime false
composer require --dev drupal/core-dev:^11.4 -W
composer require spamtroll/php-sdk
mkdir -p web/modules/custom web/sites/default/files web/sites/simpletest/browser_output
ln -s /path/to/spamtroll-drupal web/modules/custom/spamtroll

SIMPLETEST_DB="sqlite://localhost/sites/default/files/.sqlite" \
BROWSERTEST_OUTPUT_DIRECTORY="$PWD/web/sites/simpletest/browser_output" \
php vendor/bin/phpunit \
  -c web/modules/custom/spamtroll/phpunit.drupal.xml.dist \
  --testsuite kernel
```

Functional tests additionally need `SIMPLETEST_BASE_URL` and a web
server; `php -S 127.0.0.1:8080 -t web web/.ht.router.php` is enough. CI
does exactly this against Drupal 10.5 and 11.4 — see
`.github/workflows/qa.yml`.

`drupal/core-dev` pins PHPUnit 11 on Drupal 11.4, while the module's own
`require-dev` stays on PHPUnit 10 for the standalone unit run. That is
deliberate: the two suites never share a `vendor/`.

### The fail-open gate

Tests carrying `@group spamtroll_failopen` encode the one promise the
module cannot break: an unreachable or misbehaving API must never stop a
registration or a comment from being saved. CI runs them as a separate
required check so a regression is visible even in a change that "does
not touch the scanner".

## License

MIT — see [`LICENSE`](LICENSE).
