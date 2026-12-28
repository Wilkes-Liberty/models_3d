<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d\Traits;

use Drupal\models_3d\Mesh;

/**
 * Builds synthetic, rights-cleared mesh bytes used by several test suites.
 */
trait ModelFixturesTrait {

  /**
   * Returns a one-triangle OBJ without materials or linked files.
   */
  protected static function triangleObj(): string {
    return "v 0 0 0\nv 1 0 0\nv 0 1 0\nf 1 2 3\n";
  }

  /**
   * Returns a one-triangle ASCII STL.
   */
  protected static function asciiStl(): string {
    return "solid x\nfacet normal 0 0 1\nouter loop\nvertex 0 0 0\nvertex 1 0 0\nvertex 0 1 0\nendloop\nendfacet\nendsolid x\n";
  }

  /**
   * Returns a one-triangle binary STL.
   */
  protected static function binaryStl(): string {
    return str_repeat(' ', 80) . pack('Vg12v', 1, 0, 0, 1, 0, 0, 0, 1, 0, 0, 0, 1, 0, 0);
  }

  /**
   * Returns position bytes for a unit right triangle in the XY plane.
   */
  protected static function trianglePositions(): string {
    return pack('g9', 0, 0, 0, 1, 0, 0, 0, 1, 0);
  }

  /**
   * Returns a self-contained glTF 2.0 document with one triangle.
   */
  protected static function triangleGltf(): string {
    $positions = static::trianglePositions();
    return json_encode([
      'asset' => ['version' => '2.0'],
      'buffers' => [
        [
          'byteLength' => strlen($positions),
          'uri' => 'data:application/octet-stream;base64,' . base64_encode($positions),
        ],
      ],
      'bufferViews' => [['buffer' => 0, 'byteLength' => strlen($positions)]],
      'accessors' => [
        [
          'bufferView' => 0,
          'componentType' => 5126,
          'type' => 'VEC3',
          'count' => 3,
          'min' => [0, 0, 0],
          'max' => [1, 1, 0],
        ],
      ],
      'meshes' => [['primitives' => [['attributes' => ['POSITION' => 0]]]]],
      'nodes' => [['mesh' => 0]],
      'scenes' => [['nodes' => [0]]],
      'scene' => 0,
    ], JSON_THROW_ON_ERROR);
  }

  /**
   * Returns a GLB 2.0 container wrapping the same triangle.
   */
  protected static function triangleGlb(): string {
    $positions = static::trianglePositions();
    $json = json_encode([
      'asset' => ['version' => '2.0'],
      'buffers' => [['byteLength' => strlen($positions)]],
      'bufferViews' => [['buffer' => 0, 'byteLength' => strlen($positions)]],
      'accessors' => [
        [
          'bufferView' => 0,
          'componentType' => 5126,
          'type' => 'VEC3',
          'count' => 3,
          'min' => [0, 0, 0],
          'max' => [1, 1, 0],
        ],
      ],
      'meshes' => [['primitives' => [['attributes' => ['POSITION' => 0]]]]],
      'nodes' => [['mesh' => 0]],
      'scenes' => [['nodes' => [0]]],
      'scene' => 0,
    ], JSON_THROW_ON_ERROR);
    $json .= str_repeat(' ', (4 - strlen($json) % 4) % 4);
    return 'glTF' . pack('V3', 2, 28 + strlen($json) + strlen($positions), strlen($json)) . 'JSON' . $json . pack('V', strlen($positions)) . "BIN\0" . $positions;
  }

  /**
   * Writes bytes to a seekable memory stream and inspects them.
   *
   * @return int
   *   Triangle count.
   */
  protected function inspectBytes(string $bytes, string $format): int {
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $bytes);
    try {
      return Mesh::inspect($stream, $format);
    }
    finally {
      fclose($stream);
    }
  }

}
