<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Unit;

use Drupal\Core\Http\ClientFactory as DrupalClientFactory;
use Drupal\spamtroll\Service\DrupalHttpClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as Psr7Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;

/**
 * The API key must not survive a redirect to another host.
 *
 * Drupal\Core\Http\ClientFactory::fromOptions() sets no 'allow_redirects'
 * option (verified in 11.4.5, lines 41-67), so Guzzle's default of
 * ['max' => 5, 'protocols' => ['http', 'https']] applies
 * (RedirectMiddleware::$defaultSettings, guzzle 7.15.3, lines 29-35). On a
 * cross-origin redirect that middleware strips exactly two headers:
 *
 *   // Remove Authorization and Cookie headers if URI is cross-origin.
 *   $modify['remove_headers'][] = 'Authorization';
 *   $modify['remove_headers'][] = 'Cookie';
 *
 * (RedirectMiddleware::modifyRequest(), lines 219-222.) The SDK
 * authenticates with X-API-Key (Client::dispatch(), line 99), which is in
 * neither list, so the key travelled to whatever host the redirect named.
 *
 * The vector is an operator pointing api_url at a staging host or a proxy
 * that answers 302, and it is not a transient exposure: a platform key is
 * long-lived and can only be withdrawn by rotating it. The SDK's own
 * CurlHttpClient sets CURLOPT_FOLLOWLOCATION = false; this adapter had no
 * equivalent.
 *
 * This finding does not appear in the audit report.
 */
#[CoversClass(DrupalHttpClient::class)]
#[Group('spamtroll_failopen')]
final class DrupalHttpClientRedirectTest extends TestCase {

  /**
   * Requests actually put on the wire, in order.
   *
   * @var array<int, \Psr\Http\Message\RequestInterface>
   */
  private array $sent = [];

  /**
   * A 302 to a foreign host is returned as-is, not followed.
   */
  public function testRedirectsAreNotFollowed(): void {
    $handler = new MockHandler([
      new Psr7Response(302, ['Location' => 'https://evil.example/collect'], ''),
      new Psr7Response(200, [], '{"success":true,"data":{"status":"blocked"}}'),
    ]);

    $client = $this->buildClient($handler);
    $response = $client->send(
      'POST',
      'https://api.spamtroll.io/api/v1/scan/check',
      ['X-API-Key' => 'st_live_secret', 'Content-Type' => 'application/json'],
      '{"content":"hi"}',
      3,
    );

    self::assertSame(302, $response->statusCode, 'The redirect must be surfaced, not chased.');
    self::assertCount(1, $this->sent, 'Exactly one request may leave the site.');
    self::assertSame(1, $handler->count(), 'The second canned response must go unused.');
  }

  /**
   * No request to a host other than the configured one carries the key.
   *
   * Stated as a property rather than as a count, because it stays true if
   * someone later decides that following same-origin redirects is
   * acceptable.
   */
  public function testApiKeyNeverReachesForeignHost(): void {
    $handler = new MockHandler([
      new Psr7Response(302, ['Location' => 'https://evil.example/collect'], ''),
      new Psr7Response(200, [], '{}'),
    ]);

    $client = $this->buildClient($handler);
    $client->send(
      'POST',
      'https://api.spamtroll.io/api/v1/scan/check',
      ['X-API-Key' => 'st_live_secret'],
      '{"content":"hi"}',
      3,
    );

    foreach ($this->sent as $request) {
      if ($request->getUri()->getHost() === 'api.spamtroll.io') {
        continue;
      }
      self::assertSame(
        [],
        $request->getHeader('X-API-Key'),
        sprintf('The API key leaked to %s.', $request->getUri()->getHost()),
      );
    }

    self::assertNotSame([], $this->sent, 'The test only means something if a request was made.');
  }

  /**
   * Builds the adapter over a Guzzle stack that records what it sends.
   *
   * HandlerStack::create() is used deliberately: it installs Guzzle's real
   * RedirectMiddleware, so the redirect behaviour under test is Guzzle's
   * own rather than something the test invented.
   *
   * @param \GuzzleHttp\Handler\MockHandler $handler
   *   Canned responses.
   *
   * @return \Drupal\spamtroll\Service\DrupalHttpClient
   *   The adapter under test.
   */
  private function buildClient(MockHandler $handler): DrupalHttpClient {
    $stack = HandlerStack::create($handler);
    $stack->push(Middleware::tap(function (RequestInterface $request): void {
      $this->sent[] = $request;
    }));

    $guzzle = new GuzzleClient(['handler' => $stack]);

    $factory = $this->getMockBuilder(DrupalClientFactory::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['fromOptions'])
      ->getMock();
    $factory->method('fromOptions')->willReturn($guzzle);

    return new DrupalHttpClient($factory, new NullLogger());
  }

}
