<?php

declare(strict_types=1);

namespace Drupal\models_3d;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;

/**
 * Resolves the accessible source of a published model.
 */
final class ModelMedia {

  /**
   * Formats the standalone viewer supports.
   */
  public const FORMATS = ['stl', 'obj', 'glb', 'gltf'];

  /**
   * Loads the model's default revision in the current content language.
   */
  public static function load(EntityRepositoryInterface $repository, string $uuid): ?MediaInterface {
    $media = $uuid !== '' ? $repository->loadEntityByUuid('media', $uuid) : NULL;
    return $media ? $repository->getTranslationFromContext($media) : NULL;
  }

  /**
   * Checks publication and access before exposing any model field or file.
   *
   * @return array{access: \Drupal\Core\Access\AccessResultInterface, field?: \Drupal\Core\Field\FieldItemListInterface, file?: \Drupal\file\FileInterface, format?: string}
   *   The cacheable access result and, on success, the accessible model.
   */
  public static function inspect(?MediaInterface $media, AccountInterface $account, array $formats = self::FORMATS): array {
    if (!$media) {
      return ['access' => AccessResult::forbidden()->addCacheTags(['media_list'])];
    }
    $access = AccessResult::allowedIf($media->isPublished())
      ->addCacheableDependency($media)
      ->addCacheTags(['config:media.type.' . $media->bundle()])
      ->addCacheContexts(['languages:language_content'])
      ->andIf($media->access('view', $account, TRUE));
    $name = $media->getSource()->getConfiguration()['source_field'] ?? '';
    if (!$access->isAllowed() || !$name || !$media->hasField($name)) {
      return ['access' => AccessResult::forbidden()->addCacheableDependency($access)];
    }
    $field = $media->get($name);
    $definition = $field->getFieldDefinition();
    $access = $access->andIf($field->access('view', $account, TRUE))
      ->addCacheableDependency($definition);
    if (!$access->isAllowed() || $definition->getType() !== 'file' || count($field) !== 1) {
      return ['access' => AccessResult::forbidden()->addCacheableDependency($access)];
    }
    $file = $field->first()->get('entity')->getValue();
    if (!$file instanceof FileInterface) {
      return ['access' => AccessResult::forbidden()->addCacheableDependency($access)];
    }
    // Even a file extension is derived from a potentially protected field.
    $access = $access
      ->andIf($file->access('download', $account, TRUE))
      ->andIf($file->get('filename')->access('view', $account, TRUE))
      ->addCacheableDependency($file);
    if (!$access->isAllowed()) {
      return ['access' => $access];
    }
    $format = strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION));
    $access = $access->andIf(AccessResult::allowedIf(in_array($format, $formats, TRUE)));
    return $access->isAllowed()
      ? ['access' => $access, 'field' => $field, 'file' => $file, 'format' => $format]
      : ['access' => $access];
  }

}
