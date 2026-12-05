<?php

declare(strict_types=1);

namespace Drupal\commerce_nocustpay;

use NoCustPay\Client;

final readonly class GatewaySettings {

  public function __construct(
    public string $apiKey,
    public string $webhookSecret,
    public bool $sandbox,
    public bool $debug,
  ) {
  }

  /**
   * @param array{api_key?: string, webhook_secret?: string, sandbox?: bool, debug?: bool} $configuration
   */
  public static function fromConfiguration(array $configuration): self {
    return new self(
      $configuration['api_key'] ?? '',
      $configuration['webhook_secret'] ?? '',
      (bool) ($configuration['sandbox'] ?? FALSE),
      (bool) ($configuration['debug'] ?? FALSE),
    );
  }

  public function client(): Client {
    return Client::make($this->apiKey, $this->sandbox);
  }

}
