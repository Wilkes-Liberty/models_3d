<?php

namespace Drupal\Tests\models_3d\Unit;

use Drupal\models_3d\GltfPackage;
use Drupal\models_3d\Mesh;
use Drupal\models_3d\MissingResourceException;
use Drupal\models_3d\ModelInspectionException;
use Drupal\Tests\models_3d\Traits\ModelFixturesTrait;
use PHPUnit\Framework\TestCase;

/**
 * Exercises conversion with local resources and real indexed geometry.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\Group('models_3d')]
final class GltfPackageTest extends TestCase {

  use ModelFixturesTrait;

  /**
   * Staged fixtures with unrelated physical names.
   */
  private array $files = [];

  /**
   * Returns a package descriptor whose buffer includes unsigned indices.
   */
  private function model(): array {
    return [
      'asset' => ['version' => '2.0'],
      'buffers' => [['uri' => 'mesh.bin', 'byteLength' => 39]],
      'bufferViews' => [
        ['buffer' => 0, 'byteLength' => 36],
        ['buffer' => 0, 'byteOffset' => 36, 'byteLength' => 3],
      ],
      'accessors' => [
        [
          'bufferView' => 0,
          'componentType' => 5126,
          'type' => 'VEC3',
          'count' => 3,
          'min' => [0, 0, 0],
          'max' => [1, 1, 0],
        ],
        ['bufferView' => 1, 'componentType' => 5121, 'type' => 'SCALAR', 'count' => 3],
      ],
      'meshes' => [['primitives' => [['attributes' => ['POSITION' => 0], 'indices' => 1]]]],
      'nodes' => [['mesh' => 0]],
      'scenes' => [['nodes' => [0]]],
      'images' => [['uri' => 'textures/plane.png']],
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['plane.gltf', 'mesh.bin', 'textures/plane.png'] as $name) {
      $this->files['set/' . $name] = tempnam(sys_get_temp_dir(), 'gltf-');
    }
    file_put_contents($this->files['set/plane.gltf'], json_encode($this->model()));
    file_put_contents($this->files['set/mesh.bin'], pack('g9C3', 0, 0, 0, 1, 0, 0, 0, 1, 0, 0, 1, 2));
    file_put_contents($this->files['set/textures/plane.png'], base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->files as $path) {
      unlink($path);
    }
    parent::tearDown();
  }

  /**
   * Preserves binary values and makes the result usable without the archive.
   */
  public function testConvert(): void {
    $json = GltfPackage::convert($this->files);
    $this->assertSame($json, GltfPackage::convert(array_reverse($this->files)));
    $model = json_decode($json, TRUE);
    $this->assertSame('data:application/octet-stream;base64,' . base64_encode(file_get_contents($this->files['set/mesh.bin'])), $model['buffers'][0]['uri']);
    $this->assertStringStartsWith('data:image/png;base64,', $model['images'][0]['uri']);
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $json);
    $this->assertSame(1, Mesh::inspect($stream, 'gltf'));
    fclose($stream);
  }

  /**
   * A JPEG can be embedded only when the file type matches its name.
   */
  public function testJpeg(): void {
    $model = $this->model();
    $model['images'][0]['uri'] = 'textures/plane.jpg';
    file_put_contents($this->files['set/plane.gltf'], json_encode($model));
    $files = $this->files;
    $files['set/textures/plane.jpg'] = $files['set/textures/plane.png'];
    unset($files['set/textures/plane.png']);
    $this->reject($files);
    $this->assertTrue(imagejpeg(imagecreatetruecolor(2, 2), $files['set/textures/plane.jpg']));
    $result = json_decode(GltfPackage::convert($files), TRUE);
    $this->assertStringStartsWith('data:image/jpeg;base64,', $result['images'][0]['uri']);
  }

  /**
   * Sidecar glTF is converted from staged files and refused as a single upload.
   */
  public function testSidecarIsSeparateFromSingleFile(): void {
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, file_get_contents($this->files['set/plane.gltf']));
    try {
      Mesh::inspect($stream, 'gltf');
      $this->fail('A sidecar descriptor was accepted as a single-file upload.');
    }
    catch (ModelInspectionException $exception) {
      $this->assertSame(ModelInspectionException::EXTERNAL, $exception->reason);
    }
    finally {
      fclose($stream);
    }
    $json = GltfPackage::convert($this->files);
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $json);
    $this->assertSame(1, Mesh::inspect($stream, 'gltf'));
    fclose($stream);
  }

  /**
   * Disallows missing, ambiguous or unsupported package members and URLs.
   */
  public function testRejectedResources(): void {
    $files = $this->files;
    unset($files['set/mesh.bin']);
    try {
      GltfPackage::convert($files);
      $this->fail('A missing sidecar buffer was accepted.');
    }
    catch (MissingResourceException $exception) {
      $this->assertSame('set/mesh.bin', $exception->member);
      $this->assertSame('Missing local model resource.', $exception->getMessage());
    }
    foreach (['other.gltf', 'extra.bin', '../outside.bin', 'set/MESH.bin'] as $extra) {
      $this->reject($this->files + [$extra => $this->files['set/mesh.bin']]);
    }
    foreach (['../mesh.bin', 'https://example.org/mesh.bin', '/mesh.bin', 'mesh%2ebin', 'mesh.bin?x', 'mesh.bin#x'] as $uri) {
      $model = $this->model();
      $model['buffers'][0]['uri'] = $uri;
      file_put_contents($this->files['set/plane.gltf'], json_encode($model));
      $this->reject($this->files);
    }
    file_put_contents($this->files['set/plane.gltf'], json_encode($this->model()));
    file_put_contents($this->files['set/textures/plane.png'], 'not a texture');
    $this->reject($this->files);
  }

  /**
   * Rejects incomplete buffers, invalid indices and unusable coordinates.
   */
  public function testRejectedGeometry(): void {
    foreach ([
      'incomplete',
      pack('g9C3', 0, 0, 0, 1, 0, 0, 0, 1, 0, 0, 1, 3),
      pack('g9C3', 0, 0, 0, 1, 0, 0, 0, 1, 0, 0, 1, 0),
      pack('g9C3', 0, 0, 0, 1, 0, 0, NAN, 1, 0, 0, 1, 2),
    ] as $bytes) {
      file_put_contents($this->files['set/mesh.bin'], $bytes);
      $this->reject($this->files);
    }
  }

  /**
   * All validation errors have a common public exception contract.
   */
  private function reject(array $files): void {
    try {
      GltfPackage::convert($files);
    }
    catch (\RuntimeException $e) {
      $this->assertNotEmpty($e->getMessage());
      return;
    }
    $this->fail('Invalid package accepted.');
  }

}
