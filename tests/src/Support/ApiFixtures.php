<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Support;

use Spamtroll\Sdk\Exception\ConnectionException;
use Spamtroll\Sdk\Exception\TimeoutException;
use Spamtroll\Sdk\Http\HttpResponse;

/**
 * The API's real response shapes, as data.
 *
 * Every body here is copied from the backend contract (API_CONTRACT.md §6),
 * which distinguishes four incompatible error envelopes:
 *
 *   A. {"success":false,"error":{"code":…,"message":…}}   — most errors
 *   B. 402 with an extra error.usage block                — quota exhausted
 *   C. {"error":true,"message":…}                         — HTTP rate limiter
 *   D. {"error":true,"message":…}                         — Fiber error handler
 *
 * The row set is the executable form of the fail-open matrix measured in
 * DRUPAL.md §0, including the two rows that the audit proved were decided
 * wrongly before the fix: a `blocked` verdict at raw 16 and a `suspicious`
 * verdict at raw 8, both of which the module used to re-derive from a
 * normalized score against local thresholds instead of trusting the backend.
 */
final class ApiFixtures {

  /**
   * Every row of the fail-open matrix.
   *
   * @return array<string, array{outcome: \Spamtroll\Sdk\Http\HttpResponse|\Throwable, action: string, reason: string, maxCalls: int}>
   *   Keyed by the audit's row label.
   */
  public static function matrix(): array {
    return [
      '200 blocked raw 16' => [
        'outcome' => self::json(200, [
          'success' => TRUE,
          'data' => ['status' => 'blocked', 'spam_score' => 16, 'symbols' => ['BAYES_99']],
        ]),
        'action' => 'block',
        'reason' => 'scanned',
        'maxCalls' => 1,
      ],
      '200 blocked raw 25' => [
        'outcome' => self::json(200, [
          'success' => TRUE,
          'data' => ['status' => 'blocked', 'spam_score' => 25, 'symbols' => ['BAYES_99', 'URI_BL']],
        ]),
        'action' => 'block',
        'reason' => 'scanned',
        'maxCalls' => 1,
      ],
      '200 suspicious raw 8' => [
        'outcome' => self::json(200, [
          'success' => TRUE,
          'data' => ['status' => 'suspicious', 'spam_score' => 8, 'symbols' => ['MAYBE']],
        ]),
        'action' => 'moderate',
        'reason' => 'scanned',
        'maxCalls' => 1,
      ],
      '200 safe raw 20 (backend overrides score)' => [
        'outcome' => self::json(200, [
          'success' => TRUE,
          'data' => ['status' => 'safe', 'spam_score' => 20, 'symbols' => []],
        ]),
        'action' => 'allow',
        'reason' => 'scanned',
        'maxCalls' => 1,
      ],
      '402 QUOTA_EXCEEDED' => [
        'outcome' => self::json(402, self::quotaBody()),
        'action' => 'allow',
        'reason' => 'quota',
        'maxCalls' => 1,
      ],
      '429 HTTP limiter (shape C)' => [
        'outcome' => new HttpResponse(
          429,
          '{"error": true, "message": "Rate limit exceeded. Maximum 100 requests per minute."}',
          ['retry-after' => '120', 'x-ratelimit-limit' => '100', 'x-ratelimit-remaining' => '0'],
        ),
        'action' => 'allow',
        'reason' => 'rate_limited',
        'maxCalls' => 1,
      ],
      '429 RATE_LIMITED (shape A)' => [
        'outcome' => self::json(429, self::envelope('RATE_LIMITED', 'Feedback quota exceeded'), ['retry-after' => '60']),
        'action' => 'allow',
        'reason' => 'rate_limited',
        'maxCalls' => 1,
      ],
      '403 FORBIDDEN' => [
        'outcome' => self::json(403, self::envelope('FORBIDDEN', 'Platform is disabled')),
        'action' => 'allow',
        'reason' => 'auth_error',
        'maxCalls' => 1,
      ],
      '401 UNAUTHORIZED' => [
        'outcome' => self::json(401, self::envelope('UNAUTHORIZED', 'Invalid API key')),
        'action' => 'allow',
        'reason' => 'auth_error',
        'maxCalls' => 1,
      ],
      '400 BAD_REQUEST' => [
        'outcome' => self::json(400, self::envelope('BAD_REQUEST', 'Invalid request body')),
        'action' => 'allow',
        'reason' => 'api_error',
        'maxCalls' => 1,
      ],
      '422 VALIDATION_ERROR' => [
        'outcome' => self::json(422, self::envelope('VALIDATION_ERROR', 'Content is required')),
        'action' => 'allow',
        'reason' => 'api_error',
        'maxCalls' => 1,
      ],
      '500 INTERNAL_ERROR' => [
        'outcome' => self::json(500, self::envelope('INTERNAL_ERROR', 'Scan failed')),
        'action' => 'allow',
        'reason' => 'transport_error',
        'maxCalls' => 1,
      ],
      '502 HTML instead of JSON' => [
        'outcome' => new HttpResponse(502, '<html><head><title>502 Bad Gateway</title></head><body>nginx</body></html>'),
        'action' => 'allow',
        'reason' => 'transport_error',
        'maxCalls' => 1,
      ],
      '200 empty body' => [
        'outcome' => new HttpResponse(200, ''),
        'action' => 'allow',
        'reason' => 'no_verdict',
        'maxCalls' => 1,
      ],
      '200 HTML instead of JSON' => [
        'outcome' => new HttpResponse(200, '<html><body>captive portal</body></html>'),
        'action' => 'allow',
        'reason' => 'no_verdict',
        'maxCalls' => 1,
      ],
      '200 JSON without a verdict' => [
        'outcome' => self::json(200, ['success' => TRUE, 'data' => []]),
        'action' => 'allow',
        'reason' => 'no_verdict',
        'maxCalls' => 1,
      ],
      'connection refused' => [
        'outcome' => ConnectionException::fromMessage('cURL error 7: Failed to connect to api.spamtroll.io port 443: Connection refused'),
        'action' => 'allow',
        'reason' => 'transport_error',
        'maxCalls' => 1,
      ],
      'timeout' => [
        'outcome' => TimeoutException::afterSeconds(3),
        'action' => 'allow',
        'reason' => 'transport_error',
        'maxCalls' => 1,
      ],
    ];
  }

