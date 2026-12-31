<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d_interactions\Fixtures;

/**
 * Creates synthetic triangles for an enclosure with a spare part.
 */
final class ReviewedInventory {

  /**
   * Returns a distinct single-triangle surface for each part.
   */
  public static function mesh(int $index): string {
    return "v 0 0 0\nv $index 0 0\nv 0 1 0\nf 1 2 3\n";
  }

  /**
   * Pairs two interchangeable shells with three editable inserts.
   */
  public static function data(): array {
    $data = [
      'version' => 2,
      'title' => 'Instrument enclosure',
      'notes' => 'Synthetic triangles for testing.',
      'archive' => hash('sha256', 'teaching-model'),
      'prefix' => 'dataset/',
      'entries' => 11,
      'position' => [0, 12.5, 0],
      'rotation' => [0, 0, 45],
      'files' => [],
      'variants' => [
        ['label' => 'Round', 'files' => ['part-4.obj', 'part-5.obj', 'part-6.obj']],
        ['label' => 'Square', 'files' => ['part-7.obj', 'part-8.obj', 'part-9.obj']],
      ],
      'morphs' => [
        ['label' => 'Flare', 'min' => 0, 'max' => 100, 'initial' => 25, 'unit' => '%', 'blend' => TRUE],
        ['label' => 'Length', 'min' => 10, 'max' => 25, 'initial' => 15, 'unit' => 'mm', 'blend' => FALSE],
      ],
      'text' => ['launch' => 'Explore the enclosure'],
      'parts' => [],
      'detail' => [],
    ];
    for ($i = 1; $i <= 10; $i++) {
      $bytes = self::mesh($i);
      $data['files']["part-$i.obj"] = [
        'size' => strlen($bytes),
        'sha256' => hash('sha256', $bytes),
        'label' => "Part $i",
        'group' => $i <= 3 ? 'Inserts' : 'Shells',
      ];
    }
    for ($i = 1; $i <= 3; $i++) {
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
