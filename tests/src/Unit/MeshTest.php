<?php

namespace Drupal\Tests\models_3d\Unit;

use Drupal\models_3d\Mesh;
use Drupal\models_3d\ModelInspectionException;
use Drupal\Tests\models_3d\Traits\ModelFixturesTrait;
use PHPUnit\Framework\TestCase;

/**
 * Tests mesh inspection independently of storage and presentation.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\Group('models_3d')]
final class MeshTest extends TestCase {

  use ModelFixturesTrait;

  /**
   * Accepts common text and binary representations.
   */
  public function testValid(): void {
    $this->assertSame(1, $this->inspectBytes(self::triangleObj(), 'obj'));
    $this->assertSame(1, $this->inspectBytes(self::asciiStl(), 'stl'));
    $this->assertSame(1, $this->inspectBytes(self::binaryStl(), 'stl'));
  }

  /**
   * Rejects truncated files, unsafe references and invalid geometry.
   */
  public function testInvalid(): void {
    $obj = "v 0 0 0\nv 1 0 0\nv 0 1 0\n";
    foreach ([
      ['', 'stl', ModelInspectionException::EMPTY],
      ['solid', 'stl', ModelInspectionException::INVALID],
      [str_repeat(' ', 80) . pack('V', 2), 'stl', ModelInspectionException::INVALID],
      [
        str_repeat(' ', 80) . pack('Vg12v', 1, NAN, 0, 1, 0, 0, 0, 1, 0, 0, 0, 1, 0, 0),
        'stl',
        ModelInspectionException::INVALID,
      ],
      [$obj . 'f 1 2 4', 'obj', ModelInspectionException::INDEX],
      [$obj . 'f 1 2 1', 'obj', ModelInspectionException::GEOMETRY],
      [$obj . "f 1 2 3\nmtllib remote.mtl", 'obj', ModelInspectionException::EXTERNAL],
      [$obj . 'f 1 2 3', 'txt', ModelInspectionException::FORMAT],
    ] as [$bytes, $format, $reason]) {
      try {
        $this->inspectBytes($bytes, $format);
        $this->fail('Invalid input was accepted.');
      }
      catch (ModelInspectionException $exception) {
        $this->assertSame($reason, $exception->reason);
        $this->assertSame(
          $reason === ModelInspectionException::EXTERNAL
            ? 'External model resources are not allowed.'
            : 'Invalid or incomplete mesh.',
          $exception->getMessage(),
        );
      }
    }
  }

  /**
   * Covers line, index, geometry and advertised-size boundaries.
   */
  public function testBoundaries(): void {
    $obj = "v 0 0 0\nv 1 0 0\nv 0 1 0\n";
    $long = str_repeat('v ', 2049) . "\n";
    $this->assertGreaterThan(4096, strlen($long));
    try {
      $this->inspectBytes($long, 'obj');
      $this->fail('An overlong line was accepted.');
    }
    catch (ModelInspectionException $exception) {
      $this->assertSame(ModelInspectionException::LINE, $exception->reason);
    }

    try {
      $this->inspectBytes($obj . "f 1 2 3\nusemtl painted\n", 'obj');
      $this->fail('A material library reference was accepted.');
    }
    catch (ModelInspectionException $exception) {
      $this->assertSame(ModelInspectionException::EXTERNAL, $exception->reason);
    }

    stream_wrapper_register('models3dfixture', FixtureStreamWrapper::class);
    FixtureStreamWrapper::$size = 134217729;
    FixtureStreamWrapper::$bytes = 'x';
    $stream = fopen('models3dfixture://mesh', 'rb');
    try {
      Mesh::inspect($stream, 'stl');
      $this->fail('An oversized advertisement was accepted.');
    }
    catch (ModelInspectionException $exception) {
      $this->assertSame(ModelInspectionException::TOO_LARGE, $exception->reason);
    }
    finally {
      fclose($stream);
      stream_wrapper_unregister('models3dfixture');
    }
  }

}
