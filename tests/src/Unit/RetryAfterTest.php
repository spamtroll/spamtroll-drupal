<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Unit;

use Drupal\spamtroll\Service\RetryAfter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Retry-After has two legal forms and both appear in practice.
 *
 * @covers \Drupal\spamtroll\Service\RetryAfter
 */
#[CoversClass(RetryAfter::class)]
final class RetryAfterTest extends TestCase {

  /**
   * Reference "now" for the HTTP-date rows: 2026-08-24T12:00:00Z.
   */
  private const NOW = 1787572800;

  /**
   * Header values and the delay they should yield.
   *
   * @return array<string, array{0: ?string, 1: ?int}>
   *   Rows of [header, expected seconds].
   */
  public static function headers(): array {
    return [
      'delta-seconds' => ['120', 120],
      'delta-seconds with padding' => ["  60\t", 60],
      'zero is clamped up' => ['0', RetryAfter::MIN_SECONDS],
      'a day is clamped down' => ['86400', RetryAfter::MAX_SECONDS],
      'IMF-fixdate' => ['Mon, 24 Aug 2026 12:02:00 GMT', 120],
      'RFC 850' => ['Monday, 24-Aug-26 12:02:00 GMT', 120],
      'asctime' => ['Mon Aug 24 12:02:00 2026', 120],
      'a date in the past is clamped up' => ['Mon, 24 Aug 2026 11:00:00 GMT', RetryAfter::MIN_SECONDS],
      'a far future date is clamped down' => ['Mon, 31 Aug 2026 12:00:00 GMT', RetryAfter::MAX_SECONDS],
      'absent' => [NULL, NULL],
      'empty' => ['', NULL],
      'garbage' => ['soon-ish', NULL],
      'negative is not delta-seconds' => ['-30', NULL],
      'float is not delta-seconds' => ['1.5', NULL],
    ];
  }

  /**
   * Parses both RFC 7231 forms and refuses everything else.
   */
  #[DataProvider('headers')]
  public function testParse(?string $header, ?int $expected): void {
    self::assertSame($expected, RetryAfter::parse($header, self::NOW));
  }

  /**
   * The asctime row above is only meaningful if the reference time is right.
   */
  public function testReferenceTimestampIsWhatTheRowsAssume(): void {
    self::assertSame('2026-08-24T12:00:00+00:00', gmdate('c', self::NOW));
  }

}
