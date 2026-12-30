<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d_scene\Unit;

use Drupal\models_3d_scene\SceneReview;
use PHPUnit\Framework\TestCase;

/**
 * Checks resource reporting against real ZIP streams.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\Group('models_3d')]
final class SceneReviewTest extends TestCase {

  /**
   * Writes a private fixture and reopens it without extracting any files.
   */
  private function review(array $entries, array $files, string $prefix = ''): array {
    $path = tempnam(sys_get_temp_dir(), 'scene-resources-');
    $zip = new \ZipArchive();
    try {
      self::assertTrue($zip->open($path, \ZipArchive::OVERWRITE));
      foreach ($entries as $name => $contents) {
        self::assertTrue($zip->addFromString($name, $contents));
      }
      self::assertTrue($zip->close());
      self::assertTrue($zip->open($path, \ZipArchive::RDONLY));
      try {
        return SceneReview::inspect($zip, $files, $prefix);
      }
      finally {
        $zip->close();
      }
    }
    finally {
      unlink($path);
    }
  }

  /**
   * Resolves paths inside the application root, including spaces and options.
   */
  public function testRelativeDependencies(): void {
    $review = $this->review([
      'app/' => '',
      'app/parts/main.obj' => "mtllib ../paint/metal coat.mtl other.mtl\r\nmtllib \"../paint/sun.mtl\" # day\n",
      'app/paint/metal coat.mtl' => "map_Kd -s 1 1 1 -o -1 0 -clamp on ../images/Map A.jpg\n",
      'app/paint/sun.mtl' => "bump -bm 0.2 \"./sun map.png\"\nmap_ks -mm 0 1 spec.png\nmap_Ks spec.png\n",
      'app/images/Map A.jpg' => 'data',
      'app/paint/sun map.png' => 'data',
      'app/empty/model.stl' => '',
      'app2/parts/other.mtl' => 'map_Kd outside.jpg',
      'app2/empty' => '',
      'app/unused.obj' => 'mtllib unused.mtl',
    ], ['parts/main.obj'], 'app/');
    self::assertSame(['parts/other.mtl'], $review['missing_materials']);
    self::assertSame(['paint/spec.png'], $review['missing_textures']);
    self::assertSame(['empty/model.stl'], $review['empty']);
    self::assertSame(['paint/metal coat.mtl', 'paint/sun.mtl'], $review['materials']);
    self::assertSame(['images/Map A.jpg', 'paint/sun map.png'], $review['textures']);
  }

  /**
   * Includes companion files, unresolved empty references and distinct folders.
   */
  public function testCompanionLibraries(): void {
    $review = $this->review([
      'file.obj' => "mtllib empty.mtl\nmtllib ./empty.mtl\n",
      'empty.mtl' => '',
      'one/face..mtl' => "map_Kd eye.jpg\nmap_Kd eye.jpg\nnorm -o 0 -bm 0.5 skin.png",
      'one/skin.png' => '',
      'two/face.mtl' => "map_Kd eye.jpg\nrefl -type sphere silver.hdr\n",
      'two/silver.hdr' => 'data',
    ], ['file.obj']);
    self::assertSame(['empty.mtl'], $review['missing_materials']);
    self::assertSame(['one/eye.jpg', 'one/skin.png', 'two/eye.jpg'], $review['missing_textures']);
    self::assertSame(['empty.mtl', 'one/skin.png'], $review['empty']);
    self::assertSame(['one/face..mtl', 'two/face.mtl'], $review['materials']);
    self::assertSame(['two/silver.hdr'], $review['textures']);
  }

  /**
   * Unsafe paths, external references and unsupported options are ignored.
   */
  public function testUnsafeNames(): void {
    $review = $this->review([
      'file.obj' => "mtllib ../outside.mtl\nmtllib /bad.mtl\nmtllib local.mtl\n",
      'local.mtl' => "map_Kd https://example.invalid/face.jpg\nmap_Kd //outside/pic.png\nmap_Kd -unknown yes hidden.png\nmap_Ks C:\\disk.jpg\nmap_Kd bad?.png\nmap_Kd folder/../../image.png\nmap_Kd skin.png\n",
      '../outside.mtl' => 'map_Kd other.png',
    ], ['file.obj']);
    self::assertSame([], $review['missing_materials']);
    self::assertSame(['skin.png'], $review['missing_textures']);
    self::assertSame(['local.mtl'], $review['materials']);
  }

  /**
   * A partial directory name must not match a different source directory.
   */
  public function testIncompletePrefix(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('archive root');
    $this->review(['application/shape.obj' => 'v 0 0 0'], ['shape.obj'], 'app');
  }

  /**
   * Refuses oversized metadata lines before accepting partial references.
   */
  public function testLongDeclaration(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('resource declarations');
    $this->review(['paint.mtl' => 'map_Kd ' . str_repeat('x', 4096)], []);
  }

  /**
   * Large reports stop with an explicit message instead of losing references.
   */
  public function testBoundedReport(): void {
    $lines = [];
    for ($i = 0; $i < 513; $i++) {
      $lines[] = "map_Kd face-$i.jpg";
    }
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('resource references');
    $this->review(['paint.mtl' => implode("\n", $lines)], []);
  }

}
