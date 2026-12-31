<?php

declare(strict_types=1);

namespace Drupal\models_3d_interactions;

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
      'rotation', 'files', 'variants', 'morphs', 'parts', 'detail', 'text',
    ];
    if (!is_array($data) || !self::keys($data, $fields) || $data['version'] !== 2
      || !self::label($data['title']) || !self::label($data['notes'], 2000, TRUE)
      || !self::digest($data['archive']) || !self::path($data['prefix'], TRUE)
      || !is_int($data['entries']) || $data['entries'] > 256
      || !is_array($data['files']) || count($data['files']) > 95
      || count($data['files']) > $data['entries']) {
      throw new \InvalidArgumentException('Choose a version 2 inventory with the complete ZIP digest, entry count and part descriptions.');
    }
    foreach (['position' => 1000000, 'rotation' => 360] as $field => $limit) {
      foreach (self::ordered($data[$field], 3) as $value) {
        if ((!is_float($value) && !is_int($value)) || !is_finite($value) || abs($value) > $limit) {
          throw new \InvalidArgumentException('Check the position and rotation of the editable parts.');
        }
      }
    }
    foreach ($data['files'] as $name => $file) {
      if (!self::path($name) || !self::path($data['prefix'] . $name)
        || !self::mesh($file) || !self::keys($file, ['size', 'sha256', 'label', 'group'])
        || !self::label($file['label']) || !self::label($file['group'])) {
        throw new \InvalidArgumentException('Each OBJ needs a safe relative path, size, digest, label and group.');
      }
    }
    if (!is_array($data['text']) || count($data['text']) > 128) {
      throw new \InvalidArgumentException('Supply up to 128 custom captions.');
    }
    foreach ($data['text'] as $key => $caption) {
      if (!is_string($key) || !preg_match('/^[a-z][A-Za-z0-9_]*$/D', $key)
        || !self::label($caption, 2000, TRUE)) {
        throw new \InvalidArgumentException('Use plain text for captions and start each key with a lowercase letter.');
      }
    }
    if (!is_array($data['morphs']) || !array_is_list($data['morphs'])) {
      throw new \InvalidArgumentException('List the shape controls in target order. Use an empty list for fixed variants.');
    }
    $blend = 0;
    foreach ($data['morphs'] as $control) {
      if (!is_array($control) || !self::keys($control, ['label', 'min', 'max', 'initial', 'unit', 'blend'])
        || !self::label($control['label']) || !self::label($control['unit'], 80, TRUE)
        || !is_bool($control['blend']) || !is_int($control['min']) || !is_int($control['max']) || !is_int($control['initial'])
        || $control['min'] < -2147483648 || $control['max'] > 2147483647
        || $control['min'] >= $control['max'] || $control['initial'] < $control['min'] || $control['initial'] > $control['max']) {
        throw new \InvalidArgumentException('Each shape control needs a label, a unit, a blend flag and a starting value within its integer range.');
      }
      if ($control['blend']) {
        $blend += $control['initial'];
        if ($control['min'] !== 0 || $control['max'] !== 100 || $blend > 100) {
          throw new \InvalidArgumentException('Blended controls use a range of 0 to 100. Their starting values cannot total more than 100.');
        }
      }
    }
    foreach (['variants', 'parts'] as $key) {
      if (!is_array($data[$key]) || !array_is_list($data[$key]) || !$data[$key]) {
        throw new \InvalidArgumentException('List at least one variant and one editable part.');
      }
    }
    $used = [];
    foreach ($data['variants'] as $variant) {
      if (!is_array($variant) || !self::keys($variant, ['label', 'files']) || !self::label($variant['label'])) {
        throw new \InvalidArgumentException('Each variant needs a label and a list of files.');
      }
      foreach (self::ordered($variant['files'], 1 + count($data['morphs'])) as $file) {
        self::assign($file, $data['files'], $used);
      }
    }
    foreach ($data['parts'] as $entry) {
      [$name, $triangles] = self::ordered($entry, 2);
      self::assign($name, $data['files'], $used);
      self::triangles($triangles);
    }
    if ($data['detail'] !== []) {
      $names = [];
      foreach (self::ordered($data['detail'], count($data['parts'])) as $file) {
        if (!self::mesh($file) || !self::keys($file, ['file', 'size', 'sha256', 'triangles'])
          || !self::path($file['file']) || isset($names[$file['file']])) {
          throw new \InvalidArgumentException('Check the filenames, sizes and digests of the high-resolution parts.');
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
      && !preg_match('~[[:cntrl:]<>]|//|(?:javascript|vbscript):|data:text/~iu', $value);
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
    if (!is_string($name) || strlen($name) > 240 || substr_count($name, '/') > 7) {
      return FALSE;
    }
    return $prefix
      ? (bool) preg_match('~^(?:[a-z0-9_][a-z0-9_ .-]*/)*$~iD', $name)
      : (bool) preg_match('~^(?:[a-z0-9_][a-z0-9_ .-]*/)*[a-z0-9_][a-z0-9_ .-]*\.obj$~iD', $name);
  }

  /**
   * Every role needs its own entry.
   */
  private static function assign(mixed $name, array $files, array &$used): void {
    if (!is_string($name) || !isset($files[$name]) || isset($used[$name])) {
      throw new \InvalidArgumentException('Each base, target and editable part must refer to a distinct, listed part.');
    }
    $used[$name] = TRUE;
  }

  /**
   * Bounds allocations before a geometry is constructed.
   */
  private static function triangles(mixed $count): void {
    if (!is_int($count) || $count < 1 || $count > 100000) {
      throw new \InvalidArgumentException('Provide the verified triangle count for each editable part.');
    }
  }

}
