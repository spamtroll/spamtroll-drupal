<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\State\StateInterface;
use Psr\Log\LoggerInterface;
use Spamtroll\Sdk\Exception\AuthenticationException;
use Spamtroll\Sdk\Exception\SpamtrollException;
use Spamtroll\Sdk\Request\CheckSpamRequest;
use Spamtroll\Sdk\Response\CheckSpamResponse;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Calls the Spamtroll API and turns the verdict into a local action.
 *
 * The scanner is fail-open: any API failure produces a Verdict with action
 * `allow` and the caller is expected to let the content through. That is a
 * property of the Verdict type rather than a habit of this class — see
 * Verdict's own docblock.
 */
final class Scanner {

  public const ACTION_ALLOW = Verdict::ACTION_ALLOW;
  public const ACTION_MODERATE = Verdict::ACTION_MODERATE;
  public const ACTION_BLOCK = Verdict::ACTION_BLOCK;

  public const STATUS_SAFE = Verdict::STATUS_SAFE;
  public const STATUS_SUSPICIOUS = Verdict::STATUS_SUSPICIOUS;
  public const STATUS_BLOCKED = Verdict::STATUS_BLOCKED;

  /**
   * Lock name guarding the quota counter's read-modify-write cycle.
   *
   * The per-day skip count is read, incremented and written back. Two 402s
   * landing at once interleave those steps and one of the skips is never
   * counted. Holding this lock across the whole cycle serializes the
   * increments. The counter lives in State, never in editable config, so a
   * concurrent admin save cannot be overwritten by it.
   */
  public const QUOTA_LOCK_NAME = 'spamtroll.quota_skipped';

  public function __construct(
    private readonly ClientFactory $clientFactory,
    private readonly Logger $scanLogger,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LoggerInterface $logger,
    private readonly RequestStack $requestStack,
    private readonly StateInterface $state,
    private readonly CircuitBreaker $circuitBreaker,
    private readonly ObservableHttpClientInterface $httpClient,
    private readonly ActionMap $actionMap,
    private readonly ?LockBackendInterface $lock = NULL,
  ) {}

  /**
   * Scans a free-form payload coming from a registration form.
   *
   * @param string $username
   *   Username being registered.
   * @param string $email
   *   Email address being registered.
   * @param string|null $extra
   *   Optional additional content (e.g. a "tell us about yourself" field).
   *
   * @return \Drupal\spamtroll\Service\Verdict
   *   Verdict and supporting metadata.
   */
  public function checkUserRegistration(string $username, string $email, ?string $extra = NULL): Verdict {
    $content = trim($username . ' ' . $email . ' ' . ($extra ?? ''));

    return $this->scan(
      $content,
      CheckSpamRequest::SOURCE_REGISTRATION,
      $username !== '' ? $username : NULL,
      $email !== '' ? $email : NULL,
    );
  }

  /**
   * Scans the body of a comment.
   */
  public function checkComment(string $body, string $author = '', string $email = ''): Verdict {
    return $this->scan(
      $body,
      CheckSpamRequest::SOURCE_COMMENT,
      $author !== '' ? $author : NULL,
      $email !== '' ? $email : NULL,
    );
  }

  /**
   * Tests connectivity to the API. Returns TRUE when the API answered.
   */
  public function testConnection(): bool {
    if (!$this->clientFactory->isConfigured()) {
      return FALSE;
    }

    try {
      $response = $this->clientFactory->create()->testConnection();
      if ($response->success) {
        // An operator pressing the button and getting an answer is the
        // clearest possible signal that the outage is over.
        $this->circuitBreaker->recordSuccess();
      }
      return $response->success;
    }
    catch (SpamtrollException $e) {
      $this->logger->warning('Spamtroll connection test failed: @msg', ['@msg' => $e->getMessage()]);
      return FALSE;
    }
  }

