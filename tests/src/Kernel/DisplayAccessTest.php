<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d\Kernel;

use Drupal\Core\Entity\EntityReferenceSelection\SelectionInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\StreamWrapper\PrivateStream;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\models_3d\Traits\ModelFixturesTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

/**
 * Checks formatter, block and private file access without clearing caches.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class DisplayAccessTest extends KernelTestBase {

  use MediaTypeCreationTrait;
  use ModelFixturesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'file', 'image', 'filter', 'media', 'block',
    'entity_test', 'models_3d', 'models_3d_access_test',
  ];

  /**
   * Warm displays, then revoke field, file and publication access.
   */
  public function testDisplayModes(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('entity_test');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'user', 'field', 'file', 'media', 'block']);
    User::create(['uid' => 1, 'name' => 'Root', 'status' => 1])->save();
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    mkdir($this->siteDirectory . '/private', 0777, TRUE);
    $this->container->get('stream_wrapper_manager')->registerWrapper(
      'private',
      PrivateStream::class,
      StreamWrapperInterface::WRITE_VISIBLE,
    );

    FieldStorageConfig::create([
      'field_name' => 'model',
      'entity_type' => 'entity_test',
      'type' => 'file',
    ])->save();
    FieldConfig::create([
      'entity_type' => 'entity_test',
      'field_name' => 'model',
      'bundle' => 'entity_test',
      'settings' => ['description_field' => TRUE],
    ])->save();

    $type = $this->createMediaType('file', ['id' => 'model']);
    $source = $type->getSource()->getConfiguration()['source_field'];
    /** @var \Drupal\field\Entity\FieldConfig $field */
    $field = FieldConfig::loadByName('media', 'model', $source);
    $field->setSetting('description_field', TRUE)->save();
    $this->container->get('entity_display.repository')
      ->getViewDisplay('media', 'model')
      ->setComponent($source, ['type' => 'models_3d_viewer'])
      ->save();

    $public = $this->file('public://shown.obj', 'shown.obj');
    $private = $this->file('private://hidden.obj', 'hidden.obj');
    $host = EntityTest::create();
    $options = ['type' => 'models_3d_viewer', 'label' => 'hidden'];
    $host->set('model', [
      'target_id' => $public->id(),
      'description' => 'A public triangle.',
    ]);
    $publicBuild = $host->get('model')->view($options);
    $this->assertArrayHasKey(0, $publicBuild);
    $this->assertSame('A public triangle.', $publicBuild[0]['description']['text']['#plain_text']);
    $this->assertArrayHasKey('download', $publicBuild[0]);

    $host->set('model', [
      'target_id' => $private->id(),
      'description' => 'A private triangle.',
    ]);
    $privateBuild = $host->get('model')->view($options);
    $this->assertArrayNotHasKey(0, $privateBuild);

    $media = Media::create([
      'bundle' => 'model',
      'name' => 'Published model',
      'status' => 1,
      $source => [
        'target_id' => $public->id(),
        'description' => 'Caption for the block.',
      ],
    ]);
    $media->save();
    Role::create([
      'id' => 'model_reader',
      'label' => 'model_reader',
      'permissions' => ['view media'],
    ])->save();
    $reader = User::create(['name' => 'reader', 'status' => 1, 'roles' => ['model_reader']]);
    $reader->save();
    $this->container->get('current_user')->setAccount($reader);

    // Existing File source Media can be reused without changing its bundle.
    $selection = $this->container->get('plugin.manager.entity_reference_selection')
      ->getInstance(['target_type' => 'media', 'handler' => 'models_3d:media']);
    $this->assertInstanceOf(SelectionInterface::class, $selection);
    $this->assertSame('Published model · OBJ', $selection->getReferenceableEntities('Published')['model'][$media->id()]);
    $scene = $this->container->get('plugin.manager.entity_reference_selection')
      ->getInstance([
        'target_type' => 'media',
        'handler' => 'models_3d:media',
        'formats' => ['glb', 'gltf'],
      ]);
    $this->assertInstanceOf(SelectionInterface::class, $scene);
    $this->assertSame([], $scene->getReferenceableEntities('Published'));
    $this->assertSame([], $scene->validateReferenceableEntities([$media->id()]));
    $block = $this->container->get('plugin.manager.block')->createInstance('models_3d_viewer', []);
    $form_state = (new FormState())->setValues(['model' => $media->id(), 'alternative' => '']);
    $block->blockValidate([], $form_state);
    $this->assertSame([], $form_state->getErrors());
    $this->assertEquals($public->id(), $media->get($source)->first()->get('target_id')->getValue());

    $settings = [
      'media_uuid' => $media->uuid(),
      'alternative' => 'Placement alternative.',
      'renderer' => 'three',
      'loading' => 'request',
    ];
    $block = $this->container->get('plugin.manager.block')
      ->createInstance('models_3d_viewer', $settings);
    $placement = $block->build();
    $this->assertArrayHasKey('model', $placement);
    $this->assertSame('Placement alternative.', $placement['model'][0]['description']['text']['#plain_text']);
    $this->assertArrayHasKey('download', $placement['model'][0]);

    $info = $this->container->get('module_handler')->invokeAll('visualizations_info');
    $this->assertSame([], $info['models_3d_viewer'] ?? NULL);

    $replacement = $this->file('public://replaced.obj', 'replaced.obj');
    $media->set($source, [
      'target_id' => $replacement->id(),
      'description' => 'Caption for the block.',
    ])->save();
    $this->container->get('entity_type.manager')->getStorage('media')->resetCache([$media->id()]);
    $afterReplace = $this->container->get('plugin.manager.block')
      ->createInstance('models_3d_viewer', $settings)->build();
    $this->assertStringContainsString('replaced.obj', (string) $afterReplace['model'][0]['download']['#title']);

    $media->setUnpublished()->save();
    $this->container->get('entity_type.manager')->getStorage('media')->resetCache([$media->id()]);
    $this->assertFalse($this->container->get('plugin.manager.block')
      ->createInstance('models_3d_viewer', $settings)->access($reader));

    $media->setPublished()->save();
    Role::create([
      'id' => 'model_deny_download',
      'label' => 'model_deny_download',
    ])->save();
    $denied = User::create([
      'name' => 'denied',
      'status' => 1,
      'roles' => ['model_reader', 'model_deny_download'],
    ]);
    $denied->save();
    $this->container->get('current_user')->setAccount($denied);
    $this->assertSame(0, $selection->countReferenceableEntities('Published'));
    $this->assertSame([], $selection->getReferenceableEntities('Published'));
    $this->assertSame([], $selection->validateReferenceableEntities([$media->id()]));
    $this->assertFalse($this->container->get('plugin.manager.block')
      ->createInstance('models_3d_viewer', $settings)->access($denied));
    $this->container->get('current_user')->setAccount($reader);
    $media->get($source)->first()->set('description', '');
    $media->save();
    $block->blockValidate([], $form_state);
    $this->assertArrayHasKey('alternative', $form_state->getErrors());
    $form_state->clearErrors();
    $form_state->setValue('alternative', 'A triangle.');
    file_put_contents($replacement->getFileUri(), "f 1 2 3\n");
    $block->blockValidate([], $form_state);
    $this->assertArrayHasKey('model', $form_state->getErrors());
    $form_state->clearErrors();
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $this->assertFalse($this->container->get('plugin.manager.block')
      ->createInstance('models_3d_viewer', $settings)->access(new AnonymousUserSession()));
  }

  /**
   * Creates a managed file with triangular OBJ bytes.
   */
  private function file(string $uri, string $name): File {
    file_put_contents($uri, self::triangleObj());
    $file = File::create([
      'uri' => $uri,
      'filename' => $name,
      'status' => 1,
      'filesize' => strlen(self::triangleObj()),
    ]);
    $file->save();
    return $file;
  }

}
