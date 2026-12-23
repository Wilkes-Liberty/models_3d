<?php

namespace Drupal\models_3d;

/**
 * Inspects self-contained glTF 2.0 triangle meshes without resolving URLs.
 */
final class Gltf {

  /**
   * Validates container boundaries and counts declared triangles.
   *
   * @param resource $stream
   *   Seekable local stream positioned at the start.
   * @param int $size
   *   File length.
   * @param bool $binary
   *   Whether to expect a GLB container.
   */
  public static function inspect($stream, int $size, bool $binary): int {
    self::check($size <= 33554432);
    $length = $size;
    if ($binary) {
      self::check($size >= 20);
      $header = unpack('a4magic/Vversion/Vsize/Vlength/a4type', fread($stream, 20));
      $length = $header['length'];
      self::check($header['magic'] === 'glTF' && $header['version'] === 2
        && $header['size'] === $size && $header['type'] === 'JSON'
        && $length % 4 === 0 && $length + 20 <= $size);
    }
    self::check($length > 0 && $length <= 16777216);
    $document = json_decode(stream_get_contents($stream, $length), TRUE, 48);
    self::check(is_array($document) && ($document['asset']['version'] ?? NULL) === '2.0');
    $objects = [$document];
    while ($objects) {
      $object = array_pop($objects);
      self::check(!isset($object['extensions']));
      foreach ($object as $value) {
        if (is_array($value)) {
          $objects[] = $value;
        }
      }
    }
    $bin = NULL;
    if ($binary && $size > 20 + $length) {
      self::check($size >= 28 + $length);
      $chunk = unpack('Vlength/Vtype', fread($stream, 8));
      $bin = $chunk['length'];
      self::check($chunk['type'] === 0x004E4942 && $bin % 4 === 0 && $size === 28 + $length + $bin);
    }
    self::check(empty($document['extensionsUsed']) && empty($document['extensionsRequired']));
    foreach (['buffers', 'bufferViews', 'accessors', 'meshes', 'nodes', 'scenes'] as $key) {
      self::check(is_array($document[$key] ?? NULL) && array_is_list($document[$key]) && $document[$key] !== []);
    }
    foreach ($document['buffers'] as $i => $buffer) {
      $bytes = $buffer['byteLength'] ?? NULL;
      self::check(is_int($bytes) && $bytes > 0);
      if ($i === 0 && $bin !== NULL) {
        self::check(!isset($buffer['uri']) && $bytes <= $bin && $bin - $bytes <= 3);
      }
      else {
        self::check(self::embedded($buffer['uri'] ?? NULL, ['application/octet-stream', 'application/gltf-buffer']) === $bytes);
      }
    }
    foreach ($document['bufferViews'] as $view) {
      $limit = self::entry($document['buffers'], $view['buffer'] ?? NULL)['byteLength'];
      $start = $view['byteOffset'] ?? 0;
      $bytes = $view['byteLength'] ?? NULL;
      self::check(is_int($start) && $start >= 0 && is_int($bytes) && $bytes > 0 && $start + $bytes <= $limit);
    }
    self::check(is_array($document['images'] ?? []));
    foreach ($document['images'] ?? [] as $image) {
      if (isset($image['uri'])) {
        self::embedded($image['uri'], ['image/png', 'image/jpeg']);
      }
      else {
        self::entry($document['bufferViews'], $image['bufferView'] ?? NULL);
        self::check(in_array($image['mimeType'] ?? '', ['image/jpeg', 'image/png'], TRUE));
      }
    }
    $components = [5120 => 1, 5121 => 1, 5122 => 2, 5123 => 2, 5125 => 4, 5126 => 4];
    $widths = ['SCALAR' => 1, 'VEC2' => 2, 'VEC3' => 3, 'VEC4' => 4, 'MAT4' => 16];
    foreach ($document['accessors'] as $accessor) {
      $view = self::entry($document['bufferViews'], $accessor['bufferView'] ?? NULL);
      $type = $accessor['type'] ?? NULL;
      $component = $accessor['componentType'] ?? NULL;
      self::check(is_string($type) && is_int($component) && isset($widths[$type], $components[$component]) && !isset($accessor['sparse']));
      $width = $widths[$type] * $components[$component];
      $step = $view['byteStride'] ?? $width;
      $count = $accessor['count'] ?? NULL;
      $offset = $accessor['byteOffset'] ?? 0;
      self::check(is_int($step) && $step >= $width && $step <= 252 && is_int($offset) && $offset >= 0
        && is_int($count) && $count > 0 && $count <= 3000000
        && $offset + ($count - 1) * $step + $width <= $view['byteLength']);
    }
    // A node may have only one parent. Bound traversal and reject cycles.
    $scene = self::entry($document['scenes'], $document['scene'] ?? 0);
    $stack = $scene['nodes'] ?? NULL;
    self::check(is_array($stack) && count($document['nodes']) <= 10000);
    $visited = [];
    $has_mesh = FALSE;
    while ($stack) {
      $index = array_pop($stack);
      $node = self::entry($document['nodes'], $index);
      self::check(!isset($visited[$index]) && is_array($node['children'] ?? []));
      $visited[$index] = TRUE;
      if (isset($node['mesh'])) {
        self::entry($document['meshes'], $node['mesh']);
        $has_mesh = TRUE;
      }
      foreach ($node['children'] ?? [] as $child) {
        $stack[] = $child;
      }
    }
    self::check($has_mesh);
    $total = 0;
    foreach ($document['meshes'] as $mesh) {
      self::check(is_array($mesh['primitives'] ?? NULL));
      foreach ($mesh['primitives'] as $primitive) {
        self::check(($primitive['mode'] ?? 4) === 4);
        $positions = self::entry($document['accessors'], $primitive['attributes']['POSITION'] ?? NULL);
        self::check($positions['type'] === 'VEC3' && $positions['componentType'] === 5126);
        $count = $positions['count'];
        if (isset($primitive['indices'])) {
          $indices = self::entry($document['accessors'], $primitive['indices']);
          self::check($indices['type'] === 'SCALAR' && in_array($indices['componentType'], [5121, 5123, 5125], TRUE));
          $count = $indices['count'];
        }
        self::check($count % 3 === 0);
        $total += intdiv($count, 3);
      }
    }
    self::check($total > 0 && $total <= 1000000);
    return $total;
  }

  /**
   * Resolves a required integer index into the current document only.
   */
  private static function entry(array $list, mixed $index): array {
    self::check(is_int($index) && is_array($list[$index] ?? NULL));
    return $list[$index];
  }

  /**
   * Verifies the embedded encoding and reports the decoded byte length.
   */
  private static function embedded(mixed $uri, array $types): int {
    self::check(is_string($uri));
    foreach ($types as $type) {
      $prefix = 'data:' . $type . ';base64,';
      if (str_starts_with($uri, $prefix)) {
        $bytes = base64_decode(substr($uri, strlen($prefix)), TRUE);
        self::check($bytes !== FALSE && $bytes !== '');
        return strlen($bytes);
      }
    }
    throw new \UnexpectedValueException('Expected embedded data.');
  }

  /**
   * Rejects malformed input without exposing file contents in errors.
   */
  private static function check(bool $valid): void {
    if (!$valid) {
      throw new \UnexpectedValueException('Invalid or unsupported glTF model.');
    }
  }

}
