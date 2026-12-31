<?php

declare(strict_types=1);

namespace Drupal\models_3d_scene;

use Drupal\Core\Site\Settings;
use Psr\Http\Message\StreamInterface;

/**
 * Stores immutable, inspected scene archives under a private object prefix.
 */
final class S3Storage {

  private const REGISTRY = 'models_3d_scene.s3';
  private const UNAVAILABLE = 'Private S3 scene storage is unavailable. Ask an administrator to check the storage settings and permissions.';

  /**
   * An explicit but invalid configuration must never select local storage.
   */
  public static function configured(): bool {
    return array_key_exists('models_3d_scene_s3', Settings::getAll());
  }

  /**
   * Only accepts a bucket, region and private prefix from trusted settings.
   */
  private static function settings(): array {
    $config = Settings::get('models_3d_scene_s3');
    if (!is_array($config) || count($config) !== 3
      || !is_string($config['bucket'] ?? NULL) || !is_string($config['region'] ?? NULL)
      || !is_string($config['prefix'] ?? NULL)
      || !preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D', $config['bucket'])
      || preg_match('/\.\.|\.-|-\.|^\d+\.\d+\.\d+\.\d+$/D', $config['bucket'])
      || !preg_match('/^[a-z]{2}(-[a-z]+)+-[0-9]+$/D', $config['region'])
      || strlen($config['prefix']) > 256
      || !preg_match('~^[a-zA-Z0-9_-]+(/[a-zA-Z0-9_-]+)*$~D', $config['prefix'])) {
      throw new \RuntimeException(self::UNAVAILABLE);
    }
    return $config;
  }

  /**
   * Builds the optional SDK client using its standard credential chain.
   */
  public static function createClient(): object {
    $class = 'Aws\S3\S3Client';
    if (!class_exists($class)) {
      throw new \RuntimeException(self::UNAVAILABLE);
    }
    return new $class([
      'version' => '2006-03-01',
      'region' => self::settings()['region'],
      'http' => ['connect_timeout' => 5, 'timeout' => 60],
      'retries' => 2,
    ]);
  }

  /**
   * Sends one SDK operation without leaking request details on failure.
   *
   * The optional SDK exposes operations through its magic call handler.
   */
  private static function request(string $operation, array $arguments): array|\ArrayAccess {
    try {
      return \Drupal::service('models_3d_scene.s3_client')->$operation($arguments);
    }
    catch (\Throwable) {
      throw new \RuntimeException(self::UNAVAILABLE);
    }
  }

  /**
   * Checks prerequisites before an editor spends time on a preview.
   */
  public static function stage(): string {
    self::settings();
    try {
      \Drupal::service('models_3d_scene.s3_client');
      return SceneCache::path();
    }
    catch (\Throwable) {
      throw new \RuntimeException(self::UNAVAILABLE);
    }
  }

  /**
   * Returns the original registration, including for temporary previews.
   */
  public static function record(string $uri): ?array {
    return self::valid($uri) ? \Drupal::keyValue(self::REGISTRY)->get($uri) : NULL;
  }

  /**
   * Restricts access to a single random package name.
   */
  private static function valid(string $uri): bool {
    return (bool) preg_match('~^models3ds3://[a-f0-9]{48}\.zip$~D', $uri);
  }

  /**
   * Rejects attempts to resolve or delete old files in a different location.
   */
  private static function target(string $uri, ?array $record = NULL): array {
    $config = self::settings();
    $target = ['Bucket' => $config['bucket'], 'Key' => $config['prefix'] . '/' . basename($uri)];
    if (!self::valid($uri) || ($record && $record['target'] !== $target)) {
      throw new \RuntimeException(self::UNAVAILABLE);
    }
    return $target;
  }

  /**
   * Stores only the bytes approved by the scanner, without overwriting a key.
   */
  public static function store(string $uri, string $path, string $digest): void {
    $target = self::target($uri);
    $size = filesize($path);
    if (!$size || $size > SceneArchive::MAX_BYTES || !hash_equals($digest, hash_file('sha256', $path))) {
      throw new \RuntimeException('The package changed. Preview it again.');
    }
    $body = fopen($path, 'rb');
    try {
      self::request('putObject', $target + [
        'Body' => $body,
        'ContentLength' => $size,
        'ChecksumSHA256' => base64_encode(hex2bin($digest)),
        'IfNoneMatch' => '*',
        'ContentType' => 'application/zip',
        'CacheControl' => 'private, no-store',
      ]);
      try {
        \Drupal::keyValue(self::REGISTRY)->set($uri, [
          'target' => $target,
          'size' => $size,
          'digest' => $digest,
        ]);
      }
      catch (\Throwable $error) {
        self::request('deleteObject', $target);
        throw $error;
      }
    }
    finally {
      if (is_resource($body)) {
        fclose($body);
      }
    }
  }

  /**
   * Checks availability and version before reusing an inspected snapshot.
   */
  public static function local(string $uri): string {
    if (!($record = self::record($uri))) {
      throw new \RuntimeException(self::UNAVAILABLE);
    }
    $target = self::target($uri, $record);
    $size = $record['size'];
    try {
      $head = self::request('headObject', $target);
      $tag = $head['ETag'] ?? NULL;
      if (!is_string($tag) || $tag === '' || $size < 1 || $size > SceneArchive::MAX_BYTES
        || ($head['ContentLength'] ?? NULL) !== $size) {
        throw new \RuntimeException(self::UNAVAILABLE);
      }
      return SceneCache::snapshot($uri, $tag, $record['digest'], static function ($output) use ($target, $size, $tag): void {
        $object = self::request('getObject', $target + [
          'IfMatch' => $tag,
          'Range' => 'bytes=0-' . ($size - 1),
        ]);
        $body = $object['Body'];
        $stream = $body instanceof StreamInterface ? $body->detach() : $body;
        if (!is_resource($stream)) {
          throw new \RuntimeException(self::UNAVAILABLE);
        }
        try {
          if (($object['ContentLength'] ?? NULL) !== $size || stream_copy_to_stream($stream, $output, $size + 1) !== $size) {
            throw new \RuntimeException(self::UNAVAILABLE);
          }
        }
        finally {
          fclose($stream);
        }
      });
    }
    catch (\Throwable) {
      throw new \RuntimeException(self::UNAVAILABLE);
    }
  }

  /**
   * Keeps the registration on failure so Drupal can retry cleanup.
   */
  public static function remove(string $uri): bool {
    if (!($record = self::record($uri))) {
      return FALSE;
    }
    $target = self::target($uri, $record);
    self::request('deleteObject', $target);
    \Drupal::keyValue(self::REGISTRY)->delete($uri);
    clearstatcache(TRUE, $uri);
    SceneCache::forget($uri);
    return TRUE;
  }

}
