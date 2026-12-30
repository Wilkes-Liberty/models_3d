<?php

/**
 * @file
 * Creates a synthetic scene and its approval inventory for offline practice.
 */

declare(strict_types=1);

use Drupal\models_3d_anatomy\Inventory;
use Drupal\Tests\models_3d_anatomy\Fixtures\ReviewedInventory;

if (PHP_SAPI !== 'cli') {
  exit;
}
if ($argc !== 2 || !extension_loaded('zip') || !extension_loaded('mbstring')) {
  fwrite(STDERR, "Run php tests/fixtures/create-example.php NEW_DIRECTORY with zip and mbstring enabled.\n");
  exit(1);
}
$directory = $argv[1];
if (file_exists($directory) || is_link($directory) || !mkdir($directory, 0700)) {
  fwrite(STDERR, "Choose a new directory under an existing, writable folder.\n");
  exit(1);
}

require_once __DIR__ . '/../src/Fixtures/ReviewedInventory.php';
require_once __DIR__ . '/../../src/Inventory.php';

$archive = $directory . '/shapes.zip';
$zip = new ZipArchive();
if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::EXCL) !== TRUE) {
  throw new RuntimeException('Cannot create the ZIP.');
}

// A closed octahedron gives the deformation grid depth on all three axes.
// Use the same vertex order for every base and its five morph targets.
$shape = static function (int $x, int $y, int $z, int $a, int $b, int $c): string {
  $obj = '';
  foreach ([[$a, 0, 0], [0, $b, 0], [-$a, 0, 0], [0, -$b, 0], [0, 0, $c], [0, 0, -$c]] as [$dx, $dy, $dz]) {
    $obj .= sprintf("v %d %d %d\n", $x + $dx, $y + $dy, $z + $dz);
  }
  for ($i = 1; $i <= 4; $i++) {
    $next = $i % 4 + 1;
    $obj .= "f $i $next 5\nf $next $i 6\n";
  }
  return $obj;
};

$data = ReviewedInventory::data();
$data['title'] = 'Practice with geometric shapes';
$data['notes'] = 'Synthetic shapes for testing the viewer. The anatomy labels indicate control positions only.';
$data['prefix'] = '';
$data['position'] = $data['rotation'] = [0, 0, 0];
$data['files'] = $data['detail'] = [];
$add = static function (string $name, string $label, string $group, string $obj) use ($zip, &$data): void {
  if (!$zip->addFromString($name, $obj)) {
    throw new RuntimeException('Cannot add a practice shape.');
  }
  $data['files'][$name] = [
    'size' => strlen($obj),
    'sha256' => hash('sha256', $obj),
    'label' => $label,
    'group' => $group,
  ];
};

// Offset the columns in both X and Z so the six shapes are visible from
// the front in the standard scene and from the side in the editor.
foreach ($data['parts'] as $i => [$name]) {
  $side = $i % 2 ? 18 : -18;
  $obj = $shape($side, 32 - intdiv($i, 2) * 32, $side, 10, 12, 10);
  $add($name, 'Inner shape ' . ($i + 1), 'Inner shapes', $obj);
  $data['parts'][$i][1] = 8;
}
foreach (array_values($data['faces']) as $variant => $names) {
  foreach ($names as $target => $name) {
    $a = 88 + $variant * 10;
    $b = 130 - $variant * 6;
    $obj = $shape(0, 0, 0, $a + $target * 4, $b - $target * 5, 90 + $target * 3);
    $label = 'Shell ' . ($variant + 1) . ($target ? " target $target" : ' base');
    $add($name, $label, 'Outer shells', $obj);
  }
}

$data['entries'] = $zip->numFiles;
if (!$zip->close()) {
  throw new RuntimeException('Cannot finish the ZIP.');
}
$data['archive'] = hash_file('sha256', $archive);
$json = json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
Inventory::read($json);
if (file_put_contents($directory . '/shapes.json', $json) !== strlen($json)) {
  throw new RuntimeException('Cannot save the inventory.');
}
printf("Created shapes.json and shapes.zip in %s\nZIP SHA-256: %s\n", $directory, $data['archive']);