  /**
   * The 402 body from API_CONTRACT.md §6B, verbatim.
   *
   * @return array<string, mixed>
   *   Decoded body.
   */
  public static function quotaBody(): array {
    return [
      'success' => FALSE,
      'error' => [
        'code' => 'QUOTA_EXCEEDED',
        'message' => 'Scan limit reached. Upgrade your plan at /dashboard/billing.',
        'usage' => [
          'current' => 200,
          'limit' => 200,
          'plan' => 'free',
          'reset_at' => '2026-08-24T00:00:00Z',
        ],
        'request_id' => 'req-quota-1',
      ],
    ];
  }

  /**
   * Shape A: the standard error envelope.
   *
   * @return array<string, mixed>
   *   Decoded body.
   */
  public static function envelope(string $code, string $message): array {
    return [
      'success' => FALSE,
      'error' => [
        'code' => $code,
        'message' => $message,
        'request_id' => 'req-' . strtolower($code),
      ],
    ];
  }

  /**
   * Shape C: the HTTP rate limiter's body — no `code`, no `success`.
   *
   * @return array<string, mixed>
   *   Decoded body.
   */
  public static function limiterBody(): array {
    return ['error' => TRUE, 'message' => 'Rate limit exceeded. Maximum 100 requests per minute.'];
  }

  /**
   * Shape D: Fiber's own error handler.
   *
   * @return array<string, mixed>
   *   Decoded body.
   */
  public static function fiberBody(): array {
    return ['error' => TRUE, 'message' => 'Cannot POST /api/v1/scan/chek'];
  }

  /**
   * A successful scan body with the given backend verdict.
   *
   * @param string $status
   *   Backend verdict: safe, suspicious or blocked.
   * @param float $rawScore
   *   Raw additive score, on the backend's open-ended scale.
   * @param array<int, string> $symbols
   *   Symbols to report.
   *
   * @return array<string, mixed>
   *   Decoded body.
   */
  public static function verdictBody(string $status, float $rawScore, array $symbols = []): array {
    return [
      'success' => TRUE,
      'data' => [
        'status' => $status,
        'spam_score' => $rawScore,
        'symbols' => $symbols,
        'submission_id' => 'sub-1234',
      ],
    ];
  }

  /**
   * Builds an HttpResponse with a JSON-encoded body.
   *
   * @param int $status
   *   HTTP status code.
   * @param array<string, mixed> $payload
   *   Body to encode.
   * @param array<string, string> $headers
   *   Response headers.
   */
  private static function json(int $status, array $payload, array $headers = []): HttpResponse {
    return new HttpResponse($status, (string) json_encode($payload), $headers);
  }

}
