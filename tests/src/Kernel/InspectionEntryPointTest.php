<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d\Kernel;

use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\models_3d\Plugin\Validation\Constraint\ModelMeshConstraint;
use Drupal\Tests\models_3d\Traits\ModelFixturesTrait;

/**
 * Runs the same fixtures through the file validator used by imports.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class InspectionEntryPointTest extends KernelTestBase {

  use ModelFixturesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'file', 'models_3d'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'user', 'file']);
  }

  /**
   * Accepts ASCII STL, binary STL and triangular OBJ through file.validator.
   */
  public function testImportsAcceptTheSameFixtures(): void {
    $validator = $this->container->get('file.validator');
    foreach ([
      ['triangle.obj', self::triangleObj()],
      ['triangle.stl', self::asciiStl()],
      ['solid.stl', self::binaryStl()],
      ['triangle.glb', self::triangleGlb()],
      ['triangle.gltf', self::triangleGltf()],
    ] as [$name, $bytes]) {
      $uri = 'public://' . $name;
      file_put_contents($uri, $bytes);
      $file = File::create([
        'uri' => $uri,
        'filename' => $name,
        'status' => 0,
      ]);
      $this->assertCount(0, $validator->validate($file, ['ModelMesh' => []]), $name);
      $this->assertSame($bytes, file_get_contents($uri));
    }
  }

  /**
   * Refuses invalid input with a correction and leaves the file bytes in place.
   */
  public function testRefusalLeavesFileUnchanged(): void {
    $constraint = new ModelMeshConstraint();
    $cases = [
      ['empty.obj', '', $constraint->emptyMessage],
      ['faces.obj', "f 1 2 3\n", $constraint->indexMessage],
      [
        'index.obj',
        "v 0 0 0\nv 1 0 0\nv 0 1 0\nf 1 2 4\n",
        $constraint->indexMessage,
      ],
      [
        'flat.obj',
        "v 0 0 0\nv 1 0 0\nv 0 1 0\nf 1 2 1\n",
        $constraint->geometryMessage,
      ],
      [
        'remote.obj',
        "v 0 0 0\nv 1 0 0\nv 0 1 0\nf 1 2 3\nmtllib http://example.invalid/x.mtl\n",
        $constraint->externalMessage,
      ],
      ['notes.txt', self::triangleObj(), $constraint->formatMessage],
      ['broken.glb', substr(self::triangleGlb(), 0, 12), $constraint->malformedMessage],
      [
        'ext.gltf',
        json_encode(
          json_decode(self::triangleGltf(), TRUE, 512, JSON_THROW_ON_ERROR) + [
            'extensionsRequired' => ['KHR_draco_mesh_compression'],
          ],
          JSON_THROW_ON_ERROR,
        ),
        $constraint->unsupportedMessage,
      ],
    ];
    $validator = $this->container->get('file.validator');
    $kept = 'public://original.obj';
    file_put_contents($kept, self::triangleObj());
    foreach ($cases as [$name, $bytes, $message]) {
      $uri = 'public://' . $name;
      file_put_contents($uri, $bytes);
      $file = File::create([
        'uri' => $uri,
        'filename' => $name,
        'status' => 0,
      ]);
      $violations = $validator->validate($file, ['ModelMesh' => []]);
      $this->assertCount(1, $violations, $name);
      $this->assertSame($message, (string) $violations[0]->getMessage(), $name);
      $this->assertSame($bytes, file_get_contents($uri), $name);
      $this->assertTrue($file->isNew(), $name);
    }
    $this->assertSame(self::triangleObj(), file_get_contents($kept));
  }

}
