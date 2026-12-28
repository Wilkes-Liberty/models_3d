<?php

namespace Drupal\Tests\models_3d\Functional;

use Drupal\Core\Form\FormState;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\models_3d\Traits\ModelFixturesTrait;

/**
 * Exercises optional scene placement and revocation.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class SceneTest extends BrowserTestBase {

  use MediaTypeCreationTrait;
  use ModelFixturesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['models_3d_arcgis', 'block'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Shows the full ID for each approved scene with a matching title.
   */
  public function testSceneChoices(): void {
    $first = '1' . str_repeat('a', 31);
    $second = '2' . str_repeat('a', 31);
    $scene = ['kind' => 'scene', 'name' => 'Valley'];
    $this->config('arcgis.settings')->set('catalog', [
      $first => $scene,
      $second => $scene,
      str_repeat('b', 32) => ['kind' => 'map', 'name' => 'Valley'],
    ])->save();
    $block = $this->container->get('plugin.manager.block')->createInstance('models_3d_scene');
    $form = $block->blockForm([], new FormState());
    $this->assertSame([
      $first => 'Valley (' . $first . ')',
      $second => 'Valley (' . $second . ')',
    ], $form['portal_id']['#options']);
  }

  /**
   * Ensures a scene respects approval, file access and interactive consent.
   */
  public function testScene(): void {
    $type = $this->createMediaType('file', ['id' => 'model']);
    $name = $type->getSource()->getConfiguration()['source_field'];
    $uri = 'public://shape.gltf';
    $data = pack('g9', 0, 0, 0, 1, 0, 0, 0, 1, 0);
    file_put_contents($uri, json_encode([
      'asset' => ['version' => '2.0'],
      'buffers' => [['byteLength' => 36, 'uri' => 'data:application/octet-stream;base64,' . base64_encode($data)]],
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
    ]));
    $file = File::create(['uri' => $uri, 'filename' => 'shape.gltf', 'status' => 1]);
    $this->assertCount(0, $this->container->get('file.validator')->validate($file, ['ModelMesh' => []]));
    $file->save();
    $media = Media::create([
      'bundle' => 'model',
      'name' => 'A triangle',
      'status' => 1,
      $name => ['target_id' => $file->id()],
    ]);
    $media->save();
    $id = str_repeat('b', 32);
    $settings = $this->config('arcgis.settings');
    $catalog = [$id => ['kind' => 'scene', 'name' => 'A scene']];
    $settings->set('catalog', $catalog)->save();
    $placement = $this->drupalPlaceBlock('models_3d_scene', [
      'media_uuid' => $media->uuid(),
      'alternative' => 'Triangle above a valley.',
      'portal_id' => $id,
      'longitude' => 8.1,
      'latitude' => 45.5,
      'elevation' => 10.0,
      'height' => 3.0,
      'heading' => 0.0,
      'loading' => 'request',
    ]);
    $dependencies = $placement->getPlugin()->calculateDependencies();
    $this->assertContains($media->getConfigDependencyName(), $dependencies['content'] ?? []);
    $this->drupalLogin($this->drupalCreateUser(['view media']));
    $this->drupalGet('user');
    $assert = $this->assertSession();
    $assert->elementExists('css', '[data-model-placement] [data-arcgis-kind="scene"][data-arcgis-auto="0"]');
    $assert->elementNotExists('css', '.models-3d');
    $assert->pageTextNotContains('Preview uses Google model-viewer.');
    $assert->pageTextContains('Latitude 45.5, longitude 8.1');
    $assert->linkExists('Download shape.gltf (GLTF)');
    $settings->set('interactive', FALSE)->save();
    $this->drupalGet('user');
    $assert->elementNotExists('css', '[data-model-placement]');
    $assert->pageTextContains('Triangle above a valley.');
    $settings->set('interactive', TRUE)->set('catalog', [])->save();
    $this->drupalGet('user');
    $assert->responseNotContains($id);
    $media->setUnpublished()->save();
    $this->drupalGet('user');
    $assert->responseNotContains('shape.gltf');
  }

  /**
   * Ordinary model viewing still works when the scene submodule is enabled.
   */
  public function testStandaloneViewerWithoutScene(): void {
    $type = $this->createMediaType('file', ['id' => 'model']);
    $name = $type->getSource()->getConfiguration()['source_field'];
    $uri = 'public://standalone.glb';
    file_put_contents($uri, self::triangleGlb());
    $file = File::create(['uri' => $uri, 'filename' => 'standalone.glb', 'status' => 1]);
    $this->assertCount(0, $this->container->get('file.validator')->validate($file, ['ModelMesh' => []]));
    $file->save();
    $media = Media::create([
      'bundle' => 'model',
      'name' => 'Standalone triangle',
      'status' => 1,
      $name => ['target_id' => $file->id()],
    ]);
    $media->save();
    $this->drupalPlaceBlock('models_3d_viewer', [
      'media_uuid' => $media->uuid(),
      'alternative' => 'Synthetic right triangle. Units are meters. No geographic scene.',
      'loading' => 'request',
      'renderer' => 'three',
    ]);
    $this->drupalLogin($this->drupalCreateUser(['view media']));
    $this->drupalGet('user');
    $assert = $this->assertSession();
    $assert->elementExists('css', '.models-3d[data-format="glb"][data-renderer="google"]');
    $assert->elementNotExists('css', '[data-model-placement]');
    $assert->pageTextContains('Synthetic right triangle');
    $assert->linkExists('Download standalone.glb (GLB)');
  }

}
