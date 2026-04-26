<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Spamtroll\Sdk\Client;
use Spamtroll\Sdk\ClientConfig;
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
   */
  public function create(): Client {
    $config = $this->configFactory->get('spamtroll.settings');

    $api_key = (string) $config->get('api_key');
    $api_url = (string) ($config->get('api_url') ?: ClientConfig::DEFAULT_BASE_URL);
    $timeout = (int) ($config->get('timeout') ?: ClientConfig::DEFAULT_TIMEOUT);

    $client_config = new ClientConfig(
      $api_url,
      $timeout,
      ClientConfig::DEFAULT_MAX_RETRIES,
      ClientConfig::DEFAULT_RETRY_BASE_DELAY_MS,
      'spamtroll-drupal/0.1.0',
    );

    return new Client($api_key, $client_config, $this->httpClient);
  }

  /**
   * Returns TRUE when the SDK has enough configuration to be used.
   */
  public function isConfigured(): bool {
    $api_key = (string) $this->configFactory->get('spamtroll.settings')->get('api_key');
    return $api_key !== '';
  }

}
