<?php

namespace Drupal\Tests\models_3d\Unit;

use Drupal\models_3d\Mesh;
use PHPUnit\Framework\TestCase;

/**
 * Covers local glTF files without using external model assets.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\Group('models_3d')]
final class GltfTest extends TestCase {

  /**
   * Returns a single triangle with an embedded position buffer.
   */
  private function model(): array {
    return [
      'asset' => ['version' => '2.0'],
      'buffers' => [['byteLength' => 36]],
      'bufferViews' => [['buffer' => 0, 'byteLength' => 36]],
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
    ];
  }

  /**
   * Exercises the same streaming entry point used by the upload widget.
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
   * Validates both encodings and rejects a truncated binary chunk.
   */
  public function testContainers(): void {
    $positions = pack('g9', 0, 0, 0, 1, 0, 0, 0, 1, 0);
    $model = $this->model();
    $json = json_encode($model);
    $json .= str_repeat(' ', (4 - strlen($json) % 4) % 4);
    $glb = 'glTF' . pack('V3', 2, 64 + strlen($json), strlen($json)) . 'JSON' . $json . pack('V', 36) . "BIN\0" . $positions;
    $this->assertSame(1, $this->inspect($glb, 'glb'));
    $model['buffers'][0]['uri'] = 'data:application/octet-stream;base64,' . base64_encode($positions);
    $this->assertSame(1, $this->inspect(json_encode($model), 'gltf'));
    $this->expectException(\UnexpectedValueException::class);
    $this->inspect(substr($glb, 0, -1), 'glb');
  }

  /**
   * Disallows sidecar requests and out-of-bounds or compressed geometry.
   */
  public function testInvalid(): void {
    $model = $this->model();
    $model['buffers'][0]['uri'] = 'data:application/octet-stream;base64,' . base64_encode(str_repeat('x', 36));
    foreach ([
      ['buffers' => [['uri' => 'other.bin']]],
      ['images' => [['uri' => 'https://example.org/image.png']]],
      ['accessors' => [['count' => 3000]]],
      ['bufferViews' => [['byteOffset' => 24]]],
      ['extensionsRequired' => ['unknown']],
      ['nodes' => [['children' => [0]]]],
    ] as $change) {
      try {
        $this->inspect(json_encode(array_replace_recursive($model, $change)), 'gltf');
        $this->fail('Invalid glTF accepted.');
      }
      catch (\UnexpectedValueException $error) {
        $this->assertNotEmpty($error->getMessage());
      }
    }
  }

  /**
   * Counts geometry each time the active scene draws it.
   */
  public function testRepeatedMesh(): void {
    $triangles = 1000;
    $positions = str_repeat(pack('g9', 0, 0, 0, 1, 0, 0, 0, 1, 0), $triangles);
    $model = $this->model();
    $model['buffers'][0] = [
      'byteLength' => strlen($positions),
      'uri' => 'data:application/octet-stream;base64,' . base64_encode($positions),
    ];
    $model['bufferViews'][0]['byteLength'] = strlen($positions);
    $model['accessors'][0]['count'] = 3 * $triangles;
    $model['nodes'] = array_fill(0, 1000, ['mesh' => 0]);
    $model['scenes'][0]['nodes'] = range(0, 999);
    $this->assertSame(1000000, $this->inspect(json_encode($model), 'gltf'));
    $model['nodes'][] = ['mesh' => 0];
    $model['scenes'][0]['nodes'][] = 1000;
    $this->expectException(\UnexpectedValueException::class);
    $this->inspect(json_encode($model), 'gltf');
  }

}
