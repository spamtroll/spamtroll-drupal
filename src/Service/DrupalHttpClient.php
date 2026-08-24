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
use Spamtroll\Sdk\Http\HttpClientInterface;
use Spamtroll\Sdk\Http\HttpResponse;

/**
 * Routes Spamtroll SDK requests through Drupal's Guzzle stack.
 *
 * Going through the Drupal HTTP client factory keeps proxy settings,
 * SSL overrides, middlewares, and any project-level Guzzle handlers in
 * play for every API call.
 */
final class DrupalHttpClient implements HttpClientInterface {

  /**
   * Guzzle client built from Drupal's HTTP client factory.
   */
  private ClientInterface $client;

  public function __construct(
    ClientFactory $client_factory,
    private readonly LoggerInterface $logger,
  ) {
    $this->client = $client_factory->fromOptions([
      'http_errors' => FALSE,
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse {
    $options = [
      'headers' => $headers,
      'timeout' => $timeout,
      'connect_timeout' => $timeout,
      'http_errors' => FALSE,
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

    return new HttpResponse($status, $payload, []);
  }

}
