<?php

declare(strict_types=1);

namespace Drupal\models_3d_generation;

use Drupal\Core\Site\Settings;

/**
 * Resolves a single deployment-approved service and its fixed protocol.
 */
final class Provider {

  /**
   * Constructs a validated provider.
   */
  private function __construct(
    public readonly string $endpoint,
    public readonly string $protocol,
  ) {}

  /**
   * Returns a provider only for an exact allowlisted HTTPS base URL.
   */
  public static function configured(): ?self {
    $settings = Settings::get('models_3d_generation', []);
    if (!is_array($settings)) {
      return NULL;
    }
    $endpoint = $settings['endpoint'] ?? NULL;
    $allowed = $settings['allowed_endpoints'] ?? NULL;
    $protocol = $settings['protocol'] ?? NULL;
    if (!is_string($endpoint) || !is_array($allowed)
      || !in_array($endpoint, $allowed, TRUE)
      || !in_array($protocol, ['proxy', 'direct'], TRUE)
      || !preg_match('~^https://([a-z0-9.-]+\.[a-z]{2,63})/(?:[a-zA-Z0-9_-]+/)*$~D', $endpoint, $matches)
      || !filter_var($matches[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
      return NULL;
    }
    return new self($endpoint, $protocol);
  }

  /**
   * Returns the fixed upstream URL for the requested operation.
   */
  public function url(string $action): string {
    $resources = $this->protocol === 'direct'
      ? ['create' => 'create_airways', 'status' => 'status', 'model' => 'send_obj']
      : ['create' => 'create', 'status' => 'status', 'model' => 'fetch'];
    if (!isset($resources[$action])) {
      throw new \InvalidArgumentException('Unsupported generation operation.');
    }
    return $this->endpoint . $resources[$action];
  }

}
