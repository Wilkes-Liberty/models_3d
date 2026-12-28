<?php

namespace Drupal\models_3d;

/**
 * Inspects self-contained glTF 2.0 triangle meshes without resolving URLs.
 */
final class Gltf {

  /**
   * Validates container boundaries and counts triangles drawn by the scene.
   *
   * @param resource $stream
   *   Seekable local stream positioned at the start.
   * @param int $size
   *   File length.
   * @param bool $binary
   *   Whether to expect a GLB container.
   */
  public static function inspect($stream, int $size, bool $binary): int {
    self::check($size <= 33554432, ModelInspectionException::TOO_LARGE);
    $length = $size;
    if ($binary) {
      self::check($size >= 20);
      $header = unpack('a4magic/Vversion/Vsize/Vlength/a4type', fread($stream, 20));
      $length = $header['length'];
      self::check($header['magic'] === 'glTF' && $header['version'] === 2
        && $header['size'] === $size && $header['type'] === 'JSON'
        && $length % 4 === 0 && $length + 20 <= $size);
    }
    self::check($length > 0);
    self::check($length <= 16777216, ModelInspectionException::TOO_LARGE);
    $document = json_decode(stream_get_contents($stream, $length), TRUE, 48);
    self::check(is_array($document) && ($document['asset']['version'] ?? NULL) === '2.0');
    $objects = [$document];
    while ($objects) {
      $object = array_pop($objects);
      self::check(!isset($object['extensions']), ModelInspectionException::UNSUPPORTED);
      if (array_key_exists('uri', $object)) {
        self::check(is_string($object['uri']), ModelInspectionException::MALFORMED);
        self::check(str_starts_with($object['uri'], 'data:'), ModelInspectionException::EXTERNAL);
      }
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
    self::check(empty($document['extensionsUsed']) && empty($document['extensionsRequired']), ModelInspectionException::UNSUPPORTED);
    foreach (['buffers', 'bufferViews', 'accessors', 'meshes', 'nodes', 'scenes'] as $key) {
      self::check(is_array($document[$key] ?? NULL) && array_is_list($document[$key]) && $document[$key] !== []);
    }
    $buffers = [];
    foreach ($document['buffers'] as $i => $buffer) {
      $bytes = $buffer['byteLength'] ?? NULL;
      self::check(is_int($bytes) && $bytes > 0);
      if ($i === 0 && $bin !== NULL) {
        self::check(!isset($buffer['uri']) && $bytes <= $bin && $bin - $bytes <= 3);
        $buffers[$i] = stream_get_contents($stream, $bytes);
        self::check(is_string($buffers[$i]) && strlen($buffers[$i]) === $bytes);
      }
      else {
        $buffers[$i] = self::embedded($buffer['uri'] ?? NULL, ['application/octet-stream', 'application/gltf-buffer']);
        self::check(strlen($buffers[$i]) === $bytes);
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
      self::check(is_string($type) && is_int($component) && isset($widths[$type], $components[$component]));
      self::check(!isset($accessor['sparse']), ModelInspectionException::UNSUPPORTED);
      $width = $widths[$type] * $components[$component];
      $step = $view['byteStride'] ?? $width;
      $count = $accessor['count'] ?? NULL;
      $offset = $accessor['byteOffset'] ?? 0;
      self::check(is_int($step) && $step >= $width && $step <= 252 && is_int($offset) && $offset >= 0
        && is_int($count) && $count > 0 && $count <= 3000000
        && $offset + ($count - 1) * $step + $width <= $view['byteLength']);
    }
    $triangles = [];
    $remaining = 1000000;
    foreach ($document['meshes'] as $index => $mesh) {
      $triangles[$index] = 0;
      self::check(is_array($mesh['primitives'] ?? NULL) && array_is_list($mesh['primitives']) && $mesh['primitives']);
      foreach ($mesh['primitives'] as $primitive) {
        self::check(($primitive['mode'] ?? 4) === 4, ModelInspectionException::UNSUPPORTED);
        $positions = self::entry($document['accessors'], $primitive['attributes']['POSITION'] ?? NULL);
        self::check($positions['type'] === 'VEC3' && $positions['componentType'] === 5126);
        $count = $positions['count'];
        $indices = NULL;
        if (isset($primitive['indices'])) {
          $indices = self::entry($document['accessors'], $primitive['indices']);
          self::check($indices['type'] === 'SCALAR');
          $count = $indices['count'];
        }
        // Bound the work before decoding, including shared accessors.
        self::check($count % 3 === 0 && intdiv($count, 3) <= $remaining);
        $remaining -= intdiv($count, 3);
        $triangles[$index] += intdiv($count, 3);
        self::geometry($document['bufferViews'], $buffers, $positions, $indices, $count);
      }
    }
    // A node may have only one parent. Bound traversal and reject cycles.
    $scene = self::entry($document['scenes'], $document['scene'] ?? 0);
    $stack = $scene['nodes'] ?? NULL;
    self::check(is_array($stack) && count($document['nodes']) <= 10000);
    $visited = [];
    $total = 0;
    while ($stack) {
      $index = array_pop($stack);
      $node = self::entry($document['nodes'], $index);
      self::check(!isset($visited[$index]) && is_array($node['children'] ?? []));
      $visited[$index] = TRUE;
      if (isset($node['mesh'])) {
        self::entry($document['meshes'], $node['mesh']);
        // Each node draws its mesh again, so shared geometry adds up.
        $total += $triangles[$node['mesh']];
      }
      foreach ($node['children'] ?? [] as $child) {
        $stack[] = $child;
      }
    }
    self::check($total > 0 && $total <= 1000000);
    return $total;
  }

  /**
   * Validates indexed and sequential faces using the original binary floats.
   */
  private static function geometry(array $views, array $buffers, array $positions, ?array $indices, int $count): void {
    $view = $views[$positions['bufferView']];
    $bytes = $buffers[$view['buffer']];
    $start = ($view['byteOffset'] ?? 0) + ($positions['byteOffset'] ?? 0);
    $stride = $view['byteStride'] ?? 12;
    self::check($start % 4 === 0 && $stride % 4 === 0);
    if ($indices !== NULL) {
      $index_view = $views[$indices['bufferView']];
      $index_bytes = $buffers[$index_view['buffer']];
      $offset = ($index_view['byteOffset'] ?? 0) + ($indices['byteOffset'] ?? 0);
      [$format, $width] = match ($indices['componentType']) {
        5121 => ['C', 1],
        5123 => ['v', 2],
        5125 => ['V', 4],
        default => throw new ModelInspectionException(ModelInspectionException::UNSUPPORTED),
      };
      self::check(!isset($index_view['byteStride']) && $offset % $width === 0);
    }
    $points = [];
    for ($i = 0; $i < $count; $i++) {
      $index = $i;
      if ($indices !== NULL) {
        $index = unpack($format, $index_bytes, $offset + $i * $width)[1];
        self::check($index < $positions['count']);
      }
      $points[] = array_values(unpack('g3', $bytes, $start + $index * $stride));
      if (count($points) === 3) {
        Mesh::triangle(...$points);
        $points = [];
      }
    }
  }

  /**
   * Resolves a required integer index into the current document only.
   */
  private static function entry(array $list, mixed $index): array {
    self::check(is_int($index) && is_array($list[$index] ?? NULL));
    return $list[$index];
  }

  /**
   * Verifies the embedded encoding and returns the decoded bytes.
   */
  private static function embedded(mixed $uri, array $types): string {
    self::check(is_string($uri));
    foreach ($types as $type) {
      $prefix = 'data:' . $type . ';base64,';
      if (str_starts_with($uri, $prefix)) {
        $bytes = base64_decode(substr($uri, strlen($prefix)), TRUE);
        self::check($bytes !== FALSE && $bytes !== '');
        return $bytes;
      }
    }
    throw new ModelInspectionException(ModelInspectionException::EXTERNAL);
  }

  /**
   * Rejects malformed input without exposing file contents in errors.
   */
  private static function check(bool $valid, string $reason = ModelInspectionException::MALFORMED): void {
    if (!$valid) {
      throw new ModelInspectionException($reason);
    }
  }

}
