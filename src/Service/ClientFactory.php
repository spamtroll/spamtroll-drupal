<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Service;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Config\ConfigFactoryInterface;
use Spamtroll\Sdk\Client;
use Spamtroll\Sdk\ClientConfig;
use Spamtroll\Sdk\Exception\NotConfiguredException;
use Spamtroll\Sdk\Http\HttpClientInterface;

/**
 * Builds a configured Spamtroll SDK client for the current site.
 */
final class ClientFactory {

  /**
   * Prefix of the User-Agent sent with every API call.
   */
  public const USER_AGENT_PREFIX = 'spamtroll-drupal/';

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly HttpClientInterface $httpClient,
  ) {}

  /**
   * The User-Agent sent with every API call.
   *
   * The version is read from spamtroll.info.yml — the single source — rather
   * than hardcoded, so a release can no longer ship a stale one. Read from
   * disk (rather than the extension list service) so the constructor keeps
   * its shape and the value stays available wherever a client is built.
   *
   * @return string
   *   User-Agent string, e.g. 'spamtroll-drupal/0.2.0'.
   */
  public static function userAgent(): string {
    return self::USER_AGENT_PREFIX . self::moduleVersion();
  }

  /**
   * Returns a Client wired to the saved configuration.
   *
   * @return \Spamtroll\Sdk\Client
   *   The configured SDK client.
   *
   * @throws \Spamtroll\Sdk\Exception\NotConfiguredException
   *   When the configured API base URL is not a usable http(s) URL.
   */
  public function create(): Client {
    $config = $this->configFactory->get('spamtroll.settings');

    $api_url = $this->resolveApiUrl();
    if ($api_url === NULL) {
      throw NotConfiguredException::create();
    }

    $api_key = (string) $config->get('api_key');
    $timeout = (int) ($config->get('timeout') ?: ClientConfig::DEFAULT_TIMEOUT);

    // One attempt, no backoff. The SDK's defaults are three attempts with a
    // 0.5 s escalating sleep, which at the old 5 s timeout added up to 16.5
    // seconds of a synchronous request spent inside an open database
    // transaction — every registration and every comment, for as long as the
    // API was unreachable. Retrying is a batch-job strategy; on a path a
    // human is waiting on, and where the fallback is "let the content
    // through" anyway, the second and third attempts buy nothing and cost
    // the visitor, the connection pool and the PHP-FPM worker.
    $client_config = new ClientConfig(
      $api_url,
      $timeout,
      1,
      0,
      self::userAgent(),
    );

    return new Client($api_key, $client_config, $this->httpClient);
  }

  /**
   * The module version from spamtroll.info.yml, memoized per request.
   *
   * A scan runs on the visitor's request, so this must not re-read and
   * re-parse the file on every call. The static caches the answer; a release
   * that bumps info.yml ships a new process anyway.
   *
   * @return string
   *   The info.yml version, or '0.0.0' when it cannot be read.
   */
  private static function moduleVersion(): string {
    static $version = NULL;
    if (is_string($version)) {
      return $version;
    }

    $version = '0.0.0';
    $file = dirname(__DIR__, 2) . '/spamtroll.info.yml';
    if (is_readable($file)) {
      try {
        $info = Yaml::decode((string) file_get_contents($file));
        if (is_array($info) && isset($info['version']) && is_string($info['version']) && $info['version'] !== '') {
          $version = $info['version'];
        }
      }
      catch (\Throwable) {
        // Keep the fallback: an unreadable version must not break the scan.
      }
    }

    return $version;
  }

  /**
   * Returns TRUE when the SDK has enough configuration to be used.
   */
  public function isConfigured(): bool {
    $api_key = (string) $this->configFactory->get('spamtroll.settings')->get('api_key');
    return $api_key !== '' && $this->resolveApiUrl() !== NULL;
  }

  /**
   * Returns TRUE when the configured API base URL is usable.
   */
  public function hasValidApiUrl(): bool {
    return $this->resolveApiUrl() !== NULL;
  }

  /**
   * Validates the configured base URL, returning NULL when unusable.
   *
   * The settings form guards this field with '#type' => 'url', but the value
   * is equally reachable through `drush cset`, a config import and a
   * settings.php override — none of which go through the form. ClientConfig
   * only rtrim()s what it is given, so a value like "http://" travels all the
   * way to Guzzle, which answers with MalformedUriException. That exception
   * extends \InvalidArgumentException and does not implement GuzzleException,
   * so before this check it escaped every catch between here and
   * hook_entity_presave() and took the entity save down with it.
   *
   * @return string|null
   *   The URL, or NULL when it is not an http(s) URL with a host.
   */
  private function resolveApiUrl(): ?string {
    $raw = trim((string) ($this->configFactory->get('spamtroll.settings')->get('api_url') ?: ClientConfig::DEFAULT_BASE_URL));

    if ($raw === '' || filter_var($raw, FILTER_VALIDATE_URL) === FALSE) {
      return NULL;
    }

    $scheme = strtolower((string) parse_url($raw, PHP_URL_SCHEME));
    if (!in_array($scheme, ['http', 'https'], TRUE)) {
      return NULL;
    }

    if ((string) parse_url($raw, PHP_URL_HOST) === '') {
      return NULL;
    }

    return $raw;
  }

}
