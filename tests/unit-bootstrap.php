<?php

/**
 * @file
 * Autoloads module classes for isolated unit tests.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($root): void {
  $prefixes = [
    'Drupal\\models_3d\\' => $root . '/src/',
    'Drupal\\Tests\\models_3d\\' => $root . '/tests/src/',
  ];
  foreach ($prefixes as $prefix => $base) {
    if (str_starts_with($class, $prefix)) {
      $path = $base . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
      if (is_readable($path)) {
        require_once $path;
      }
    }
  }
});
