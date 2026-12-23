<?php

namespace Drupal\Tests\models_3d\Functional;

use Drupal\file\Entity\File;
use Drupal\field\Entity\FieldConfig;
use Drupal\media\Entity\Media;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;

/**
 * Verifies model validation, display and withdrawal in a Drupal installation.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class ModelTest extends BrowserTestBase {

  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['models_3d', 'block', 'field_ui'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Submits an invalid file in the configured Media upload widget.
   */
  public function testWidget(): void {
    $type = $this->createMediaType('file', ['id' => 'model']);
    $name = $type->getSource()->getConfiguration()['source_field'];
    /** @var \Drupal\field\Entity\FieldConfig $field */
    $field = FieldConfig::loadByName('media', 'model', $name);
    $field
      ->setSetting('file_extensions', 'obj stl')
      ->setSetting('description_field', TRUE)
      ->save();
    $this->container->get('entity_display.repository')
      ->getFormDisplay('media', 'model')
      ->setComponent($name, ['type' => 'models_3d_upload'])
      ->save();
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalPlaceBlock('system_messages_block');
    $this->drupalLogin($this->drupalCreateUser(['create model media', 'view media']));
    $this->drupalGet('media/add/model');
    $this->assertSession()->statusCodeEquals(200);
    $file = $this->container->get('file_system')->realpath('public://') . '/invalid.obj';
    file_put_contents($file, "f 1 2 3\n");
    $this->getSession()->getPage()->attachFileToField('files[' . $name . '_0]', $file);
    $this->getSession()->getPage()->pressButton('Upload');
    $this->assertSession()->pageTextContains('Upload a complete STL');
    file_put_contents($file, "v 0 0 0\nv 1 0 0\nv 0 1 0\nf 1 2 3\n");
    $this->getSession()->getPage()->attachFileToField('files[' . $name . '_0]', $file);
    $this->getSession()->getPage()->pressButton('Upload');
    $this->assertSession()->pageTextNotContains('Upload a complete STL');
    $this->assertSession()->buttonExists('Remove');
  }

  /**
   * Checks upload constraints, escaped descriptions and published access.
   */
  public function testModel(): void {
    $type = $this->createMediaType('file', ['id' => 'model']);
    $name = $type->getSource()->getConfiguration()['source_field'];
    $uri = 'public://shape.obj';
    file_put_contents($uri, "f 1 2 3\n");
    $file = File::create(['uri' => $uri, 'filename' => 'shape.obj', 'status' => 1]);
    $validator = $this->container->get('file.validator');
    $this->assertCount(1, $validator->validate($file, ['ModelMesh' => []]));
    file_put_contents($uri, "v 0 0 0\nv 1 0 0\nv 0 1 0\nf 1 2 3\n");
    clearstatcache();
    $this->assertCount(0, $validator->validate($file, ['ModelMesh' => []]));
    $file->save();
    $media = Media::create([
      'bundle' => 'model',
      'name' => 'A triangle',
      'status' => 1,
      $name => ['target_id' => $file->id()],
    ]);
    $media->save();
    $placement = $this->drupalPlaceBlock('models_3d_viewer', [
      'media_uuid' => $media->uuid(),
      'alternative' => 'One <em>flat</em> triangle.',
      'loading' => 'immediate',
      'renderer' => 'babylon',
    ]);
    $dependencies = $placement->getPlugin()->calculateDependencies();
    $this->assertContains($media->getConfigDependencyName(), $dependencies['content'] ?? []);
    $this->container->get('entity_type.manager')->getStorage('user_role')
      ->load('anonymous')->revokePermission('view media')->save();
    $this->drupalGet('user/login');
    $this->assertSession()->responseNotContains('shape.obj');
    $this->drupalLogin($this->drupalCreateUser(['view media']));
    $this->drupalGet('user');
    $this->assertSession()->elementExists('css', '.models-3d[data-format="obj"][data-loading="immediate"]');
    // Sites that host only Three.js retain a working viewer.
    $renderer = models_3d_babylon_path() ? 'babylon' : 'three';
    $this->assertSession()->elementExists('css', '.models-3d[data-renderer="' . $renderer . '"]');
    $this->assertSession()->responseContains('One &lt;em&gt;flat&lt;/em&gt; triangle.');
    $this->assertSession()->linkExists('Download shape.obj (OBJ)');
    $media->setUnpublished()->save();
    $this->drupalGet('user');
    $this->assertSession()->responseNotContains('shape.obj');
  }

}
