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
  protected static $modules = ['system', 'models_3d', 'field', 'user', 'file', 'entity_test', 'block'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
  }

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
   * The formatter remains available to Views and Layout Builder.
   */
  public function testFormatterDiscovery(): void {
    $definition = $this->container->get('plugin.manager.field.formatter')
      ->getDefinition('models_3d_viewer');
    $this->assertContains('file', $definition['field_types']);
    $block = $this->container->get('plugin.manager.block')
      ->getDefinition('models_3d_viewer');
    $this->assertSame('Media', (string) $block['category']);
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
          if (models_3d_asset('model-viewer.js')) {
            $this->assertSame('Preview uses Google model-viewer.', (string) $build['engine']['#value']);
            $this->assertDecoderSettings($build);
          }
          else {
            $this->assertArrayNotHasKey('engine', $build);
          }
          continue;
        }
        $expected = $choice !== 'three' && models_3d_asset($choice . '.js') ? $choice : 'three';
        $this->assertSame($expected, $build['#attributes']['data-renderer']);
        if ($expected === 'three' && !is_readable($path . 'three.js')) {
          $this->assertArrayNotHasKey('#attached', $build);
          $this->assertArrayHasKey('unavailable', $build);
          $this->assertArrayNotHasKey('engine', $build);
        }
        else {
          $this->assertSame(['models_3d/viewer'], $build['#attached']['library']);
          $label = match ($expected) {
            'babylon' => 'Preview uses Babylon.js.',
            'vtk' => 'Preview uses VTK.js.',
            default => 'Preview uses Three.js.',
          };
          $this->assertSame($label, (string) $build['engine']['#value']);
          $this->assertDecoderSettings($build);
        }
      }
    }
  }

  /**
   * Local decoder URLs are advertised only when the built files exist.
   */
  public function testDecoderLibraryPaths(): void {
    $file = Url::fromUri('base:sample.glb');
    $build = Viewer::build($file, 'glb', 'Sample', 'A hollow cone.');
    $this->assertDecoderSettings($build);
    $libraries = $this->container->get('library.discovery')->getLibrariesByExtension('models_3d');
    foreach (['three', 'babylon_engine', 'vtk_engine', 'model_viewer'] as $name) {
      if (isset($libraries[$name])) {
        $this->assertNotEmpty($libraries[$name]['js']);
      }
    }
  }

  /**
   * Asserts decoder settings match the files deployed next to the viewer.
   */
  private function assertDecoderSettings(array $build): void {
    if (!isset($build['#attached']['drupalSettings'])) {
      return;
    }
    $settings = $build['#attached']['drupalSettings']['models3dDecoders'] ?? NULL;
    $this->assertIsArray($settings);
    $directory = models_3d_library_path();
    $root = \Drupal::root();
    foreach ([
      'draco' => 'decoders/draco/draco_decoder.wasm',
      'ktx2' => 'decoders/basis/basis_transcoder.wasm',
    ] as $key => $file) {
      $path = $directory . $file;
      if (is_readable($root . '/' . $path) && filesize($root . '/' . $path)) {
        $this->assertSame(base_path() . dirname($path) . '/', $settings[$key]);
      }
      else {
        $this->assertArrayNotHasKey($key, $settings);
      }
    }
  }

  /**
   * Site settings invalidate inherited defaults and preserve explicit choices.
   */
  public function testSiteDefaults(): void {
    $file = Url::fromUri('base:sample.obj');
    $this->config('models_3d.settings')->set('loading', 'immediate')->set('renderer', 'three')->save();
    $auto = Viewer::build($file, 'obj', 'Sample', 'Cone', loading: 'site', renderer: 'site');
    $this->assertSame('immediate', $auto['#attributes']['data-loading']);
    $this->assertContains('config:models_3d.settings', $auto['#cache']['tags']);
    $manual = Viewer::build($file, 'obj', 'Sample', 'Cone', loading: 'request');
    $this->assertSame('request', $manual['#attributes']['data-loading']);
  }

}
