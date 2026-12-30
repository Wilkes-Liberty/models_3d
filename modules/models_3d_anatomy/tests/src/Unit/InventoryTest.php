<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d_anatomy\Unit;

use Drupal\models_3d_anatomy\AnatomyProfile;
use Drupal\models_3d_anatomy\Inventory;
use Drupal\models_3d_scene\Manifest;
use Drupal\models_3d_scene\SceneArchive;
use Drupal\Tests\models_3d_anatomy\Fixtures\ReviewedInventory;
use PHPUnit\Framework\TestCase;

/**
 * Exercises inventory validation and matching without a running site.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\Group('models_3d')]
final class InventoryTest extends TestCase {

  /**
   * Checks every part and keeps hidden alternatives in the portable manifest.
   */
  public function testPrepare(): void {
    $data = ReviewedInventory::data();
    $entry = ReviewedInventory::entry($data);
    $this->assertSame($data, Inventory::read($entry['inventory']));
    $profile = new AnatomyProfile($entry);
    $profiles = [$profile->id() => $profile->definition()];
    $hashes = array_reverse(ReviewedInventory::hashes($data), TRUE);
    $manifest = Manifest::initial($hashes, $profiles);
    Manifest::validate($manifest, $hashes, $profiles);
    $this->assertSame($profile->id(), $manifest['profile']);
    $parts = array_column($manifest['parts'], NULL, 'file');
    $this->assertSame(array_keys($hashes), array_keys($parts));
    $this->assertCount(7, array_filter(array_column($parts, 'visible')));
    $this->assertTrue($parts['part-7.obj']['visible']);
    $this->assertFalse($parts['part-31.obj']['visible']);
    $this->assertSame('Part 31', $parts['part-31.obj']['label']);
    $this->assertSame('Airway', $parts['part-2.obj']['group']);
    $this->assertSame([0, 12.5, 0], $parts['part-2.obj']['position']);
    $this->assertSame([0, 0, 45], $parts['part-2.obj']['rotation']);
    $this->assertSame([0, 0, 0], $parts['part-7.obj']['position']);
    $data['title'] = 'Updated caption';
    $data['detail'] = [];
    $new = new AnatomyProfile(ReviewedInventory::entry($data));
    $this->assertSame($profile->id(), $new->id());
    $this->assertSame([], $new->supplement(NULL));
  }

  /**
   * A missing, substituted or additional surface must skip the profile.
   */
  public function testExactMatch(): void {
    $data = ReviewedInventory::data();
    $profile = new AnatomyProfile(ReviewedInventory::entry($data));
    $hashes = ReviewedInventory::hashes($data);
    $manifest = Manifest::initial($hashes, []);
    $this->assertSame([], $profile->build($manifest, [], $hashes));
    foreach ([
      array_slice($hashes, 0, -1, TRUE),
      ['part-31.obj' => hash('sha256', 'changed')] + $hashes,
      ['extra.obj' => hash('sha256', 'extra')] + $hashes,
    ] as $incoming) {
      $this->assertSame($manifest, $profile->prepare($manifest, $incoming));
      $this->assertSame([], $profile->build(['profile' => $profile->id()], [], $incoming));
    }
  }

  /**
   * Tests the real ZIP reader with an additional non-rendered member.
   */
  public function testArchiveInspection(): void {
    if (!class_exists(\ZipArchive::class)) {
      $this->markTestSkipped('ZIP support is required for scene uploads.');
    }
    $data = ReviewedInventory::data();
    $path = tempnam(sys_get_temp_dir(), 'mesh');
    $this->assertIsString($path);
    try {
      $zip = new \ZipArchive();
      $this->assertTrue($zip->open($path, \ZipArchive::OVERWRITE));
      $zip->addFromString('dataset/notes.txt', 'Keep this note with the original.');
      for ($i = 31; $i >= 1; $i--) {
        $zip->addFromString("dataset/part-$i.obj", ReviewedInventory::mesh($i));
      }
      $this->assertTrue($zip->close());
      $data['archive'] = hash_file('sha256', $path);
      $profile = new AnatomyProfile(ReviewedInventory::entry($data));
      $scanned = [];
      $scan = static function (string $file) use (&$scanned): void {
        $scanned[] = hash_file('sha256', $file);
      };
      $record = SceneArchive::inspect($path, $scan, $data['archive'], [$profile->definition()]);
      $this->assertSame(ReviewedInventory::hashes($data), $record['files']);
      $this->assertSame(32, $record['original']['members']);
      $this->assertCount(33, $scanned);
      $this->assertContains(hash('sha256', 'Keep this note with the original.'), $scanned);
      $this->assertSame($data['archive'], hash_file('sha256', $path));
      $data['files']['part-31.obj']['sha256'] = hash('sha256', 'changed');
      $changed = new AnatomyProfile(ReviewedInventory::entry($data));
      $this->expectException(\RuntimeException::class);
      SceneArchive::inspect($path, $scan, $data['archive'], [$changed->definition()]);
    }
    finally {
      unlink($path);
    }
  }

  /**
   * Rejects malformed contracts, unapproved fields and remote references.
   */
  public function testContract(): void {
    $data = ReviewedInventory::data();
    $wrong = [
      'truncated JSON' => '{',
      'unsupported JSON' => 'null',
      'size limit' => str_repeat(' ', 131073) . json_encode($data),
    ];
    foreach ([
      'unsupported version' => ['version' => 2],
      'extra callback' => ['callback' => 'preview'],
      'external endpoint' => ['endpoint' => 'https://models.example.org/'],
      'overlong label' => ['title' => str_repeat('a', 81)],
      'markup' => ['notes' => '<b>Instructions</b>'],
      'invalid digest' => ['archive' => 'short'],
      'bad prefix' => ['prefix' => '../parts/'],
      'unlisted entries' => ['entries' => 29],
      'excess entries' => ['entries' => 257],
      'alignment' => ['position' => [1, 2, '3']],
      'rotation' => ['rotation' => [0, 0, 361]],
      'part digest' => ['files' => ['part-1.obj' => ['sha256' => NULL]]],
      'empty part' => ['files' => ['part-2.obj' => ['size' => 0]]],
      'part URL' => ['files' => ['part-2.obj' => ['url' => 'https://models.example.org/']]],
      'unsafe filename' => ['files' => ['../extra.obj' => $data['files']['part-1.obj']]],
      'unknown face' => ['faces' => ['alternate' => []]],
      'invalid face' => ['faces' => ['male-open' => [0 => 'missing.obj']]],
      'duplicate role' => ['parts' => [['part-7.obj', 1]]],
      'bad count' => ['parts' => [[1 => 100001]]],
      'missing reference' => ['parts' => [['absent.obj', 2]]],
      'duplicate detail' => ['detail' => [1 => ['file' => 'detail-1.obj']]],
      'detail URL' => ['detail' => [['file' => 'https://models.example.org/part.obj']]],
      'metadata reference' => ['detail' => [['url' => 'https://models.example.org/']]],
    ] as $name => $change) {
      $wrong[$name] = json_encode(array_replace_recursive($data, $change), JSON_THROW_ON_ERROR);
    }
    foreach ($wrong as $name => $json) {
      try {
        Inventory::read($json);
        $this->fail('Accepted invalid inventory for ' . $name);
      }
      catch (\InvalidArgumentException $error) {
        $this->assertNotSame('', $error->getMessage());
      }
    }
  }

}