  /**
   * Performs the scan and translates the API's verdict into an action.
   *
   * This method is the fail-open boundary and it never throws. It is called,
   * through EntityPresaveHook, from inside the transaction that
   * SqlContentEntityStorage::save() opens; anything escaping here rolls that
   * transaction back and loses the registration or the comment. The catch is
   * on \Throwable rather than \Exception because core's own handler
   * (SqlContentEntityStorage::save(), verified in 10.5.10 and 11.4.5) only
   * catches \Exception, so an \Error would bypass it entirely.
   */
  private function scan(string $content, string $source, ?string $username, ?string $email): Verdict {
    if (trim($content) === '') {
      return Verdict::allow(Verdict::REASON_EMPTY_CONTENT);
    }

    if (!$this->clientFactory->isConfigured()) {
      if (!$this->clientFactory->hasValidApiUrl()) {
        $this->logger->error('Spamtroll API base URL is not a usable http(s) URL — content (@source) allowed through unscanned.', [
          '@source' => $source,
        ]);
        return Verdict::allow(Verdict::REASON_BAD_CONFIG);
      }
      return Verdict::allow(Verdict::REASON_NOT_CONFIGURED);
    }

    // A short circuit costs nothing and saves the visitor the full budget.
    // While the key is revoked, the quota is spent or the limiter is saying
    // no, every request gets the same answer, and the scan fails open in any
    // case — so repeating it only slows the submission down and holds the
    // database transaction open while it does.
    if ($this->circuitBreaker->isOpen()) {
      $this->logger->info('Spamtroll circuit open (@reason) — content (@source) allowed through unscanned', [
        '@reason' => $this->circuitBreaker->reason(),
        '@source' => $source,
      ]);
      return Verdict::allow(Verdict::REASON_BREAKER_OPEN);
    }

    $request = $this->requestStack->getCurrentRequest();
    $ip = $request !== NULL ? $request->getClientIp() : NULL;

    $timeout = (int) ($this->configFactory->get('spamtroll.settings')->get('timeout') ?: 3);
    $this->httpClient->setDeadline(hrtime(TRUE) + ($timeout * 1_000_000_000));

    try {
      $response = $this->clientFactory->create()->checkSpam(new CheckSpamRequest(
        $content,
        $source,
        $ip !== NULL && $ip !== '' ? $ip : NULL,
        $username,
        $email,
      ));

      // Quota exhausted on the API side. The plan ran out of daily
      // scans — that's a billing condition, not spam. Record it for
      // the admin dashboard panel and let the content through.
      if ($response->httpCode === 402) {
        $this->recordQuotaSkipped($response);
        $this->circuitBreaker->recordFailure(
          CircuitBreaker::KIND_QUOTA,
          self::secondsUntilQuotaReset($response->getQuotaUsage()),
        );
        $this->logger->info('Spamtroll quota exceeded (@source) — message allowed through unscanned', [
          '@source' => $source,
        ]);
        return Verdict::allow(Verdict::REASON_QUOTA);
      }

      if ($response->httpCode === 429) {
        $this->circuitBreaker->recordFailure(
          CircuitBreaker::KIND_RATE_LIMITED,
          RetryAfter::parse($this->httpClient->getLastHeaders()['retry-after'] ?? NULL),
        );
        $this->logger->warning('Spamtroll rate limit hit (@source) — content allowed through unscanned', [
          '@source' => $source,
        ]);
        return Verdict::allow(Verdict::REASON_RATE_LIMITED);
      }

      if (!$response->success) {
        if ($response->httpCode === 403) {
          // The account is suspended or the platform is switched off. Neither
          // heals within a request, and both leave the site unprotected
          // silently — hence the error level and the recorded timestamp.
          $this->circuitBreaker->recordFailure(CircuitBreaker::KIND_AUTH);
          $this->logger->error('Spamtroll refused the request (@source): the account or platform is disabled.', [
            '@source' => $source,
          ]);
          return Verdict::allow(Verdict::REASON_AUTH_ERROR);
        }

        $this->logger->warning('Spamtroll API returned an error (@source): @err', [
          '@source' => $source,
          '@err' => $response->error ?? 'unknown',
        ]);
        return Verdict::allow(Verdict::REASON_API_ERROR);
      }

      // A 200 is not by itself a verdict. A captive portal, WAF or misrouted
      // proxy answers 200 with HTML or an empty body, which the SDK decodes
      // into an empty payload and getStatus() reports as `safe`. Treating
      // that as a scan would reset the breaker and log "scanned" for content
      // nobody scanned.
      if (!self::carriesVerdict($response)) {
        $this->circuitBreaker->recordFailure(CircuitBreaker::KIND_TRANSPORT);
        $this->logger->warning('Spamtroll API returned HTTP @code without a verdict (@source) — content allowed through unscanned', [
          '@code' => $response->httpCode,
          '@source' => $source,
        ]);
        return Verdict::allow(Verdict::REASON_NO_VERDICT);
      }

      $this->circuitBreaker->recordSuccess();

      // The backend's verdict, not a second opinion computed here. The
      // module used to discard `status` and re-derive the decision from
      // min(1.0, spam_score / 30) against local thresholds of 0.7 and 0.4,
      // while the backend decides on the raw scale at 15.0 and 5.0 — a gap
      // of 21.0 and 12.0. Content the API had marked `blocked` was merely
      // held, and content marked `suspicious` was published. The gap was
      // also unfixable from the outside: the backend lets a platform
      // override its own threshold, so lowering it in the dashboard changed
      // what the API returned and nothing about what the site did.
      $verdict = Verdict::fromResponse($response, $this->actionMap);
    }
    catch (AuthenticationException $e) {
      // 401. The SDK turns this into an exception rather than a response, so
      // it has to be recognised by type, not by an error code — the backend
      // has no INVALID_API_KEY code at all.
      $this->circuitBreaker->recordFailure(CircuitBreaker::KIND_AUTH);
      $this->logger->error('Spamtroll rejected the API key (@source) — content allowed through unscanned: @msg', [
        '@source' => $source,
        '@msg' => $e->getMessage(),
      ]);
      return Verdict::allow(Verdict::REASON_AUTH_ERROR);
    }
    catch (\Throwable $e) {
      // Fail-open: allow the content through and log for diagnostics.
      $this->circuitBreaker->recordFailure(CircuitBreaker::KIND_TRANSPORT);
      $this->logger->warning('Spamtroll scan failed (@source) — allowing content through: @class: @msg @file:@line', [
        '@source' => $source,
        '@class' => get_class($e),
        '@msg' => $e->getMessage(),
        '@file' => $e->getFile(),
        '@line' => $e->getLine(),
      ]);
      return Verdict::allow(Verdict::REASON_TRANSPORT_ERROR);
    }
    finally {
      $this->httpClient->setDeadline(NULL);
    }

    $this->safeLog(new LogEntry(
      source: $source,
      status: $verdict->status,
      action: $verdict->action,
      score: $verdict->rawScore,
      contentHash: md5($content),
      ip: $ip ?? '',
      email: $email ?? '',
      username: $username ?? '',
      symbols: $verdict->symbols,
    ));

    return $verdict;
  }

