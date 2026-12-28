<?php

namespace Drupal\Tests\models_3d\Kernel;

use Drupal\Core\Url;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\models_3d\Viewer;

/**
 * Checks the rendering contract with and without locally built bundles.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class ViewerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'models_3d', 'field', 'user', 'file', 'entity_test'];

  /**
   * An unreferenced private file must not leak through a field preview.
   */
  public function testPrivateFile(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('entity_test');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['user', 'field']);
    FieldStorageConfig::create([
      'field_name' => 'model',
      'entity_type' => 'entity_test',
      'type' => 'file',
    ])->save();
    FieldConfig::create([
      'entity_type' => 'entity_test',
      'field_name' => 'model',
      'bundle' => 'entity_test',
    ])->save();
    $host = EntityTest::create();
    $options = ['type' => 'models_3d_viewer', 'label' => 'hidden'];
    foreach (['private', 'public'] as $scheme) {
      $file = File::create([
        'uri' => $scheme . '://test.obj',
        'uid' => 2,
        'filename' => 'test.obj',
        'status' => 1,
        'filesize' => 1,
      ]);
      $file->save();
      $host->set('model', ['target_id' => $file->id()]);
      $build = $host->get('model')->view($options);
      $this->assertSame($scheme === 'public', isset($build[0]['download']));
    }
  }

  /**
   * A missing bundle must leave an accessible description and download.
   */
  public function testRenderers(): void {
    $path = \Drupal::root() . '/' . models_3d_library_path();
    foreach (['stl', 'obj', 'glb', 'gltf'] as $format) {
      $file = Url::fromUri('base:sample.' . $format);
      foreach (['three', 'babylon', 'vtk'] as $choice) {
        $build = Viewer::build($file, $format, 'Sample', 'A hollow cone.', renderer: $choice);
        $this->assertSame($file, $build['download']['#url']);
        $this->assertSame('A hollow cone.', $build['description']['text']['#plain_text']);
        $this->assertSame('request', $build['#attributes']['data-loading']);
        if (in_array($format, ['glb', 'gltf'], TRUE)) {
          $this->assertSame('google', $build['#attributes']['data-renderer']);
          $this->assertContains('models_3d/gltf', $build['#attached']['library']);
          continue;
        }
        $expected = $choice !== 'three' && models_3d_asset($choice . '.js') ? $choice : 'three';
        $this->assertSame($expected, $build['#attributes']['data-renderer']);
        if ($expected === 'three' && !is_readable($path . 'three.js')) {
          $this->assertArrayNotHasKey('#attached', $build);
          $this->assertArrayHasKey('unavailable', $build);
        }
        else {
          $this->assertSame(['models_3d/viewer'], $build['#attached']['library']);
        }
      }
    }
  }

}
