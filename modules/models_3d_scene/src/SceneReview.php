<?php

declare(strict_types=1);

namespace Drupal\models_3d_scene;

/**
 * Reports dependencies in a checked ZIP without loading any external assets.
 */
final class SceneReview {

  private const LIMIT = 512;
  private const BYTES = 100663296;

  /**
   * Lists present, missing and empty resources relative to the source root.
   *
   * @param \ZipArchive $zip
   *   An open, inspected archive.
   * @param list<string> $files
   *   Geometry paths relative to the source root.
   * @param string $prefix
   *   The source root with its trailing slash, or an empty string.
   *
   * @return array<string, list<string>>
   *   Sorted paths. An empty resource cannot satisfy a reference.
   */
  public static function inspect(\ZipArchive $zip, array $files, string $prefix = ''): array {
    if ($zip->numFiles > self::LIMIT || count($files) > self::LIMIT
      || ($prefix !== '' && (!str_ends_with($prefix, '/') || self::resolve('', $prefix . 'part.obj') !== $prefix . 'part.obj'))) {
      throw new \RuntimeException('Check the archive root and number of entries.');
    }
    $present = $materials = $textures = $empty = [];
    $libraries = $images = [];
    $remaining = self::BYTES;
    $geometry = array_fill_keys($files, TRUE);
    for ($i = 0; $i < $zip->numFiles; $i++) {
      $entry = $zip->statIndex($i);
      if (!$entry || !str_starts_with($entry['name'], $prefix) || str_ends_with($entry['name'], '/')) {
        continue;
      }
      $name = substr($entry['name'], strlen($prefix));
      if (self::resolve('', $name) !== $name) {
        continue;
      }
      if (!$entry['size']) {
        $empty[$name] = TRUE;
        continue;
      }
      $present[$name] = TRUE;
      $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
      if ($extension === 'mtl') {
        // Some applications ship unreferenced companion libraries.
        $materials[$name] = TRUE;
      }
      elseif ($extension !== 'obj' || !isset($geometry[$name])) {
        if (in_array($extension, [
          'jpg', 'jpeg', 'png', 'webp', 'avif', 'gif', 'bmp', 'tga',
          'tiff', 'tif', 'dds', 'hdr', 'exr', 'ktx', 'ktx2',
        ], TRUE)) {
          $textures[$name] = TRUE;
        }
        continue;
      }
      if ($entry['size'] > $remaining || !($stream = $zip->getStream($entry['name']))) {
        throw new \RuntimeException('Cannot read a material library or geometry file.');
      }
      try {
        while (($line = fgets($stream, 4098)) !== FALSE) {
          $remaining -= strlen($line);
          if (strlen($line) > 4096 || $remaining < 0) {
            throw new \RuntimeException('Reduce the size of the resource declarations.');
          }
          if ($extension === 'obj') {
            if (preg_match('/^\s*mtllib\s+([^#\r\n]+)/i', $line, $matches)) {
              // A library name may have spaces and a line can name several.
              foreach (preg_split('/(?<=\.mtl)["\']?\s+/i', trim($matches[1])) as $path) {
                self::add($libraries, $name, $path);
              }
            }
          }
          elseif (preg_match('/^\s*(?:map_\w+|bump|disp|decal|refl|norm)\s+([^#\r\n]+)/i', $line, $matches)) {
            self::add($images, $name, self::texture($matches[1]));
          }
        }
        if (!feof($stream)) {
          throw new \RuntimeException('Cannot finish reading the scene resources.');
        }
      }
      finally {
        fclose($stream);
      }
    }
    $result = [];
    foreach ([
      'missing_materials' => array_diff_key($libraries, $present),
      'missing_textures' => array_diff_key($images, $present),
      'empty' => $empty,
      'materials' => $materials,
      'textures' => $textures + array_intersect_key($images, $present),
    ] as $key => $paths) {
      $result[$key] = array_map('strval', array_keys($paths));
      sort($result[$key], SORT_STRING);
    }
    return $result;
  }

  /**
   * Records a reference once without allowing unbounded reports.
   */
  private static function add(array &$references, string $name, string $path): void {
    $relative = self::resolve(dirname($name), trim($path, " \t\"'"));
    if ($relative !== NULL) {
      $references[$relative] = TRUE;
      if (count($references) > self::LIMIT) {
        throw new \RuntimeException('Reduce the number of distinct resource references.');
      }
    }
  }

  /**
   * Interprets only local paths that remain inside the checked root.
   */
  private static function resolve(string $folder, string $path): ?string {
    if ($path === '' || strlen($path) > 240 || str_starts_with($path, '/') || str_ends_with($path, '/')) {
      return NULL;
    }
    $parts = $folder === '' || $folder === '.' ? [] : explode('/', $folder);
    foreach (explode('/', str_replace('\\ ', ' ', $path)) as $part) {
      if ($part === '.') {
        continue;
      }
      if ($part === '..') {
        if (array_pop($parts) === NULL) {
          return NULL;
        }
        continue;
      }
      if (!preg_match('/^[a-z0-9_][a-z0-9_ .-]*$/iD', $part) || rtrim($part, '. ') !== $part
        || preg_match('/^(con|prn|aux|nul|com[1-9]|lpt[1-9])(\.|$)/iD', $part)) {
        return NULL;
      }
      $parts[] = $part;
    }
    $name = implode('/', $parts);
    return $name !== '' && strlen($name) <= 240 && count($parts) <= 8 ? $name : NULL;
  }

  /**
   * Skips supported Wavefront texture options and preserves filename spaces.
   */
  private static function texture(string $arguments): string {
    $value = trim($arguments);
    while (str_starts_with($value, '-')) {
      if (preg_match('/^-(?:o|s|t)\s+/i', $value, $option)) {
        $value = substr($value, strlen($option[0]));
        for ($i = 0; $i < 3; $i++) {
          if (!preg_match('/^(\S+)\s+/', $value, $number) || !is_numeric($number[1])) {
            if (!$i) {
              return '';
            }
            break;
          }
          $value = substr($value, strlen($number[0]));
        }
      }
      elseif (preg_match('/^-(?:mm\s+\S+|bm|boost|texres|imfchan|type|colorspace|clamp|blendu|blendv|cc)\s+\S+\s+/i', $value, $option)) {
        $value = substr($value, strlen($option[0]));
      }
      else {
        return '';
      }
    }
    return $value;
  }

}
