<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\State\StateInterface;
use Psr\Log\LoggerInterface;
use Spamtroll\Sdk\Exception\SpamtrollException;
use Spamtroll\Sdk\Request\CheckSpamRequest;
use Spamtroll\Sdk\Response\CheckSpamResponse;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Calls the Spamtroll API and turns the verdict into a local action.
 *
 * The scanner is fail-open: any API failure results in CheckResult with
 * action `allow` and the caller is expected to let the content through.
 */
final class Scanner {

  public const ACTION_ALLOW = 'allow';
  public const ACTION_MODERATE = 'moderate';
  public const ACTION_BLOCK = 'block';

  public const STATUS_SAFE = 'safe';
  public const STATUS_SUSPICIOUS = 'suspicious';
  public const STATUS_BLOCKED = 'blocked';

  public function __construct(
    private readonly ClientFactory $clientFactory,
    private readonly Logger $scanLogger,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LoggerInterface $logger,
    private readonly RequestStack $requestStack,
    private readonly StateInterface $state,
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
   * @return \Drupal\spamtroll\Service\CheckResult
   *   Verdict and supporting metadata.
   */
  public function checkUserRegistration(string $username, string $email, ?string $extra = NULL): CheckResult {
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
  public function checkComment(string $body, string $author = '', string $email = ''): CheckResult {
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
      return $response->success;
    }
    catch (SpamtrollException $e) {
      $this->logger->warning('Spamtroll connection test failed: @msg', ['@msg' => $e->getMessage()]);
      return FALSE;
    }
  }

  /**
   * Performs the scan and translates the verdict into a CheckResult.
   *
   * This method is the fail-open boundary and it never throws. It is called,
   * through EntityPresaveHook, from inside the transaction that
   * SqlContentEntityStorage::save() opens; anything escaping here rolls that
   * transaction back and loses the registration or the comment. The catch is
   * on \Throwable rather than \Exception because core's own handler
   * (SqlContentEntityStorage::save(), verified in 10.5.10 and 11.4.5) only
   * catches \Exception, so an \Error would bypass it entirely.
   */
  private function scan(string $content, string $source, ?string $username, ?string $email): CheckResult {
    if (trim($content) === '') {
      return CheckResult::allow();
    }

    if (!$this->clientFactory->isConfigured()) {
      if (!$this->clientFactory->hasValidApiUrl()) {
        $this->logger->error('Spamtroll API base URL is not a usable http(s) URL — content (@source) allowed through unscanned.', [
          '@source' => $source,
        ]);
      }
      return CheckResult::allow();
    }

    $request = $this->requestStack->getCurrentRequest();
    $ip = $request !== NULL ? $request->getClientIp() : NULL;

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
        $this->logger->info('Spamtroll quota exceeded (@source) — message allowed through unscanned', [
          '@source' => $source,
        ]);
        return CheckResult::allow();
      }

      if (!$response->success) {
        $this->logger->warning('Spamtroll API returned an error (@source): @err', [
          '@source' => $source,
          '@err' => $response->error ?? 'unknown',
        ]);
        return CheckResult::allow();
      }

      $score = $response->getSpamScore();
      $status = $this->statusFor($score);
      $action = $this->actionFor($score);
      $symbols = $response->getSymbols();
    }
    catch (\Throwable $e) {
      // Fail-open: allow the content through and log for diagnostics.
      $this->logger->warning('Spamtroll scan failed (@source) — allowing content through: @class: @msg @file:@line', [
        '@source' => $source,
        '@class' => get_class($e),
        '@msg' => $e->getMessage(),
        '@file' => $e->getFile(),
        '@line' => $e->getLine(),
      ]);
      return CheckResult::allow();
    }

    $this->safeLog(new LogEntry(
      source: $source,
      status: $status,
      action: $action,
      score: $score,
      contentHash: md5($content),
      ip: $ip ?? '',
      email: $email ?? '',
      username: $username ?? '',
      symbols: $symbols,
    ));

    return new CheckResult($action, $score, $status, $symbols);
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
   * Returns the local action for a normalized score.
   */
  private function actionFor(float $score): string {
    $config = $this->configFactory->get('spamtroll.settings');
    $spam_threshold = (float) ($config->get('spam_threshold') ?? 0.7);
    $suspicious_threshold = (float) ($config->get('suspicious_threshold') ?? 0.4);

    if ($score >= $spam_threshold) {
      return (string) ($config->get('action_blocked') ?: self::ACTION_BLOCK);
    }

    if ($score >= $suspicious_threshold) {
      $action = (string) ($config->get('action_suspicious') ?: self::ACTION_MODERATE);
      return $action === 'block' ? self::ACTION_BLOCK : self::ACTION_MODERATE;
    }

    return self::ACTION_ALLOW;
  }

  /**
   * Returns the canonical status label for a normalized score.
   */
  private function statusFor(float $score): string {
    $config = $this->configFactory->get('spamtroll.settings');
    $spam_threshold = (float) ($config->get('spam_threshold') ?? 0.7);
    $suspicious_threshold = (float) ($config->get('suspicious_threshold') ?? 0.4);

    if ($score >= $spam_threshold) {
      return self::STATUS_BLOCKED;
    }
    if ($score >= $suspicious_threshold) {
      return self::STATUS_SUSPICIOUS;
    }
    return self::STATUS_SAFE;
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

    $usage = $response->getQuotaUsage();
    $this->state->set('spamtroll.quota_skipped_log', [
      'days' => $byDay,
      'last_at' => time(),
      'last_usage' => is_array($usage) ? $usage : [],
    ]);
  }

  /**
   * Statistics for the admin-form quota panel.
   *
   * Surfaces "X messages skipped because the daily quota was exhausted,
   * upgrade your plan".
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
