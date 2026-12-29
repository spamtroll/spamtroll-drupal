<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Service;

use Spamtroll\Sdk\Response\CheckSpamResponse;

/**
 * The outcome of a single scan, and the module's fail-open guarantee.
 *
 * Fail-open is a property of this type rather than a rule contributors have
 * to remember. The constructor is private and there is exactly one way to
 * produce an action other than "allow": fromResponse(), which takes a
 * CheckSpamResponse the API answered successfully. Every other path — a
 * timeout, a malformed URL, an open circuit, a missing key, an exhausted
 * quota — reaches allow(), because there is nothing else for it to reach.
 *
 * That matters because of where this ends up. hook_entity_presave() runs
 * inside the transaction of the entity save, so "block" is not a mild
 * outcome: it is a visitor losing the registration or the comment they just
 * wrote. The failure mode this type rules out is the one where an outage on
 * our side becomes a rejection on theirs.
 */
final class Verdict {

  public const ACTION_ALLOW = 'allow';
  public const ACTION_MODERATE = 'moderate';
  public const ACTION_BLOCK = 'block';

  public const STATUS_SAFE = 'safe';
  public const STATUS_SUSPICIOUS = 'suspicious';
  public const STATUS_BLOCKED = 'blocked';

  /**
   * Why the verdict is what it is. Telemetry, not control flow.
   */
  public const REASON_SCANNED = 'scanned';
  public const REASON_EMPTY_CONTENT = 'empty_content';
  public const REASON_NOT_CONFIGURED = 'not_configured';
  public const REASON_BAD_CONFIG = 'bad_config';
  public const REASON_BREAKER_OPEN = 'breaker_open';
  public const REASON_QUOTA = 'quota';
  public const REASON_RATE_LIMITED = 'rate_limited';
  public const REASON_AUTH_ERROR = 'auth_error';
  public const REASON_API_ERROR = 'api_error';
  public const REASON_TRANSPORT_ERROR = 'transport_error';
  public const REASON_NO_VERDICT = 'no_verdict';

  /**
   * Constructs a Verdict. Reachable only through allow() and fromResponse().
   *
   * @param string $action
   *   One of the ACTION_* constants.
   * @param string $status
   *   The verdict the API returned, or 'safe' when there was none.
   * @param float $rawScore
   *   Raw additive score, on the backend's open-ended scale.
   * @param array<int, string> $symbols
   *   Symbols the API reported.
   * @param string $reason
   *   One of the REASON_* constants.
   * @param string|null $submissionId
   *   Identifier the API assigned, when it assigned one.
   */
  private function __construct(
    public readonly string $action,
    public readonly string $status,
    public readonly float $rawScore,
    public readonly array $symbols,
    public readonly string $reason,
    public readonly ?string $submissionId,
  ) {}

  /**
   * The only constructor that can produce an action other than "allow".
   *
   * @param \Spamtroll\Sdk\Response\CheckSpamResponse $response
   *   A response the API answered successfully.
   * @param \Drupal\spamtroll\Service\ActionMap $map
   *   The configured status-to-action mapping.
   *
   * @return self
   *   The verdict.
   */
  public static function fromResponse(CheckSpamResponse $response, ActionMap $map): self {
    $status = $response->getStatus();

    return new self(
      $map->forStatus($status),
      $status,
      $response->getRawSpamScore(),
      $response->getSymbols(),
      self::REASON_SCANNED,
      $response->getSubmissionId(),
    );
  }

  /**
   * Every path other than a successful scan ends here.
   *
   * @param string $reason
   *   One of the REASON_* constants.
   *
   * @return self
   *   An allowing verdict.
   */
  public static function allow(string $reason): self {
    return new self(self::ACTION_ALLOW, self::STATUS_SAFE, 0.0, [], $reason, NULL);
  }

  /**
   * TRUE when the content should be rejected outright.
   */
  public function isBlocked(): bool {
    return $this->action === self::ACTION_BLOCK;
  }

  /**
   * TRUE when the content should be held for moderation.
   */
  public function isModerated(): bool {
    return $this->action === self::ACTION_MODERATE;
  }

  /**
   * TRUE when the content should be published as submitted.
   */
  public function isAllowed(): bool {
    return $this->action === self::ACTION_ALLOW;
  }

  /**
   * TRUE when no scan actually took place.
   */
  public function wasSkipped(): bool {
    return $this->reason !== self::REASON_SCANNED;
  }

}
