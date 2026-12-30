<?php

declare(strict_types=1);

namespace Drupal\models_3d_anatomy;

/**
 * Validates the data contract independently of names in uploaded archives.
 */
final class Inventory {

  /**
   * Validates a reviewed source description. No callbacks, URLs or scripts.
   */
  public static function read(string $json): array {
    $data = strlen($json) <= 131072 ? json_decode($json, TRUE, 12) : NULL;
    $fields = [
      'version', 'title', 'notes', 'archive', 'prefix', 'entries', 'position',
      'rotation', 'files', 'faces', 'parts', 'detail',
    ];
    if (!is_array($data) || !self::keys($data, $fields) || $data['version'] !== 1
      || !self::label($data['title']) || !self::label($data['notes'], 2000, TRUE)
      || !self::digest($data['archive']) || !self::path($data['prefix'], TRUE)
      || !is_int($data['entries']) || $data['entries'] > 256
      || !is_array($data['files']) || count($data['files']) > 95
      || count($data['files']) > $data['entries']) {
      throw new \InvalidArgumentException('Choose a version 1 inventory with the complete ZIP digest, entry count and part descriptions.');
    }
    foreach (['position' => 1000000, 'rotation' => 360] as $field => $limit) {
      foreach (self::ordered($data[$field], 3) as $value) {
        if ((!is_float($value) && !is_int($value)) || !is_finite($value) || abs($value) > $limit) {
          throw new \InvalidArgumentException('Check the alignment of the airway parts.');
        }
      }
    }
    foreach ($data['files'] as $name => $file) {
      if (!self::path($name) || !self::mesh($file) || !self::keys($file, ['size', 'sha256', 'label', 'group'])
        || !self::label($file['label']) || !self::label($file['group'])) {
        throw new \InvalidArgumentException('Each OBJ needs a safe relative path, size, digest, label and group.');
      }
    }
    $faces = ['male-closed', 'female-closed', 'male-open', 'female-open'];
    if (!is_array($data['faces']) || !self::keys($data['faces'], $faces)) {
      throw new \InvalidArgumentException('Supply the four face variants.');
    }
    $used = [];
    foreach ($data['faces'] as $targets) {
      foreach (self::ordered($targets, 6) as $file) {
        self::assign($file, $data['files'], $used);
      }
    }
    foreach (self::ordered($data['parts'], 6) as $entry) {
      [$name, $triangles] = self::ordered($entry, 2);
      self::assign($name, $data['files'], $used);
      self::triangles($triangles);
    }
    if ($data['detail'] !== []) {
      $names = [];
      foreach (self::ordered($data['detail'], 6) as $file) {
        if (!self::mesh($file) || !self::keys($file, ['file', 'size', 'sha256', 'triangles'])
          || !self::path($file['file']) || isset($names[$file['file']])) {
          throw new \InvalidArgumentException('Check the additional six-part inventory.');
        }
        $names[$file['file']] = TRUE;
        self::triangles($file['triangles']);
      }
    }
    return $data;
  }

  /**
   * Accept only named fields from this version of the format.
   */
  private static function keys(array $value, array $keys): bool {
    return count($value) === count($keys) && !array_diff($keys, array_keys($value));
  }

  /**
   * Checks the dimensions of a vector or group of parts.
   */
  private static function ordered(mixed $items, int $count): array {
    if (!is_array($items) || !array_is_list($items) || count($items) !== $count) {
      throw new \InvalidArgumentException('Check the order and number of parts, targets and coordinates.');
    }
    return $items;
  }

  /**
   * Checks display text before passing it to the scene manifest.
   */
  private static function label(mixed $value, int $max = 80, bool $optional = FALSE): bool {
    return is_string($value) && ($optional || trim($value) !== '') && mb_strlen($value) <= $max
      && !preg_match('/[[:cntrl:]<>]/u', $value);
  }

  /**
   * Requires a lowercase SHA-256 digest.
   */
  private static function digest(mixed $value): bool {
    return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value);
  }

  /**
   * Checks mesh sizes and hashes.
   */
  private static function mesh(mixed $file): bool {
    $size = $file['size'] ?? NULL;
    return is_array($file) && is_int($size) && $size > 0 && $size <= 100663296 && self::digest($file['sha256'] ?? NULL);
  }

  /**
   * Only archive-relative identifiers are accepted.
   */
  private static function path(mixed $name, bool $prefix = FALSE): bool {
    if (!is_string($name) || strlen($name) > 240) {
      return FALSE;
    }
    return $prefix
      ? (bool) preg_match('~^(?:[a-z0-9_][a-z0-9_ .-]*/)*$~iD', $name)
      : (bool) preg_match('~^(?:[a-z0-9_][a-z0-9_ .-]*/)*[a-z0-9_][a-z0-9_ .-]*\.obj$~iD', $name);
  }

  /**
   * Every anatomical role needs its own entry.
   */
  private static function assign(mixed $name, array $files, array &$used): void {
    if (!is_string($name) || !isset($files[$name]) || isset($used[$name])) {
      throw new \InvalidArgumentException('Each target and airway must refer to a distinct, listed part.');
    }
    $used[$name] = TRUE;
  }

  /**
   * Bounds allocations before a geometry is constructed.
   */
  private static function triangles(mixed $count): void {
    if (!is_int($count) || $count < 1 || $count > 100000) {
      throw new \InvalidArgumentException('Provide the verified triangle count for each airway part.');
    }
  }

}
