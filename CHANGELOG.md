# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.2.2] - 2026-12-30

### Fixed
- **A 200 response without a verdict is no longer recorded as a clean scan.** A captive portal or proxy answering 200 with HTML or an empty body was decoded to an empty payload and treated as `safe`: the circuit breaker was reset, the scan log recorded a `scanned` verdict, and nothing warned the operator. Such responses now fail open with reason `no_verdict`, record a transport failure instead of a success, write no scan row, and log a warning. A response carrying a status or a score still counts as a verdict, matching the backend contract.

## [0.2.1] - 2026-12-01

- Refer to the [Spamtroll limits and quotas FAQ](https://spamtroll.io/faq#limits) for current scan allowances and reset times.

## [0.2.0] - 2026-10-04

### Packaging
- First GitHub release ships the module without a nested vendor or Drupal core tree. Composer now declares the documented and tested PHP 8.2 minimum.

### Fixed
- CI failed to install on PHP 8.2 at all. Drupal 11 declares `"php": ">=8.3.0"`, so on 8.2 the only resolvable core is Drupal 10 — which pins `sebastian/diff` to `^4` and therefore excludes PHPUnit 10.5. Composer reported the `sebastian/diff` conflict rather than the PHP one, which made a platform limit look like a dependency bug. The matrix now pins Drupal 10 on the PHP 8.2 leg and Drupal 11 on 8.3 and 8.4, so all three supported combinations are tested instead of one being red.

### Changed
- `require-dev` allows `"phpunit/phpunit": "^9.6 || ^10.5"`, and the unit suite uses `@dataProvider` / `@covers` / `@group` annotations rather than PHPUnit attributes, so it runs under both. Attributes are ignored in silence by PHPUnit 9: a data-provider test would have run once with no arguments and failed on the argument count. `phpunit.xml.dist` is likewise restricted to elements both majors accept — PHPUnit 9 refuses a 10.x configuration outright.

### Added
- **Content whose provenance already answers the question is no longer scanned.** An administrator adding an account at `/admin/people/create` had it screened like a stranger's, and could have a colleague blocked by a false positive; `drush migrate:import` of ten thousand accounts became ten thousand synchronous API calls, past the 100/min rate limit in seconds and through the daily plan quota shortly after — leaving the site's real traffic unscanned for the rest of the day. `AccessBypass` now skips the scan for CLI processes, for a new `bypass spamtroll` permission, and for anyone already trusted with the entity type (`administer users`, `administer comments`, `skip comment approval`).
- `$settings['spamtroll_disabled'] = TRUE` in `settings.php` switches scanning off without uninstalling anything, and works when the database is the problem. `$settings['spamtroll_scan_cli'] = TRUE` opts CLI work back in for sites that want it.

### Fixed
- **Choosing "save as unpublished" for spam published it instead.** `Scanner::actionFor()` returned the configured string verbatim, and `'unpublish'` matched neither `isBlocked()` nor `isModerated()`, so the caller did nothing at all. Measured against the pre-fix code: `action_blocked = 'unpublish'` with a `blocked` verdict produced action `'unpublish'`, `isBlocked() === FALSE`, `isModerated() === FALSE`.
- **Choosing "allow but log only" for suspicious content blocked the account.** The same method's second branch treated everything that was not `'block'` as moderation, so `action_suspicious = 'allow'` produced `'moderate'` and a legitimate visitor was held or blocked.

### Added
- `ActionMap`: one table from configurable choice to action, replacing the two ad-hoc conditionals that each got a different case wrong. The settings form builds its `#options` by walking that table, so the list of choices and the list of behaviours cannot drift apart again — which is precisely how both defects arose. `allow` is now offered for spam too, so "only tell me about it" is available at both levels.
- `Verdict` replaces `CheckResult`, with a private constructor and exactly one factory that can produce a non-allowing action: `fromResponse()`, which requires a successful `CheckSpamResponse`. There is no longer a code path from an error branch to a blocking action. It also carries a `reason`, so the log can distinguish a revoked key from a network outage from an exhausted quota.
- `ArchTest`: checks the rules the behavioural tests can only sample — the private constructor, no direct `new Verdict(` anywhere else, a `catch (\Throwable)` in every `.module` hook, no entity classes in the service layer, and no static `\Drupal::` access in `src/`.
- `FailOpenMatrixTest`: the audit's fail-open matrix as an executable test. Every response shape the backend produces, asserting the action, the recorded reason, that nothing throws, and that at most one HTTP request was made.

### Changed
- **BREAKING: the API's verdict now decides, and the local thresholds are gone.** The module used to discard the `status` field and recompute the decision from `min(1.0, spam_score / 30)` against local thresholds of 0.7 and 0.4, while the backend decides on the raw scale at 15.0 and 5.0 — a disagreement of 21.0 and 12.0. Content the API had explicitly marked `blocked` was merely held for moderation, and content marked `suspicious` was published. It was also unfixable from the dashboard: the backend lets a platform override its own threshold, so lowering it changed what the API returned and nothing about what the site did. `spam_threshold` and `suspicious_threshold` are removed from configuration, from the schema and from the settings form; `spamtroll_update_10002()` deletes them and reports their old values. Sites that had tuned them should set the equivalent per-platform threshold in the Spamtroll dashboard.
- `spamtroll_log.score` now stores the raw additive score, on the same scale as the dashboard, instead of the rescaled 0.0–1.0 value the column's description had wrongly claimed. Existing rows keep their old values; they cannot be converted, because the normalisation clamped at 1.0 and collapsed every raw score at or above 30 into the same number.
- An unrecognised `status` allows the content through. A newer backend introducing a fourth verdict must not make an older site start blocking on a word it cannot interpret.

### Security
- **The API key no longer survives a redirect to another host.** `Drupal\Core\Http\ClientFactory::fromOptions()` sets no `allow_redirects`, so Guzzle's default of five hops applied, and on a cross-origin hop Guzzle strips only `Authorization` and `Cookie` — `X-API-Key`, which is how the SDK authenticates, was not among them. An `api_url` pointing at a proxy or staging host that answers `302` handed the platform key to whatever the `Location` named. Platform keys are long-lived and can only be withdrawn by rotation, so the exposure was permanent. `DrupalHttpClient::send()` now sets `allow_redirects => FALSE`, matching what the SDK's own `CurlHttpClient` does with `CURLOPT_FOLLOWLOCATION`. This finding is not in the audit report.

### Fixed
- **An unreachable API cost the visitor 16.5 seconds per submission.** Three SDK attempts at the full timeout each, plus 1.5 s of backoff, synchronously, inside the open transaction of the entity save. The module was formally fail-open and practically a denial of service: the database connection pool and every PHP-FPM worker were held for the duration. The SDK client is now configured for a single attempt with no backoff, `connect_timeout` is capped at 2 s separately from the total budget, and `DrupalHttpClient` enforces a monotonic deadline so the bound cannot be lost by someone raising `maxRetries` later.

### Added
- `CircuitBreaker`: after a refusal the module stops asking. A `429` honours `Retry-After`, a `402` waits until the reported `reset_at`, a `401`/`403` waits five minutes, and three consecutive transport failures wait five minutes — while a single timeout does not open it, because one lost packet is not an outage. Repeating any of these requests cannot change the answer, and the scan fails open regardless, so the retries only made the visitor wait.
- `RetryAfter`: parses both forms RFC 7231 allows, delta-seconds and HTTP-date, and clamps the result to [1 s, 1 h]. It deliberately refuses values `strtotime()` would happily misread, such as `-30` or `1.5`.
- `ObservableHttpClientInterface`: lets the scanner read the last response's headers and set a deadline. `Client::dispatch()` reduces a response to `[success, code, decoded, error]`, so `Retry-After` and the `X-RateLimit-*` family were otherwise unreachable through `checkSpam()`.
- `spamtroll_update_10001()` clamps an existing site's HTTP timeout to the new 10-second maximum.

### Changed
- Default HTTP timeout lowered from 5 s to 3 s, and the settings form's maximum from 60 s to 10 s, with a description saying plainly that this is time the visitor spends waiting.
- A `403` from the API is now logged at error level rather than warning: a disabled account or platform leaves the site silently unprotected and does not heal on its own.

### Fixed
- **A failing scan no longer destroys the submission it was screening.** `hook_entity_presave()` runs inside the transaction `SqlContentEntityStorage::save()` opens, so anything escaping it rolls the transaction back and raises `EntityStorageException` — the registration or comment is simply lost. `spamtroll_entity_presave()` and `spamtroll_cron()` are now wrapped in `try/catch (\Throwable)`, deliberately at the procedural level: the container lookup on the first line of the hook is outside anything the service layer could guard, and core's own handler only catches `\Exception`, so an `\Error` would bypass it entirely.
- `Scanner::scan()` catches `\Throwable` instead of `SpamtrollException`, and the `try` block now covers the quota bookkeeping and the local log write, which both sat outside it.
- `Logger::log()`, `::cleanup()` and `::recent()` catch `\Throwable` instead of `DatabaseException`; an unwrapped `\PDOException` or an `\InvalidArgumentException` from the query builder used to escape.
- `DrupalHttpClient::send()` gained a final `catch (\Throwable)` that translates to `ConnectionException`, as `HttpClientInterface` requires. `GuzzleException` is an interface, and `MalformedUriException` — which Guzzle raises for a base URL like `http://` — extends `\InvalidArgumentException` and does not implement it.
- `ClientFactory` validates `api_url` as an http(s) URL with a host. The settings form guards the field, but `drush cset`, a config import and a `settings.php` override do not go through the form; an invalid value is now treated as "not configured" and logged, instead of reaching Guzzle.

### Changed
- `Scanner` takes the key-value store by injection instead of calling `\Drupal::state()` statically, and `getQuotaSkippedStats()` is no longer static. This is what lets a state-write failure be tested at all, and it removes the module's last coding-standard warning.

### Added
- Kernel and functional test suites are now executable. `phpunit.xml.dist` declares all three; the kernel and functional ones run inside a built site against core's own `phpunit.xml.dist`, verified on Drupal 10.6.15 (PHPUnit 9.6) and 11.4.5 (PHPUnit 11.5).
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
