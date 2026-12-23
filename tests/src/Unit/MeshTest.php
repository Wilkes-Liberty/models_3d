<?php

namespace Drupal\Tests\models_3d\Unit;

use Drupal\models_3d\Mesh;
use PHPUnit\Framework\TestCase;

/**
 * Tests mesh inspection independently of storage and presentation.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\Group('models_3d')]
final class MeshTest extends TestCase {

  /**
   * Opens a test fixture as a seekable local stream.
   */
  private function inspect(string $bytes, string $format): int {
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $bytes);
    try {
      return Mesh::inspect($stream, $format);
    }
    finally {
      fclose($stream);
    }
  }

  /**
   * Accepts common text and binary representations.
   */
  public function testValid(): void {
    $this->assertSame(1, $this->inspect("v 0 0 0\nv 1 0 0\nv 0 1 0\nf 1 2 3\n", 'obj'));
    $this->assertSame(1, $this->inspect("solid x\nfacet normal 0 0 1\nouter loop\nvertex 0 0 0\nvertex 1 0 0\nvertex 0 1 0\nendloop\nendfacet\nendsolid x", 'stl'));
    $this->assertSame(1, $this->inspect(str_repeat(' ', 80) . pack('Vg12v', 1, 0, 0, 1, 0, 0, 0, 1, 0, 0, 0, 1, 0, 0), 'stl'));
  }

  /**
   * Rejects truncated files, unsafe references and invalid geometry.
   */
  public function testInvalid(): void {
    $obj = "v 0 0 0\nv 1 0 0\nv 0 1 0\n";
    foreach ([
      ['', 'stl'],
      ['solid', 'stl'],
      [str_repeat(' ', 80) . pack('V', 2), 'stl'],
      [str_repeat(' ', 80) . pack('Vg12v', 1, NAN, 0, 1, 0, 0, 0, 1, 0, 0, 0, 1, 0, 0), 'stl'],
      [$obj . 'f 1 2 4', 'obj'],
      [$obj . 'f 1 2 1', 'obj'],
      [$obj . "f 1 2 3\nmtllib remote.mtl", 'obj'],
      [$obj . 'f 1 2 3', 'txt'],
    ] as [$bytes, $format]) {
      try {
        $this->inspect($bytes, $format);
        $this->fail('Invalid input was accepted.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('Invalid or incomplete mesh.', $exception->getMessage());
      }
    }
  }

}
