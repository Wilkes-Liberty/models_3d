<?php

declare(strict_types=1);

namespace Drupal\models_3d\Controller;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\models_3d\ModelMedia;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Projects metadata from one accessible, explicitly formatted model.
 */
final class ModelMetadata implements ContainerInjectionInterface {

  /**
   * Constructs the metadata endpoint.
   */
  public function __construct(
    private readonly EntityRepositoryInterface $repository,
    private readonly EntityDisplayRepositoryInterface $displays,
    private readonly AccountInterface $account,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('entity.repository'),
      $container->get('entity_display.repository'),
      $container->get('current_user'),
    );
  }

  /**
   * Returns only UUID, translated language, format and stored file size.
   */
  public function get(string $uuid): CacheableJsonResponse {
    $media = ModelMedia::load($this->repository, $uuid);
    $model = ModelMedia::inspect($media, $this->account);
    $cache = (new CacheableMetadata())
      ->addCacheContexts(['user.permissions', 'user.roles:authenticated', 'languages:language_content'])
      ->addCacheableDependency($model['access']);
    $payload = [];
    if (!$media) {
      // A request can name an unlimited number of nonexistent UUIDs.
      $cache->setCacheMaxAge(0);
    }
    elseif (isset($model['field'], $model['file'], $model['format'])) {
      $permission = $media->get('uuid')->access('view', $this->account, TRUE)
        ->andIf($media->get('langcode')->access('view', $this->account, TRUE))
        ->andIf($model['file']->get('filesize')->access('view', $this->account, TRUE));
      $cache->addCacheableDependency($permission);
      $field = $model['field'];
      $display = $this->displays->getViewDisplay('media', $media->bundle());
      $component = $display->getComponent($field->getName());
      $cache->addCacheableDependency($display);
      if ($display->isNew()) {
        // Saving the first display invalidates the list tag.
        $cache->addCacheTags($display->getEntityType()->getListCacheTags());
      }
      if ($permission->isAllowed() && $display->status() && ($component['type'] ?? NULL) === 'models_3d_viewer'
        && $field->getSetting('description_field')
        && trim((string) $field->first()->get('description')->getValue()) !== '') {
        $payload = [
          'uuid' => $media->uuid(),
          'language' => $media->language()->getId(),
          'format' => $model['format'],
          'bytes' => $model['file']->getSize(),
        ];
      }
    }

    $response = new CacheableJsonResponse(
      $payload ?: ['error' => 'model_unavailable'],
      $payload ? 200 : 404,
      ['Cache-Control' => 'private, no-store'],
    );
    $response->addCacheableDependency($cache);
    return $response;
  }

}
