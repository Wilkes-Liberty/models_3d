<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d\Kernel;

use Drupal\field_guard\ProtectedFieldMap;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\EntityRepository;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\field\Entity\FieldConfig;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\media\Entity\Media;
use Drupal\models_3d\Controller\ModelMetadata;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

/**
 * Checks private metadata access, translation and cache invalidation.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class ModelMetadataTest extends KernelTestBase {

  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'file', 'image', 'filter', 'media', 'language',
    'block', 'models_3d', 'models_3d_access_test',
  ];

  /**
   * Checks the actual route and the response from current entity information.
   */
  public function testModelMetadata(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'user', 'field', 'file', 'media']);
    User::create(['uid' => 1, 'name' => 'Root', 'status' => 1])->save();
    $french = ConfigurableLanguage::createFromLangcode('fr');
    $french->save();
    $type = $this->createMediaType('file', ['id' => 'model']);
    $source = $type->getSource()->getConfiguration()['source_field'];
    $field = FieldConfig::loadByName('media', 'model', $source);
    $this->assertInstanceOf(FieldConfig::class, $field);
    $field->setSetting('description_field', TRUE)->setTranslatable(TRUE)->save();
    $displays = $this->container->get('entity_display.repository');
    $display = $displays->getViewDisplay('media', 'model');
    $file = File::create([
      'uri' => 'public://internal-demo.obj',
      'filename' => 'internal-demo.obj',
      'filesize' => 42,
      'status' => 1,
    ]);
    $file->save();
    $media = Media::create([
      'bundle' => 'model',
      'name' => 'Hidden label',
      'langcode' => 'en',
      'status' => 1,
      $source => [
        'target_id' => $file->id(),
        'description' => '<em>Model</em> at https://example.invalid/sensitive',
      ],
    ]);
    $media->addTranslation('fr', [
      'name' => 'Modèle',
      'status' => 1,
      $source => ['target_id' => $file->id(), 'description' => 'Un modèle.'],
    ]);
    $media->save();
    $uuid = $media->uuid();

    $this->container->get('router.builder')->rebuild();
    $access = $this->container->get('access_manager');
    $metadataPermission = 'view approved model metadata';
    $viewOnly = $this->account('model_view', ['view media']);
    $metadataOnly = $this->account('model_metadata_only', [$metadataPermission]);
    $reader = $this->account('model_reader', ['view media', $metadataPermission]);
    $this->assertFalse($access->checkNamedRoute('models_3d.metadata', ['uuid' => $uuid], new AnonymousUserSession()));
    $this->assertFalse($access->checkNamedRoute('models_3d.metadata', ['uuid' => $uuid], $viewOnly));
    $this->assertTrue($access->checkNamedRoute('models_3d.metadata', ['uuid' => $uuid], $reader));

    $currentUser = $this->container->get('current_user');
    $currentUser->setAccount($metadataOnly);
    $controller = ModelMetadata::create($this->container);
    $this->assertSame(404, $controller->get($uuid)->getStatusCode());
    $currentUser->setAccount($reader);
    $missing = $controller->get('99999999-9999-9999-9999-999999999999');
    $this->assertSame(404, $missing->getStatusCode());
    $this->assertSame(0, $missing->getCacheableMetadata()->getCacheMaxAge());
    $this->assertContains('media_list', $missing->getCacheableMetadata()->getCacheTags());
    $unconfigured = $controller->get($uuid);
    $this->assertSame(404, $unconfigured->getStatusCode());
    $cache = $this->container->get('cache.data');
    $cache->set('model_without_display', TRUE, Cache::PERMANENT, $unconfigured->getCacheableMetadata()->getCacheTags());
    $display->setComponent($source, ['type' => 'models_3d_viewer'])->save();
    $this->assertFalse($cache->get('model_without_display'));

    $response = $controller->get($uuid);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertTrue($response->headers->hasCacheControlDirective('private'));
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    $expected = ['uuid' => $uuid, 'language' => 'en', 'format' => 'obj', 'bytes' => 42];
    $this->assertSame($expected, json_decode($response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR));
    $tags = $response->getCacheableMetadata()->getCacheTags();
    $this->assertContains('media:' . $media->id(), $tags);
    $this->assertContains('file:' . $file->id(), $tags);
    $this->assertContains('config:media.type.model', $tags);
    $this->assertContains('config:field.field.media.model.' . $source, $tags);
    $this->assertContains('config:core.entity_view_display.media.model.default', $tags);
    $contexts = $response->getCacheableMetadata()->getCacheContexts();
    $this->assertContains('languages:language_content', $contexts);
    $this->assertContains('user.permissions', $contexts);

    $block = $this->container->get('plugin.manager.block')->createInstance('models_3d_viewer', ['media_uuid' => $uuid]);
    $this->assertTrue($block->access($reader));
    foreach (['field', 'download', 'filename', 'filesize', 'uuid', 'langcode'] as $denial) {
      $role = 'model_deny_' . $denial;
      Role::create(['id' => $role, 'label' => $role])->save();
      $denied = User::create(['name' => $role, 'status' => 1, 'roles' => ['model_reader', $role]]);
      $denied->save();
      $currentUser->setAccount($denied);
      $response = $controller->get($uuid);
      $this->assertSame(404, $response->getStatusCode());
      $this->assertContains('user.roles:' . $role, $response->getCacheableMetadata()->getCacheContexts());
      if (in_array($denial, ['field', 'download', 'filename'], TRUE)) {
        $this->assertFalse($block->access($denied));
      }
      $this->assertSame(['error' => 'model_unavailable'], json_decode($response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR));
    }
    $currentUser->setAccount($reader);

    $uriDenied = $this->account('model_deny_uri', ['view media', $metadataPermission]);
    $currentUser->setAccount($uriDenied);
    $render = $media->get($source)->view(['type' => 'models_3d_viewer', 'label' => 'hidden']);
    $this->assertArrayNotHasKey(0, $render);
    $this->assertContains('user.roles:model_deny_uri', $render['#cache']['contexts']);
    $currentUser->setAccount($reader);
    $this->assertArrayHasKey(0, $media->get($source)->view(['type' => 'models_3d_viewer', 'label' => 'hidden']));

    $language = $this->createMock(LanguageManagerInterface::class);
    $language->method('getCurrentLanguage')->with(LanguageInterface::TYPE_CONTENT)->willReturn($french);
    $language->method('getFallbackCandidates')->willReturn(['fr' => 'fr']);
    $repository = new EntityRepository(
      $this->container->get('entity_type.manager'),
      $language,
      $this->container->get('context.repository'),
    );
    $translated = new ModelMetadata($repository, $displays, $reader);
    $expected['language'] = 'fr';
    $this->assertSame($expected, json_decode($translated->get($uuid)->getContent(), TRUE, 512, JSON_THROW_ON_ERROR));
    $media->getTranslation('fr')->set($source, ['target_id' => $file->id(), 'description' => ''])->save();
    $this->assertSame(404, $translated->get($uuid)->getStatusCode());
    $this->assertSame(200, $controller->get($uuid)->getStatusCode());

    $cache->set('model_with_display', TRUE, Cache::PERMANENT, $tags);
    $display->removeComponent($source)->save();
    $this->assertFalse($cache->get('model_with_display'));
    $this->assertSame(404, $controller->get($uuid)->getStatusCode());
    $display->setComponent($source, ['type' => 'models_3d_viewer'])->save();
    $cache->set('model_description_enabled', TRUE, Cache::PERMANENT, $tags);
    $field->setSetting('description_field', FALSE)->save();
    $this->assertFalse($cache->get('model_description_enabled'));
    $mediaStorage = $this->container->get('entity_type.manager')->getStorage('media');
    // Recreate the field item list as the next HTTP request would.
    $mediaStorage->resetCache([$media->id()]);
    $this->assertSame(404, $controller->get($uuid)->getStatusCode());
    $field->setSetting('description_field', TRUE)->save();
    $cache->set('model_file', TRUE, Cache::PERMANENT, $tags);
    $file->setSize(43);
    $file->save();
    $this->assertFalse($cache->get('model_file'));
    $mediaStorage->resetCache([$media->id()]);
    $this->assertSame(43, json_decode($controller->get($uuid)->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['bytes']);
    $cache->set('model_published', TRUE, Cache::PERMANENT, $tags);
    $media->setUnpublished()->save();
    $this->assertFalse($cache->get('model_published'));
    $this->assertSame(404, $controller->get($uuid)->getStatusCode());

    $media->setPublished()->save();
    // Exercise the optional policy on the same warmed entity and request.
    if (class_exists(ProtectedFieldMap::class)) {
      $this->enableModules(['field_guard']);
      $this->installConfig(['field_guard']);
      $controller = ModelMetadata::create($this->container);
      $this->container->get('current_user')->setAccount($reader);
      $this->assertSame(200, $controller->get($uuid)->getStatusCode());
      $policy = $this->config('field_guard.settings');
      foreach ([
        ['media', 'model', $source],
        ['media', 'model', 'langcode'],
        ['media', 'model', 'uuid'],
        ['file', 'file', 'filename'],
        ['file', 'file', 'filesize'],
      ] as [$entity, $bundle, $property]) {
        $policy->set('protected', [
          $entity => [$bundle => [$property => ['view' => 'administer users']]],
        ])->save();
        $hidden = $controller->get($uuid);
        $this->assertSame(404, $hidden->getStatusCode(), $property);
        $this->assertContains('config:field_guard.settings', $hidden->getCacheableMetadata()->getCacheTags());
        $policy->set('protected', [])->save();
        $this->assertSame(200, $controller->get($uuid)->getStatusCode());
      }
      $this->disableModules(['field_guard']);
      $this->container->get('current_user')->setAccount($reader);
      $this->assertSame(200, ModelMetadata::create($this->container)->get($uuid)->getStatusCode());
    }
  }

  /**
   * Creates an authenticated account with a role scoped to the given checks.
   */
  private function account(string $role, array $permissions): User {
    Role::create(['id' => $role, 'label' => $role, 'permissions' => $permissions])->save();
    $account = User::create(['name' => $role, 'status' => 1, 'roles' => [$role]]);
    $account->save();
    return $account;
  }

}
