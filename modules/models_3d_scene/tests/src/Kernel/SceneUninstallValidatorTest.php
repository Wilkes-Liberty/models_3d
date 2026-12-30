<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d_scene\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\models_3d_scene\Packages;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;

/**
 * Exercises scene protection through Drupal's module installer.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class SceneUninstallValidatorTest extends KernelTestBase {

  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'file', 'image', 'filter', 'media',
    'models_3d', 'models_3d_scene',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'user', 'field', 'file', 'media']);
    $this->installConfig(['models_3d_scene']);
    $this->createMediaType('file', ['id' => 'document']);
  }

  /**
   * Includes unpublished items on custom scene types but ignores other Media.
   */
  public function testSceneUninstall(): void {
    $installer = $this->container->get('module_installer');
    Media::create(['bundle' => 'document', 'name' => 'Instructions'])->save();
    $this->createMediaType('models_3d_scene', ['id' => 'exhibit']);
    $initial = $installer->validateUninstall(['models_3d_scene']);
    $this->assertSame([], $initial);

    $draft = Media::create([
      'bundle' => 'exhibit',
      'name' => 'Exhibit layout',
      'status' => 0,
    ]);
    $draft->save();
    $metadata = $this->container->get('keyvalue')->get('models_3d_scene');
    $metadata->set('package', 'reviewed');
    $reasons = $installer->validateUninstall(['models_3d_scene']);
    $this->assertArrayHasKey('models_3d_scene', $reasons);
    $this->assertStringContainsString('including drafts', (string) $reasons['models_3d_scene'][0]);
    $this->assertSame('reviewed', $metadata->get('package'));
    $draft->delete();
    $this->assertSame([], $installer->validateUninstall(['models_3d_scene']));
    $this->assertSame('reviewed', $metadata->get('package'));
    $this->assertTrue($installer->uninstall(['models_3d_scene']));
    $this->assertSame([], $metadata->getAll());
    $this->assertNull(FieldStorageConfig::loadByName('media', Packages::FIELD));
  }

  /**
   * Protects other Media types that share the module's field storage.
   */
  public function testSharedStorage(): void {
    $storage = FieldStorageConfig::loadByName('media', Packages::FIELD);
    $this->assertNotNull($storage);
    $this->assertContains('models_3d_scene', $storage->getDependencies()['module']);
    $field = FieldConfig::create([
      'field_storage' => $storage,
      'bundle' => 'document',
      'label' => 'Source package',
    ]);
    $field->save();
    $installer = $this->container->get('module_installer');
    $reasons = $installer->validateUninstall(['models_3d_scene']);
    $this->assertArrayHasKey('models_3d_scene', $reasons);
    $this->assertStringContainsString('other Media types', (string) $reasons['models_3d_scene'][0]);
    $field->delete();
    $this->assertSame([], $installer->validateUninstall(['models_3d_scene']));
  }

}
