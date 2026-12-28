<?php

namespace Drupal\Tests\models_3d\Unit;

use Drupal\models_3d\ModelInspectionException;
use Drupal\Tests\models_3d\Traits\ModelFixturesTrait;
use PHPUnit\Framework\TestCase;

/**
 * Covers local glTF files without using external model assets.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\Group('models_3d')]
final class GltfTest extends TestCase {

  use ModelFixturesTrait;

  /**
   * Returns a single triangle with an embedded position buffer.
   */
  private function model(): array {
    return json_decode(self::triangleGltf(), TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * Validates both encodings and rejects a truncated binary chunk.
   */
  public function testContainers(): void {
    $this->assertSame(1, $this->inspectBytes(self::triangleGlb(), 'glb'));
    $this->assertSame(1, $this->inspectBytes(self::triangleGltf(), 'gltf'));
    try {
      $this->inspectBytes(substr(self::triangleGlb(), 0, -1), 'glb');
      $this->fail('A truncated GLB was accepted.');
    }
    catch (ModelInspectionException $exception) {
      $this->assertSame(ModelInspectionException::MALFORMED, $exception->reason);
      $this->assertSame('Invalid or incomplete glTF model.', $exception->getMessage());
    }
  }

  /**
   * Distinguishes malformed input, unsupported variants and external URIs.
   */
  public function testInvalid(): void {
    $model = $this->model();
    $cases = [
      [
        ['buffers' => [['uri' => 'other.bin']]],
        ModelInspectionException::EXTERNAL,
        'External model resources are not allowed.',
      ],
      [
        ['images' => [['uri' => 'https://example.org/image.png']]],
        ModelInspectionException::EXTERNAL,
        'External model resources are not allowed.',
      ],
      [
        ['accessors' => [['count' => 3000]]],
        ModelInspectionException::MALFORMED,
        'Invalid or incomplete glTF model.',
      ],
      [
        ['bufferViews' => [['byteOffset' => 24]]],
        ModelInspectionException::MALFORMED,
        'Invalid or incomplete glTF model.',
      ],
      [
        ['extensionsRequired' => ['unknown']],
        ModelInspectionException::UNSUPPORTED,
        'Unsupported glTF variant.',
      ],
      [
        ['nodes' => [['children' => [0]]]],
        ModelInspectionException::MALFORMED,
        'Invalid or incomplete glTF model.',
      ],
      [
        [
          'meshes' => [
            ['primitives' => [['attributes' => ['POSITION' => 0], 'mode' => 1]]],
          ],
        ],
        ModelInspectionException::UNSUPPORTED,
        'Unsupported glTF variant.',
      ],
    ];
    foreach ($cases as [$change, $reason, $message]) {
      try {
        $this->inspectBytes(json_encode(array_replace_recursive($model, $change)), 'gltf');
        $this->fail('Invalid glTF accepted.');
      }
      catch (ModelInspectionException $error) {
        $this->assertSame($reason, $error->reason, json_encode($change));
        $this->assertSame($message, $error->getMessage());
      }
    }
  }

  /**
   * Inspection must not open HTTP, HTTPS or file URIs named in the document.
   */
  public function testExternalReferencesDoNotDownload(): void {
    foreach (['http', 'https'] as $scheme) {
      if (in_array($scheme, stream_get_wrappers(), TRUE)) {
        stream_wrapper_unregister($scheme);
      }
      stream_wrapper_register($scheme, NetworkProbeStreamWrapper::class);
    }
    NetworkProbeStreamWrapper::$opened = [];
    $model = $this->model();
    $model['buffers'][0]['uri'] = 'https://example.invalid/mesh.bin';
    try {
      $this->inspectBytes(json_encode($model), 'gltf');
      $this->fail('An external buffer URI was accepted.');
    }
    catch (ModelInspectionException $exception) {
      $this->assertSame(ModelInspectionException::EXTERNAL, $exception->reason);
    }
    $this->assertSame([], NetworkProbeStreamWrapper::$opened);
    foreach (['http', 'https'] as $scheme) {
      stream_wrapper_restore($scheme);
    }
  }

  /**
   * Counts geometry each time the active scene draws it.
   */
  public function testRepeatedMesh(): void {
    $triangles = 1000;
    $positions = str_repeat(self::trianglePositions(), $triangles);
    $model = $this->model();
    $model['buffers'][0] = [
      'byteLength' => strlen($positions),
      'uri' => 'data:application/octet-stream;base64,' . base64_encode($positions),
    ];
    $model['bufferViews'][0]['byteLength'] = strlen($positions);
    $model['accessors'][0]['count'] = 3 * $triangles;
    $model['nodes'] = array_fill(0, 1000, ['mesh' => 0]);
    $model['scenes'][0]['nodes'] = range(0, 999);
    $this->assertSame(1000000, $this->inspectBytes(json_encode($model), 'gltf'));
    $model['nodes'][] = ['mesh' => 0];
    $model['scenes'][0]['nodes'][] = 1000;
    $this->expectException(ModelInspectionException::class);
    $this->inspectBytes(json_encode($model), 'gltf');
  }

}
