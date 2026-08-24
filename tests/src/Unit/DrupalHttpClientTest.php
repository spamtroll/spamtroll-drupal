<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Unit;

use Drupal\Core\Http\ClientFactory as DrupalClientFactory;
use Drupal\spamtroll\Service\DrupalHttpClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Spamtroll\Sdk\Exception\ConnectionException;
use Spamtroll\Sdk\Exception\TimeoutException;

/**
 * @covers \Drupal\spamtroll\Service\DrupalHttpClient
 */
final class DrupalHttpClientTest extends TestCase {

  /**
   * Builds a DrupalHttpClient backed by a Guzzle MockHandler.
   */
  private function buildClient(MockHandler $handler): DrupalHttpClient {
    $stack = HandlerStack::create($handler);
    $guzzle = new GuzzleClient(['handler' => $stack]);

    $factory = $this->getMockBuilder(DrupalClientFactory::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['fromOptions'])
      ->getMock();
    $factory->method('fromOptions')->willReturn($guzzle);

    return new DrupalHttpClient($factory, new NullLogger());
  }

  /**
   * Returns2xx as http response.
   */
  public function testReturns2xxAsHttpResponse(): void {
    $handler = new MockHandler([
      new Psr7Response(200, [], '{"ok":true}'),
    ]);

    $client = $this->buildClient($handler);
    $response = $client->send('GET', 'https://api.test/scan/status', ['Accept' => 'application/json'], NULL, 5);

    self::assertSame(200, $response->statusCode);
    self::assertSame('{"ok":true}', $response->body);
  }

  /**
   * Returns4xx as http response.
   */
  public function testReturns4xxAsHttpResponse(): void {
    $handler = new MockHandler([
      new Psr7Response(401, [], '{"error":"bad key"}'),
    ]);

    $client = $this->buildClient($handler);
    $response = $client->send('GET', 'https://api.test/scan/status', [], NULL, 5);

    self::assertSame(401, $response->statusCode);
  }

  /**
   * Returns5xx as http response.
   */
  public function testReturns5xxAsHttpResponse(): void {
    $handler = new MockHandler([
      new Psr7Response(503, [], '{"error":"down"}'),
    ]);

    $client = $this->buildClient($handler);
    $response = $client->send('GET', 'https://api.test/scan/status', [], NULL, 5);

    self::assertSame(503, $response->statusCode);
  }

  /**
   * Timeout maps to timeout exception.
   */
  public function testTimeoutMapsToTimeoutException(): void {
    $handler = new MockHandler([
      new ConnectException(
        'cURL error 28: Operation timed out after 5000 milliseconds',
        new Psr7Request('GET', 'https://api.test/scan/status'),
      ),
    ]);

    $client = $this->buildClient($handler);
    $this->expectException(TimeoutException::class);
    $client->send('GET', 'https://api.test/scan/status', [], NULL, 5);
  }

  /**
   * Connect failure maps to connection exception.
   */
  public function testConnectFailureMapsToConnectionException(): void {
    $handler = new MockHandler([
      new ConnectException(
        'cURL error 6: Could not resolve host: api.test',
        new Psr7Request('GET', 'https://api.test/scan/status'),
      ),
    ]);

    $client = $this->buildClient($handler);
    $this->expectException(ConnectionException::class);
    $client->send('GET', 'https://api.test/scan/status', [], NULL, 5);
  }

  /**
   * Post body is forwarded.
   */
  public function testPostBodyIsForwarded(): void {
    $handler = new MockHandler([
      new Psr7Response(200, [], '{"ok":true}'),
    ]);

    $client = $this->buildClient($handler);
    $response = $client->send(
      'POST',
      'https://api.test/scan/check',
      ['Content-Type' => 'application/json'],
      '{"content":"hello"}',
      5,
    );

    self::assertSame(200, $response->statusCode);
    $request = $handler->getLastRequest();
    self::assertNotNull($request);
    self::assertSame('POST', $request->getMethod());
    self::assertSame('{"content":"hello"}', (string) $request->getBody());
  }

}