  /**
   * TRUE when the response body actually contains a scan result.
   *
   * The backend contract always includes `status`; a legacy or partial body
   * may carry only `spam_score`. Either proves a classification arrived. A
   * body with neither — an empty body, HTML from a proxy — is not a verdict.
   *
   * @param \Spamtroll\Sdk\Response\CheckSpamResponse $response
   *   A response the API answered with HTTP 2xx.
   *
   * @return bool
   *   TRUE when the payload carries a status or score.
   */
  private static function carriesVerdict(CheckSpamResponse $response): bool {
    $payload = isset($response->data['data']) && is_array($response->data['data'])
      ? $response->data['data']
      : $response->data;

    return isset($payload['status']) || isset($payload['spam_score']);
  }

  /**
   * Seconds until the scan quota resets, from the 402 usage block.
   *
   * The contract documents reset_at as UTC midnight in the
   * 2006-01-02T15:04:05Z layout, but it is optional, so an unparseable or
   * missing value has to fall back rather than open the circuit forever.
   *
   * @param array<string, mixed> $usage
   *   The error.usage block from a 402 response.
   *
   * @return int|null
   *   Seconds to wait, or NULL to use the default cooldown.
   */
  private static function secondsUntilQuotaReset(array $usage): ?int {
    $resetAt = $usage['reset_at'] ?? NULL;
    if (!is_string($resetAt) || $resetAt === '') {
      return NULL;
    }

    $timestamp = strtotime($resetAt);
    if ($timestamp === FALSE) {
      return NULL;
    }

    $seconds = $timestamp - time();
    return $seconds > 0 ? $seconds : NULL;
  }

