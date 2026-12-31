<?php

declare(strict_types=1);

namespace Drupal\models_3d_scene;

use Drupal\Core\Site\Settings;

/**
 * Shares up to four verified snapshots among concurrent part requests.
 *
 * Each request keeps a private link so replacing a slot cannot change bytes
 * already in use. The caller checks remote availability on every read.
 */
final class SceneCache {

  private const UNAVAILABLE = 'The private scene workspace is unavailable.';

  /**
   * Isolates temporary files from public paths and other sites.
   */
  private static function directory(): string {
    $base = realpath(sys_get_temp_dir());
    $root = realpath(DRUPAL_ROOT);
    if (!$base || !$root || str_starts_with($base . '/', $root . '/')) {
      throw new \RuntimeException(self::UNAVAILABLE);
    }
    $user = function_exists('posix_geteuid') ? posix_geteuid() : NULL;
    $path = $base . '/scenes-' . hash_hmac('sha256', $root . ':' . $user, Settings::getHashSalt());
    if (!is_dir($path)) {
      @mkdir($path, 0700);
    }
    if (!is_dir($path) || is_link($path) || realpath($path) !== $path
      || (fileperms($path) & 0777) !== 0700 || !is_writable($path)
      || ($user !== NULL && fileowner($path) !== $user)) {
      throw new \RuntimeException(self::UNAVAILABLE);
    }
    return $path;
  }

  /**
   * Allocates a random name without creating a file before ZIP creation.
   */
  public static function path(): string {
    $path = self::directory() . '/' . bin2hex(random_bytes(24)) . '.zip';
    register_shutdown_function(static function () use ($path): void {
      if (is_file($path)) {
        unlink($path);
      }
    });
    return $path;
  }

  /**
   * Locks a bounded cache slot while refreshing or evicting its snapshot.
   */
  private static function slot(string $uri, callable $operation): mixed {
    $base = self::directory() . '/slot-' . (hexdec(substr(hash('sha256', $uri), 0, 2)) % 4);
    if (is_link($base . '.lock')) {
      throw new \RuntimeException(self::UNAVAILABLE);
    }
    $lock = fopen($base . '.lock', 'c+');
    if (!$lock || !flock($lock, LOCK_EX)) {
      throw new \RuntimeException(self::UNAVAILABLE);
    }
    try {
      clearstatcache(TRUE, $base . '.zip');
      $key = stream_get_contents($lock, 64);
      return $operation($base . '.zip', $key, $lock);
    }
    finally {
      fclose($lock);
    }
  }

  /**
   * Downloads at most once per slot and version, verifying each cache hit.
   */
  public static function snapshot(string $uri, string $tag, string $digest, callable $download): string {
    $path = self::path();
    self::slot($uri, static function ($file, $key, $lock) use ($uri, $tag, $digest, $download, $path): void {
      $id = hash('sha256', $uri . ':' . $tag);
      if (is_link($file)) {
        throw new \RuntimeException(self::UNAVAILABLE);
      }
      if (is_file($file) && ($key !== $id || filesize($file) > SceneArchive::MAX_BYTES || !hash_equals($digest, hash_file('sha256', $file)))) {
        unlink($file);
      }
      if (!is_file($file)) {
        $output = fopen($file, 'xb');
        if (!$output) {
          throw new \RuntimeException(self::UNAVAILABLE);
        }
        try {
          if (!chmod($file, 0600)) {
            throw new \RuntimeException(self::UNAVAILABLE);
          }
          $download($output);
          if (!fflush($output) || !hash_equals($digest, hash_file('sha256', $file))
            || !rewind($lock) || fwrite($lock, $id) !== 64) {
            throw new \RuntimeException(self::UNAVAILABLE);
          }
        }
        catch (\Throwable $error) {
          unlink($file);
          throw $error;
        }
        finally {
          fclose($output);
        }
      }
      if (!link($file, $path)) {
        throw new \RuntimeException(self::UNAVAILABLE);
      }
    });
    return $path;
  }

  /**
   * Evicts a slot on deletion. Other replicas check S3 before reading.
   */
  public static function forget(string $uri): void {
    self::slot($uri, static function ($file): void {
      if (is_file($file)) {
        unlink($file);
      }
    });
  }

}
