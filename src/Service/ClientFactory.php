<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Spamtroll\Sdk\Client;
use Spamtroll\Sdk\ClientConfig;
use Spamtroll\Sdk\Exception\NotConfiguredException;
use Spamtroll\Sdk\Http\HttpClientInterface;

/**
 * Builds a configured Spamtroll SDK client for the current site.
 */
final class ClientFactory {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly HttpClientInterface $httpClient,
  ) {}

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
      'spamtroll-drupal/0.1.0',
    );

    return new Client($api_key, $client_config, $this->httpClient);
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
