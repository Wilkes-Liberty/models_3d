<?php

namespace Drupal\models_3d;

/**
 * Embeds one staged glTF dataset without looking up paths from the descriptor.
 */
final class GltfPackage {

  /**
   * Converts scanned local entries to a standalone glTF file.
   *
   * @param array<array-key, mixed> $entries
   *   Relative member names mapped to private paths. Both must be strings.
   *   The caller owns scanning, isolation, cleanup and publication.
   *
   * @return string
   *   Validated glTF JSON. Original buffer and texture bytes are unchanged.
   *
   * @throws \RuntimeException
   *   The set is incomplete, malformed or outside the supported limits.
   */
  public static function convert(array $entries): string {
    $descriptor = NULL;
    $names = [];
    self::check(count($entries) <= 128);
    foreach ($entries as $name => $path) {
      self::check(is_string($name) && strlen($name) <= 255
        && preg_match('@\A(?:[a-z0-9_-][a-z0-9_.-]*/){0,8}[a-z0-9_-][a-z0-9_.-]*\.(gltf|bin|png|jpe?g)\z@i', $name)
        && !isset($names[strtolower($name)]));
      $names[strtolower($name)] = TRUE;
      self::check(is_string($path) && !str_contains($path, "\0")
        && (str_starts_with($path, '/') || preg_match('@^[a-z]:[\\\\/]@i', $path))
        && !is_link($path) && is_file($path) && is_readable($path));
      if (str_ends_with(strtolower($name), '.gltf')) {
        self::check($descriptor === NULL);
        $descriptor = $name;
      }
    }
    self::check($descriptor !== NULL);
    $directory = dirname($descriptor);
    $prefix = $directory === '.' ? '' : $directory . '/';
    $json = self::read($entries[$descriptor], 1048576);
    unset($entries[$descriptor]);
    // Decode objects as objects so empty properties are not changed to lists.
    $model = json_decode($json, FALSE, 48);
    self::check(is_object($model) && is_array($model->buffers ?? NULL)
      && is_array($model->images ?? []));
    $remaining = 16777216 - strlen($json);
    $pixels = 0;
    foreach (['buffers', 'images'] as $group) {
      foreach ($model->{$group} ?? [] as $resource) {
        $uri = $resource->uri ?? NULL;
        self::check(is_string($uri));
        if (!isset($entries[$prefix . $uri])) {
          self::check(preg_match('@\A(?:[a-z0-9_-]+/){0,3}[a-z0-9_-]+\.(bin|png|jpe?g)\z@i', $uri) && strlen($uri) <= 255);
          throw new MissingResourceException($prefix . $uri);
        }
        // An exact lookup in the staged set is the only way to read bytes.
        $name = $prefix . $uri;
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $bytes = self::read($entries[$name], intdiv($remaining, 4) * 3);
        unset($entries[$name]);
        if ($group === 'buffers') {
          self::check($extension === 'bin' && ($resource->byteLength ?? NULL) === strlen($bytes));
          $mime = 'application/octet-stream';
        }
        else {
          self::check(in_array($extension, ['jpg', 'jpeg', 'png'], TRUE) && !isset($resource->bufferView));
          $mime = $extension === 'png' ? 'image/png' : 'image/jpeg';
          self::check(($resource->mimeType ?? $mime) === $mime && function_exists('imagecreatefromstring'));
          // Probe dimensions before allocating the decoded pixels. GD emits a
          // warning for invalid bytes, which we turn into a neutral error.
          $info = @getimagesizefromstring($bytes);
          self::check($info && $info['mime'] === $mime && $info[0] > 0 && $info[1] > 0);
          $pixels += $info[0] * $info[1];
          self::check($pixels <= 4194304 && @imagecreatefromstring($bytes) !== FALSE);
        }
        $resource->uri = 'data:' . $mime . ';base64,' . base64_encode($bytes);
        $remaining -= strlen($resource->uri);
        self::check($remaining >= 0);
        unset($bytes);
      }
    }
    self::check(!$entries);
    $result = json_encode($model, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION, 48);
    self::check(is_string($result) && strlen($result) <= 16777216);
    unset($model);
    $stream = fopen('php://temp', 'w+b');
    self::check($stream !== FALSE);
    try {
      self::check(fwrite($stream, $result) === strlen($result));
      Mesh::inspect($stream, 'gltf');
    }
    finally {
      fclose($stream);
    }
    return $result;
  }

  /**
   * Reads a bounded private file and rejects short or oversized transfers.
   */
  private static function read(string $path, int $limit): string {
    $bytes = @file_get_contents($path, FALSE, NULL, 0, $limit + 1);
    self::check(is_string($bytes) && $bytes !== '' && strlen($bytes) <= $limit);
    clearstatcache(TRUE, $path);
    self::check(strlen($bytes) === filesize($path));
    return $bytes;
  }

  /**
   * Never include a staging path or a fragment of a model in an error.
   */
  private static function check(bool $valid): void {
    if (!$valid) {
      throw new \UnexpectedValueException('Invalid or incomplete glTF package.');
    }
  }

}
