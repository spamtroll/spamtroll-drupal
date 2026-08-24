<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Service;

use Drupal\Core\Http\ClientFactory;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Psr\Log\LoggerInterface;
use Spamtroll\Sdk\Exception\ConnectionException;
use Spamtroll\Sdk\Exception\TimeoutException;
use Spamtroll\Sdk\Http\HttpResponse;

/**
 * Routes Spamtroll SDK requests through Drupal's Guzzle stack.
 *
 * Going through the Drupal HTTP client factory keeps proxy settings,
 * SSL overrides, middlewares, and any project-level Guzzle handlers in
 * play for every API call.
 */
final class DrupalHttpClient implements ObservableHttpClientInterface {

  /**
   * Longest the connect phase may take, in seconds.
   *
   * Connecting is either fast or hopeless. Giving it the whole budget means
   * a blackholed host — a firewall that drops rather than refuses — spends
   * every second the visitor is willing to wait on a TCP handshake that will
   * never complete, leaving nothing for the response itself.
   */
  private const MAX_CONNECT_SECONDS = 2;

  /**
   * Guzzle client built from Drupal's HTTP client factory.
   */
  private ClientInterface $client;

  /**
   * Headers of the most recent response, keyed by lowercased name.
   *
   * @var array<string, string>
   */
  private array $lastHeaders = [];

  /**
   * Monotonic deadline in nanoseconds, or NULL when unbounded.
   */
  private ?float $deadline = NULL;

  public function __construct(
    ClientFactory $client_factory,
    private readonly LoggerInterface $logger,
  ) {
    $this->client = $client_factory->fromOptions([
      'http_errors' => FALSE,
    ]);
  }

  /**
   * Sets a hard wall-clock deadline for subsequent calls.
   *
   * The SDK's retry loop knows nothing but its own attempt counter, so an
   * upper bound on total latency cannot be expressed by configuration alone:
   * raise maxRetries later and the bound quietly disappears. Checking a
   * monotonic deadline here makes the bound structural instead.
   *
   * @param float|null $deadline
   *   A value from hrtime(TRUE), or NULL to remove the deadline.
   */
  public function setDeadline(?float $deadline): void {
    $this->deadline = $deadline;
  }

  /**
   * Headers of the most recent response.
   *
   * The SDK's Client::dispatch() reduces a response to
   * [success, code, decoded, error] and drops the headers on the way, so
   * Retry-After and the X-RateLimit-* family are unreachable through
   * checkSpam(). Since this adapter is a container singleton and the same
   * instance is handed to the SDK, the caller can read them from here
   * immediately after the call, with no change to the SDK.
   *
   * @return array<string, string>
   *   Header values keyed by lowercased name.
   */
  public function getLastHeaders(): array {
    return $this->lastHeaders;
  }

  /**
   * {@inheritdoc}
   */
  public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse {
    $this->lastHeaders = [];

    if ($this->deadline !== NULL && hrtime(TRUE) >= $this->deadline) {
      throw TimeoutException::afterSeconds($timeout);
    }

    $options = [
      'headers' => $headers,
      'timeout' => $timeout,
      'connect_timeout' => min(self::MAX_CONNECT_SECONDS, $timeout),
      'http_errors' => FALSE,
      // Drupal's ClientFactory::fromOptions() sets no 'allow_redirects', so
      // Guzzle's default of five hops applies, and on a cross-origin hop it
      // strips only Authorization and Cookie. X-API-Key is in neither list,
      // so a 302 from a misconfigured api_url handed the platform key —
      // long-lived, and revocable only by rotation — to whatever host the
      // Location named. The SDK's own CurlHttpClient sets
      // CURLOPT_FOLLOWLOCATION = false; this is the equivalent.
      'allow_redirects' => FALSE,
    ];

    if ($method === 'POST' && $body !== NULL) {
      $options['body'] = $body;
    }

    try {
      $response = $this->client->request($method, $url, $options);
    }
    catch (ConnectException $e) {
      $message = $e->getMessage();
      if (stripos($message, 'timed out') !== FALSE || stripos($message, 'timeout') !== FALSE) {
        $this->logger->warning('Spamtroll API timeout after @s s: @msg', [
          '@s' => $timeout,
          '@msg' => $message,
        ]);
        throw TimeoutException::afterSeconds($timeout);
      }
      $this->logger->warning('Spamtroll API connection failure: @msg', ['@msg' => $message]);
      throw ConnectionException::fromMessage($message);
    }
    catch (RequestException $e) {
      // RequestException with a response means we got an HTTP-level
      // failure. Surface that to the SDK as a normal HttpResponse so it
      // can apply its own retry / status-code logic instead of treating
      // it as a network outage.
      $response = $e->getResponse();
      if ($response === NULL) {
        $this->logger->warning('Spamtroll API request failure: @msg', ['@msg' => $e->getMessage()]);
        throw ConnectionException::fromMessage($e->getMessage());
      }
    }
    catch (GuzzleException $e) {
      $this->logger->warning('Spamtroll API transport failure: @msg', ['@msg' => $e->getMessage()]);
      throw ConnectionException::fromMessage($e->getMessage());
    }
    catch (\Throwable $e) {
      // HttpClientInterface's contract is that implementations translate
      // network-level failures into ConnectionException. GuzzleException is an
      // interface, and Guzzle raises things that do not implement it —
      // MalformedUriException for a base URL like "http://" extends
      // \InvalidArgumentException and nothing else. Without this arm such a
      // throwable travels up through Client::dispatch(), which only catches
      // ConnectionException, and out of hook_entity_presave().
      $this->logger->warning('Spamtroll API transport failure (@class): @msg', [
        '@class' => get_class($e),
        '@msg' => $e->getMessage(),
      ]);
      throw ConnectionException::fromMessage($e->getMessage());
    }

    $status = $response->getStatusCode();
    $payload = (string) $response->getBody();
    $this->lastHeaders = self::flattenHeaders($response->getHeaders());

    return new HttpResponse($status, $payload, $this->lastHeaders);
  }

  /**
   * Collapses PSR-7's multi-value headers into lowercased single strings.
   *
   * @param array<string, array<int, string>> $headers
   *   Headers as PSR-7 reports them.
   *
   * @return array<string, string>
   *   Header values keyed by lowercased name.
   */
  private static function flattenHeaders(array $headers): array {
    $flat = [];
    foreach ($headers as $name => $values) {
      $flat[strtolower((string) $name)] = implode(', ', array_map('strval', $values));
    }
    return $flat;
  }

}
