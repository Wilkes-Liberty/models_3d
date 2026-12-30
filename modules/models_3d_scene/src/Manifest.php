<?php

declare(strict_types=1);

namespace Drupal\models_3d_scene;

/**
 * Defines the portable version 1 scene. No URLs or code are accepted.
 */
final class Manifest {

  /**
   * Builds a starting point for an unconfigured set of meshes.
   */
  public static function initial(array $files, array $profiles): array {
    $parts = [];
    $colors = ['#518bb0', '#d29260', '#65a896', '#9888bd', '#c56f81'];
    foreach ($files as $name => $hash) {
      $parts[] = [
        'file' => $name,
        'label' => substr(str_replace(['_', '-'], ' ', pathinfo($name, PATHINFO_FILENAME)), 0, 80),
        'group' => dirname($name) === '.' ? 'Parts' : substr(dirname($name), -80),
        'visible' => TRUE,
        'color' => $colors[count($parts) % count($colors)],
        'opacity' => 1,
        'position' => [0, 0, 0],
        'rotation' => [0, 0, 0],
        'scale' => 1,
      ];
    }
    $manifest = [
      'version' => 1,
      'profile' => 'standard',
      'parts' => $parts,
      'views' => [],
      'notes' => [],
      'controls' => array_fill_keys(['parts', 'cutaway', 'views', 'notes'], TRUE),
    ];
    foreach ($profiles as $profile) {
      if (isset($profile['prepare'])) {
        $manifest = $profile['prepare']($manifest, $files);
        if ($manifest['profile'] !== 'standard') {
          break;
        }
      }
    }
    return $manifest;
  }

  /**
   * Compares by relative path and verified contents, never by file order.
   */
  public static function compare(array $saved, array $incoming): array {
    $before = $saved['files'];
    $after = $incoming['files'];
    $notes = [];
    foreach ($saved['manifest']['notes'] as $note) {
      if (!in_array($note, $incoming['manifest']['notes'])) {
        $notes[] = $note['part'] . ' — ' . $note['label'];
      }
    }
    return [
      'added' => array_keys(array_diff_key($after, $before)),
      'removed' => array_keys(array_diff_key($before, $after)),
      'changed' => array_keys(array_diff_assoc(array_intersect_key($after, $before), $before)),
      'notes' => $notes,
    ];
  }

  /**
   * Rejects unknown keys, out-of-bounds values and dangling references.
   */
  public static function validate(array $data, array $files, array $profiles): void {
    $keys = static function (mixed $value, string $fields): void {
      $expected = explode(' ', $fields);
      if (!is_array($value) || count($value) !== count($expected) || array_diff($expected, array_keys($value))) {
        throw new \RuntimeException('Check the fields in the scene settings.');
      }
    };
    $label = static function (mixed $value, int $length = 80, bool $required = TRUE): void {
      if (!is_string($value) || ($required && trim($value) === '') || mb_strlen($value) > $length || preg_match('/[[:cntrl:]]/u', $value)) {
        throw new \RuntimeException('Check the labels in your scene. Use short, plain text.');
      }
    };
    $number = static function (mixed $value, float $min, float $max): void {
      if ((!is_int($value) && !is_float($value)) || !is_finite($value) || $value < $min || $value > $max) {
        throw new \RuntimeException('A scene setting is outside its allowed range.');
      }
    };
    $vector = static function (mixed $value, int $size, float $max) use ($number): void {
      if (!is_array($value) || !array_is_list($value) || count($value) !== $size) {
        throw new \RuntimeException('Check the coordinates in the scene.');
      }
      foreach ($value as $coordinate) {
        $number($coordinate, -$max, $max);
      }
    };
    $keys($data, 'version profile parts views notes controls');
    if ($data['version'] !== 1 || !is_string($data['profile']) || !isset($profiles[$data['profile']])) {
      throw new \RuntimeException('Choose an installed interaction profile and version 1 of the scene format.');
    }
    $keys($data['controls'], 'parts cutaway views notes');
    foreach ($data['controls'] as $enabled) {
      if (!is_bool($enabled)) {
        throw new \RuntimeException('Choose whether to show each control.');
      }
    }
    foreach (['parts' => 95, 'views' => 12, 'notes' => 24] as $property => $maximum) {
      if (!is_array($data[$property]) || !array_is_list($data[$property]) || count($data[$property]) > $maximum) {
        throw new \RuntimeException('Use up to 95 parts, 12 views and 24 annotations.');
      }
    }
    $remaining = $files;
    $visible = FALSE;
    foreach ($data['parts'] as $part) {
      $keys($part, 'file label group visible color opacity position rotation scale');
      if (!is_string($part['file']) || !isset($remaining[$part['file']]) || !is_bool($part['visible']) || !is_string($part['color']) || !preg_match('/^#[a-f0-9]{6}$/iD', $part['color'])) {
        throw new \RuntimeException('Each part needs a unique file, visibility and color.');
      }
      unset($remaining[$part['file']]);
      $label($part['label']);
      $label($part['group'], 80, FALSE);
      $number($part['opacity'], 0, 1);
      $number($part['scale'], 0.001, 1000);
      $vector($part['position'], 3, 1e6);
      $vector($part['rotation'], 3, 360);
      $visible = $visible || ($part['visible'] && $part['opacity'] > 0);
    }
    if ($remaining || !$visible) {
      throw new \RuntimeException('Include every part and leave at least one visible.');
    }
    $profile = $profiles[$data['profile']];
    if (isset($profile['prepare']) && $profile['prepare'](array_replace($data, ['profile' => 'standard']), $files)['profile'] !== $data['profile']) {
      throw new \RuntimeException('Choose an interaction profile that supports these parts.');
    }
    foreach ($data['views'] as $view) {
      $keys($view, 'label x y zoom pan');
      $label($view['label']);
      $number($view['x'], -1e4, 1e4);
      $number($view['y'], -1e4, 1e4);
      $number($view['zoom'], 0.25, 8);
      $vector($view['pan'], 2, 5);
    }
    foreach ($data['notes'] as $note) {
      $keys($note, 'label part');
      $label($note['label'], 240);
      if (!is_string($note['part']) || !isset($files[$note['part']])) {
        throw new \RuntimeException('Choose a part for each annotation.');
      }
    }
  }

}