  /**
   * Writes a log row, never letting a storage failure reach the caller.
   *
   * Logger::log() has its own guard, but this one is what makes the guarantee
   * structural: a future logger, or a decorator installed by another module,
   * cannot turn bookkeeping into a lost comment.
   *
   * @param \Drupal\spamtroll\Service\LogEntry $entry
   *   The row to persist.
   */
  private function safeLog(LogEntry $entry): void {
    try {
      $this->scanLogger->log($entry);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Could not record Spamtroll scan: @class: @msg', [
        '@class' => get_class($e),
        '@msg' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Records a quota-exhausted scan in Drupal state.
   *
   * Storage is a single state key with per-day counts pruned to 30 days plus
   * the most recent usage block from the API. Drupal\Core\State is the
   * idiomatic place for "small dynamic data not part of config" and keeps us
   * from minting a new schema for what is essentially a counter.
   *
   * @param \Spamtroll\Sdk\Response\CheckSpamResponse $response
   *   The 402 response carrying the usage block.
   */
  private function recordQuotaSkipped(CheckSpamResponse $response): void {
    $usage = $response->getQuotaUsage();
    $this->withQuotaLock(function () use ($usage): void {
      $stored = $this->state->get('spamtroll.quota_skipped_log', []);
      if (!is_array($stored)) {
        $stored = [];
      }
      $byDay = isset($stored['days']) && is_array($stored['days']) ? $stored['days'] : [];
      $today = gmdate('Y-m-d');
      $byDay[$today] = (isset($byDay[$today]) ? (int) $byDay[$today] : 0) + 1;

      $cutoff = gmdate('Y-m-d', strtotime('-30 days'));
      foreach (array_keys($byDay) as $day) {
        if (!is_string($day) || $day < $cutoff) {
          unset($byDay[$day]);
        }
      }

      $this->state->set('spamtroll.quota_skipped_log', [
        'days' => $byDay,
        'last_at' => time(),
        'last_usage' => is_array($usage) ? $usage : [],
      ]);
    });
  }

  /**
   * Runs quota bookkeeping while holding the quota lock, when available.
   *
   * @param \Closure $work
   *   The read-modify-write cycle to serialize.
   */
  private function withQuotaLock(\Closure $work): void {
    if ($this->lock === NULL) {
      $work();
      return;
    }
    $attempts = 0;
    do {
      if ($this->lock->acquire(self::QUOTA_LOCK_NAME)) {
        try {
          $work();
        }
        finally {
          $this->lock->release(self::QUOTA_LOCK_NAME);
        }
        return;
      }
      $this->lock->wait(self::QUOTA_LOCK_NAME);
      $attempts++;
    } while ($attempts < 2);
    $work();
  }

  /**
   * Statistics for the admin-form quota panel.
   *
   * Surfaces "X messages skipped because the scan quota was exhausted,
   * see the current scan limits".
   *
   * @param int $days
   *   Size of the trailing window, in days.
   *
   * @return array{total: int, today: int, days: array<string,int>, last_usage: array<string,mixed>, last_at: int}
   *   Aggregated counts over the trailing window.
   */
  public function getQuotaSkippedStats(int $days = 7): array {
    $stored = $this->state->get('spamtroll.quota_skipped_log', []);
    if (!is_array($stored)) {
      $stored = [];
    }
    $byDay = isset($stored['days']) && is_array($stored['days']) ? $stored['days'] : [];
    $cutoff = gmdate('Y-m-d', strtotime('-' . max(1, $days) . ' days'));
    $window = [];
    $total = 0;
    foreach ($byDay as $day => $count) {
      if (!is_string($day) || !is_int($count) || $day < $cutoff) {
        continue;
      }
      $window[$day] = $count;
      $total += $count;
    }
    $today = gmdate('Y-m-d');
    return [
      'total' => $total,
      'today' => isset($byDay[$today]) && is_int($byDay[$today]) ? $byDay[$today] : 0,
      'days' => $window,
      'last_usage' => isset($stored['last_usage']) && is_array($stored['last_usage']) ? $stored['last_usage'] : [],
      'last_at' => isset($stored['last_at']) && is_int($stored['last_at']) ? $stored['last_at'] : 0,
    ];
  }

}
