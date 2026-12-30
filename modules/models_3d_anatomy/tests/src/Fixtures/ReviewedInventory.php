<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d_anatomy\Fixtures;

/**
 * Creates synthetic triangles for a complete scene and an unused variant.
 */
final class ReviewedInventory {

  /**
   * Returns a distinct single-triangle surface for each part.
   */
  public static function mesh(int $index): string {
    return "v 0 0 0\nv $index 0 0\nv 0 1 0\nf 1 2 3\n";
  }

  /**
   * Builds an inventory in a different order from the face and airway roles.
   */
  public static function data(): array {
    $data = [
      'version' => 1,
      'title' => 'Teaching model',
      'notes' => 'Synthetic triangles for testing.',
      'archive' => hash('sha256', 'teaching-model'),
      'prefix' => 'dataset/',
      'entries' => 32,
      'position' => [0, 12.5, 0],
      'rotation' => [0, 0, 45],
      'files' => [],
      'faces' => [],
      'parts' => [],
      'detail' => [],
    ];
    for ($i = 1; $i <= 31; $i++) {
      $bytes = self::mesh($i);
      $data['files']["part-$i.obj"] = [
        'size' => strlen($bytes),
        'sha256' => hash('sha256', $bytes),
        'label' => "Part $i",
        'group' => $i <= 6 ? 'Airway' : 'Faces',
      ];
    }
    $index = 7;
    foreach (['male-closed', 'female-closed', 'female-open', 'male-open'] as $face) {
      for ($i = 0; $i < 6; $i++) {
        $data['faces'][$face][] = 'part-' . $index++ . '.obj';
      }
    }
    for ($i = 1; $i <= 6; $i++) {
      $data['parts'][] = ["part-$i.obj", 1];
      $bytes = self::mesh(100 + $i);
      $data['detail'][] = [
        'file' => "detail-$i.obj",
        'size' => strlen($bytes),
        'sha256' => hash('sha256', $bytes),
        'triangles' => 1,
      ];
    }
    return $data;
  }

  /**
   * Returns a configuration entry without external services or linked Media.
   */
  public static function entry(array $data): array {
    return [
      'inventory' => json_encode($data, JSON_THROW_ON_ERROR),
      'supplement' => '',
      'generation' => FALSE,
    ];
  }

  /**
   * Returns verified hashes keyed by the source filenames.
   */
  public static function hashes(array $data): array {
    return array_map(static fn(array $file) => $file['sha256'], $data['files']);
  }

}
