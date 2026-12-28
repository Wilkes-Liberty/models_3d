<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d\Unit;

/**
 * Fails closed if inspection tries to open a remote URI.
 */
// phpcs:disable Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps
final class NetworkProbeStreamWrapper {

  /**
   * PHP stream context, unused.
   *
   * @var resource|null
   */
  public $context;

  /**
   * Paths passed to stream_open().
   *
   * @var string[]
   */
  public static array $opened = [];

  /**
   * {@inheritdoc}
   */
  public function stream_open($path, $mode, $options, &$opened_path): bool {
    self::$opened[] = $path;
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function url_stat($path, $flags): array|false {
    self::$opened[] = $path;
    return FALSE;
  }

}
