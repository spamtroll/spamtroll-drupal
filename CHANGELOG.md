# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- Kernel and functional test suites are now executable. `phpunit.xml.dist` declares all three suites, `phpunit.drupal.xml.dist` plus `tests/bootstrap.php` run the kernel/functional ones inside a built site, and `tests/bootstrap.php` locates core by walking up from both `__DIR__` and the working directory so a symlinked module checkout works.
- Shared test fixtures: `tests/src/Support/RecordingHttpClient.php` (programmable SDK transport that counts calls and can burn wall-clock time) and `tests/src/Support/ApiFixtures.php` (every response shape from the API contract, including the three incompatible error envelopes, as data).
- `@group spamtroll_failopen` gate: a dedicated CI job running only the tests that encode the fail-open guarantee.
- CI is split into `static`, `unit`, `failopen` and `integration` jobs; `integration` builds a real Drupal site and runs kernel + functional tests against both 10.5 and 11.4. Static analysis and unit tests gained a PHP 8.4 column.
- `composer test:failopen` script.

### Fixed
- `composer install` failed outright on Composer 2.9+ because `symfony/runtime`, pulled in transitively by `drupal/core`, was not listed under `allow-plugins`.
- `Logger::recent()` called `fetchAll(\PDO::FETCH_ASSOC)`. Drupal 11.2 deprecated the integer fetch-mode constants in favour of the `FetchAs` enum, which does not exist on Drupal 10; the call now uses the default fetch mode and casts, which is correct on both and survives the Drupal 12 removal. This was also the module's only PHPStan error.
- Roughly 70 coding-standard violations that made `vendor/bin/phpcs` — a step CI already ran — exit non-zero.

### Added
- **Quota-aware fail-open** on HTTP 402 / `QUOTA_EXCEEDED`. `Scanner::scan()` checks `$response->httpCode === 402` before reading `success`, records the event in Drupal `state` (`spamtroll.quota_skipped_log`), and returns `CheckResult::allow()` so the message goes through unscanned instead of being blocked because the plan ran out.
- Settings form (`/admin/config/system/spamtroll`) shows a warning panel summarising trailing-7-day skipped count + most recent usage from the API, plus an "Upgrade your plan →" CTA. Hidden when no quota events recorded.
- `Scanner::getQuotaSkippedStats($days)` static helper returning `{total, today, days, last_usage, last_at}` from Drupal state.
- Initial Drupal 10/11 module wiring the Spamtroll PHP SDK into the
  user registration and comment workflows.
- `Spamtroll settings` admin form (`/admin/config/system/spamtroll`)
  with API credentials, thresholds, scope toggles, action selectors,
  log retention and a "Test connection" button.
- `Spamtroll activity log` report (`/admin/reports/spamtroll`) showing
  the most recent 100 scan results.
- `spamtroll_log` schema with cron-driven retention pruning.
- `DrupalHttpClient` adapter that routes SDK calls through Drupal's
  Guzzle stack and translates transport errors into the SDK's
  `ConnectionException` / `TimeoutException`.
- Fail-open scanner: any API failure (transport, HTTP error, missing
  configuration) lets the content through and is logged for diagnostics.
- PHPUnit unit suite covering the scanner verdict-mapping logic and
  the HTTP adapter's error translation.
- PHPStan (level 6) configuration with `mglaman/phpstan-drupal` and
  PHPCS configuration enforcing the Drupal coding standard.
- GitHub Actions QA workflow (PHP 8.2 + 8.3 matrix).
