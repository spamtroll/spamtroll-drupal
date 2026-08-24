<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Support;

use Drupal\spamtroll\Service\ObservableHttpClientInterface;
use Spamtroll\Sdk\Http\HttpResponse;

/**
 * Programmable HttpClientInterface double that records every call.
 *
 * This is the only framework-external boundary the tests are allowed to
 * double (see CONTRIBUTING, "Test doubles"): a one-method SDK contract whose
 * signature the PHP engine enforces for us. Everything that touches a Drupal
 * entity is exercised against real entities in a kernel test instead.
 *
 * Two properties carry regression weight beyond the response body:
 *  - $calls proves the retry storm (K2) stays fixed and that an open circuit
 *    breaker really does skip the network;
 *  - $sleepSeconds lets a test spend wall-clock time inside send(), which is
 *    how the latency budget is measured without reaching for real sockets.
 */
final class RecordingHttpClient implements ObservableHttpClientInterface {

  /**
   * Number of times send() was entered.
   */
  public int $calls = 0;

  /**
   * Every call's arguments, in order.
   *
   * @var array<int, array{method: string, url: string, headers: array<string, string>, body: ?string, timeout: int}>
   */
  public array $requests = [];

  /**
   * Queue of programmed outcomes. Each item is an HttpResponse or a Throwable.
   *
   * When the queue runs dry the last item is repeated, so a test that only
   * cares about "what happens on failure" does not have to know how many
   * attempts the SDK makes.
   *
   * @var array<int, \Spamtroll\Sdk\Http\HttpResponse|\Throwable>
   */
  private array $queue;

  /**
   * Seconds to sleep inside send(), simulating a slow or blackholed endpoint.
   */
  private float $sleepSeconds;

  /**
   * Headers of the most recent response, keyed by lowercased name.
   *
   * @var array<string, string>
   */
  private array $lastHeaders = [];

  /**
   * Deadline handed down by the scanner, for assertions.
   */
  public ?float $deadline = NULL;

  /**
   * Constructs a RecordingHttpClient.
   *
   * @param array<int, \Spamtroll\Sdk\Http\HttpResponse|\Throwable> $queue
   *   Outcomes to serve, in order.
   * @param float $sleepSeconds
   *   Wall-clock time each call should consume.
   */
  public function __construct(array $queue = [], float $sleepSeconds = 0.0) {
    $this->queue = array_values($queue);
    $this->sleepSeconds = $sleepSeconds;
  }

  /**
   * Convenience constructor: always answers with the same JSON body.
   *
   * @param int $status
   *   HTTP status code to return.
   * @param array<string, mixed> $payload
   *   Decoded response body.
   * @param array<string, string> $headers
   *   Response headers, lowercased keys.
   */
  public static function respondingWith(int $status, array $payload, array $headers = []): self {
    return new self([new HttpResponse($status, (string) json_encode($payload), $headers)]);
  }

  /**
   * Convenience constructor: always throws the same Throwable.
   */
  public static function throwing(\Throwable $error): self {
    return new self([$error]);
  }

  /**
   * {@inheritdoc}
   */
  public function setDeadline(?float $deadline): void {
    $this->deadline = $deadline;
  }

  /**
   * {@inheritdoc}
   */
  public function getLastHeaders(): array {
    return $this->lastHeaders;
  }

  /**
   * {@inheritdoc}
   */
  public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse {
    $this->calls++;
    $this->requests[] = [
      'method' => $method,
      'url' => $url,
      'headers' => $headers,
      'body' => $body,
      'timeout' => $timeout,
    ];

    if ($this->sleepSeconds > 0.0) {
      usleep((int) round($this->sleepSeconds * 1_000_000));
    }

    if ($this->queue === []) {
      return new HttpResponse(200, '{"success":true,"data":{"status":"safe","spam_score":0}}');
    }

    $outcome = count($this->queue) > 1 ? array_shift($this->queue) : $this->queue[0];

    if ($outcome instanceof \Throwable) {
      throw $outcome;
    }

    $this->lastHeaders = $outcome->headers;

    return $outcome;
  }

  /**
   * Returns the decoded JSON body of the last request, or NULL.
   *
   * @return array<string, mixed>|null
   *   Decoded payload.
   */
  public function lastRequestPayload(): ?array {
    $last = end($this->requests);
    if ($last === FALSE || !is_string($last['body'])) {
      return NULL;
    }
    $decoded = json_decode($last['body'], TRUE);
    return is_array($decoded) ? $decoded : NULL;
  }

}
