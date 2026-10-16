<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\spamtroll\Service\ClientFactory;
use Drupal\Tests\spamtroll\Support\RecordingHttpClient;
use PHPUnit\Framework\TestCase;

/**
 * The User-Agent tracks the module version, not a hardcoded string.
 *
 * @covers \Drupal\spamtroll\Service\ClientFactory
 */
final class ClientFactoryTest extends TestCase {

  /**
   * The client advertises the version from spamtroll.info.yml.
   *
   * The expected value is read from info.yml itself, so this pins the
   * derivation rather than the number: a release bump keeps passing, while a
   * hardcoded string drifts and fails.
   */
  public function testUserAgentCarriesModuleInfoVersion(): void {
    $client = $this->buildFactory()->create();

    $expected = ClientFactory::USER_AGENT_PREFIX . self::infoYmlVersion();

    self::assertSame($expected, $client->getConfig()->userAgent);
    self::assertSame($expected, ClientFactory::userAgent());
  }

  /**
   * Builds a factory with usable configuration and a stub transport.
   *
   * @return \Drupal\spamtroll\Service\ClientFactory
   *   The factory under test.
   */
  private function buildFactory(): ClientFactory {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnMap([
      ['api_key', 'k'],
      ['api_url', 'https://example.test/api/v1'],
      ['timeout', 7],
    ]);
    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')->willReturn($config);

    return new ClientFactory($factory, new RecordingHttpClient());
  }

  /**
   * The version declared by spamtroll.info.yml.
   *
   * Parsed with a regex rather than the YAML parser so the test does not
   * share the implementation's reading path.
   *
   * @return string
   *   The info.yml version.
   */
  private static function infoYmlVersion(): string {
    $contents = (string) file_get_contents(dirname(__DIR__, 3) . '/spamtroll.info.yml');

    self::assertIsString($contents);
    self::assertSame(1, preg_match('/^version:\s*[\'"]?([^\'"\s]+)[\'"]?\s*$/m', $contents, $matches));

    return $matches[1];
  }

}
