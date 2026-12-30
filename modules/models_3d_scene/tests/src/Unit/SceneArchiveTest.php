<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d_scene\Unit;

use Drupal\models_3d_scene\EntryLimitException;
use Drupal\models_3d_scene\SceneArchive;
use PHPUnit\Framework\TestCase;

/**
 * Exercises package handling with real ZIP members, streams and scan failures.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\Group('models_3d')]
final class SceneArchiveTest extends TestCase {

  private const OBJ = "v 0 0 0\nv 1 0 0\nv 1 1 0\nv 0 1 0\nf 1 2 3 4\n";

  /**
   * Test artifacts to release after each check.
   */
  private array $paths = [];

  /**
   * Allocates a local empty file.
   */
  private function path(): string {
    return $this->paths[] = tempnam(sys_get_temp_dir(), 'scene-');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->paths as $path) {
      if (is_file($path)) {
        unlink($path);
      }
    }
    parent::tearDown();
  }

  /**
   * Writes fixtures independently of the exporter.
   */
  private function fixture(array $members, bool $link = FALSE): string {
    $zip = new \ZipArchive();
    $path = $this->path();
    $this->assertTrue($zip->open($path, \ZipArchive::OVERWRITE));
    foreach ($members as $name => $bytes) {
      $this->assertTrue(str_ends_with($name, '/') ? $zip->addEmptyDir(rtrim($name, '/')) : $zip->addFromString($name, $bytes));
    }
    if ($link) {
      $zip->setExternalAttributesIndex(0, \ZipArchive::OPSYS_UNIX, 0120777 << 16);
    }
    $this->assertTrue($zip->close());
    return $path;
  }

  /**
   * Distinguishes too many entries from an invalid ZIP before extraction.
   */
  public function testEntryLimit(): void {
    $entries = ['part.obj' => self::OBJ];
    for ($i = 0; $i < 151; $i++) {
      $entries["folder$i/"] = '';
    }
    $path = $this->fixture($entries);
    try {
      SceneArchive::inspect($path, static fn() => TRUE);
      $this->fail('Too many entries were accepted.');
    }
    catch (EntryLimitException $error) {
      $this->assertSame(152, $error->entries);
      $this->assertSame(96, $error->limit);
    }
  }

  /**
   * A pinned application retains every entry but exposes only verified meshes.
   */
  public function testOriginal(): void {
    $entries = [
      'source/surface.obj' => self::OBJ,
      'source/empty.stl' => '',
      'source/index.html' => '<html>Stored only</html>',
      'source/style.mtl' => 'newmtl blue',
    ];
    for ($i = 0; $i < 148; $i++) {
      $entries["source/folder$i/"] = '';
    }
    $path = $this->fixture($entries);
    $digest = hash_file('sha256', $path);
    $mesh = hash('sha256', self::OBJ);
    $spec = [
      'entries' => 152,
      'prefix' => 'source/',
      'files' => ['surface.obj' => [strlen(self::OBJ), $mesh]],
    ];
    $profiles = [['source_archives' => [$digest => $spec]]];
    $scans = 0;
    $scan = static function () use (&$scans): void {
      $scans++;
    };
    $record = SceneArchive::inspect($path, $scan, $digest, $profiles);
    $this->assertSame(4, $scans);
    $this->assertSame(['surface.obj' => $mesh], $record['files']);
    $this->assertSame(152, $record['original']['entries']);
    $this->assertSame(4, $record['original']['members']);
    $this->assertSame($digest, hash_file('sha256', $path));
    $entries['source/index.html'] = 'Changed';
    $changed = $this->fixture($entries);
    $this->expectException(EntryLimitException::class);
    SceneArchive::inspect($changed, $scan, NULL, $profiles);
  }

  /**
   * Enough parts for a large assembly, with an independent binary surface.
   */
  public function testRoundTrip(): void {
    $obj = "mtllib surface.mtl\ng shell\nvn 0 0 1\ns off\nusemtl solid\n" .
      str_replace('f 1 2 3 4', 'f 1//1 2//1 3//1 4//1', self::OBJ);
    $input = $this->fixture(['panel.obj' => $obj]);
    $parts = [];
    for ($i = 0; $i < 36; $i++) {
      $parts["shell/layer_$i.obj"] = [$input, 'panel.obj'];
    }
    $stl = str_repeat(' ', 80) . pack('Vg12v', 1, 0, 0, 1, 0, 0, 0, 1, 0, 0, 0, 1, 0, 0);
    $parts['base.stl'] = $this->path();
    file_put_contents($parts['base.stl'], $stl);
    $path = $this->path();
    $manifest = ['version' => 1, 'label' => 'Shell'];
    SceneArchive::pack($path, $parts, $manifest);
    $scans = [];
    $result = SceneArchive::inspect($path, static function (string $snapshot) use (&$scans): void {
      $scans[] = $snapshot;
    });
    $this->assertCount(39, $scans);
    foreach ($scans as $snapshot) {
      $this->assertFileDoesNotExist($snapshot);
    }
    $this->assertSame(hash_file('sha256', $path), $result['digest']);
    $this->assertSame($manifest, $result['manifest']);
    $this->assertCount(37, $result['files']);
    $this->assertSame(hash('sha256', $stl), $result['files']['base.stl']);
    $this->assertSame(hash('sha256', $obj), $result['files']['shell/layer_30.obj']);
  }

  /**
   * Replacing an archive after preview prevents confirmation.
   */
  public function testChangedSource(): void {
    $path = $this->fixture(['panel.obj' => self::OBJ]);
    $scan = static fn() => NULL;
    $result = SceneArchive::inspect($path, $scan);
    $this->assertNull($result['manifest']);
    $path = $this->fixture(['different.obj' => self::OBJ]);
    $this->expectException(\RuntimeException::class);
    SceneArchive::inspect($path, $scan, $result['digest']);
  }

  /**
   * Failure on a late member must prevent acceptance and release all stages.
   */
  public function testScannerFailure(): void {
    $path = $this->fixture(['a.obj' => self::OBJ, 'b.obj' => self::OBJ]);
    $scans = [];
    try {
      SceneArchive::inspect($path, static function (string $snapshot) use (&$scans): void {
        $scans[] = $snapshot;
        if (count($scans) === 3) {
          throw new \RuntimeException('Scan failed.');
        }
      });
      $this->fail('A failed scan was accepted.');
    }
    catch (\RuntimeException $error) {
      $this->assertSame('Scan failed.', $error->getMessage());
      foreach ($scans as $snapshot) {
        $this->assertFileDoesNotExist($snapshot);
      }
    }
  }

  /**
   * A bad secondary member invalidates the whole assembly.
   */
  public function testUnsafePackages(): void {
    foreach ([
      ['cover.png' => 'invalid'],
      ['paint.mtl' => '<script>'],
      ['../plane.obj' => self::OBJ],
      ['main.OBJ' => self::OBJ],
      ['MAIN.obj/side.obj' => self::OBJ],
      ['shape.obj.php' => self::OBJ],
      ['scene.json' => '[1,2]'],
      ['scene.json' => 'false'],
      ['scene.json' => '{"version":'],
      ['empty.stl' => ''],
      ['bad.stl' => str_repeat(' ', 80) . pack('V', 4)],
      ['flat.obj' => str_replace('1 2 3 4', '1 1 3', self::OBJ)],
      ['binary.obj' => file_get_contents($this->fixture(['a.obj' => self::OBJ]))],
      ['invalid.obj' => self::OBJ . "f 1 2 44\n"],
      ['mixed.obj' => self::OBJ . "vn 0 0 1\nf 1//1 2 3\n"],
      ['continued.obj' => "# hidden\\\n" . self::OBJ],
      ['reference.obj' => self::OBJ . "mtllib ../secret.mtl\n"],
      ['huge.obj' => str_repeat("# comment\n", 50000) . self::OBJ],
      array_fill_keys(array_map(static fn($n) => "$n.obj", range(1, 96)), self::OBJ),
    ] as $members) {
      $path = $this->fixture(['main.obj' => self::OBJ] + $members);
      try {
        SceneArchive::inspect($path, static fn() => TRUE);
      }
      catch (\RuntimeException $e) {
        $this->assertNotEmpty($e->getMessage());
        continue;
      }
      $this->fail('Unsafe secondary geometry was accepted in ' . array_key_first($members));
    }
    $this->expectException(\RuntimeException::class);
    SceneArchive::inspect($this->fixture(['main.obj' => self::OBJ], TRUE), static fn() => TRUE);
  }

  /**
   * Source companions are inspected and never appear as renderable surfaces.
   */
  public function testCompanions(): void {
    $path = $this->fixture([
      'case.obj' => "mtllib paint/Oak Finish.mtl\n" . self::OBJ,
      'paint/Oak Finish.mtl' => "newmtl oak\nmap_Kd grain.png\n",
    ]);
    $result = SceneArchive::inspect($path, static fn() => TRUE);
    $this->assertSame(['case.obj'], array_keys($result['files']));
    $this->assertSame([], $result['review']['missing_materials']);
    $this->assertSame(['paint/grain.png'], $result['review']['missing_textures']);
    $this->assertSame(2, $result['inventory']['members']);
  }

}
