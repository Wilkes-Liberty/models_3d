<?php

declare(strict_types=1);

namespace Drupal\models_3d_scene;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleUninstallValidatorInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\field\FieldStorageConfigInterface;
use Drupal\models_3d_scene\StreamWrapper\S3Stream;
use Drupal\models_3d_scene\StreamWrapper\SceneStream;

/**
 * Protects saved scenes from losing their Media source and private file access.
 */
final class SceneUninstallValidator implements ModuleUninstallValidatorInterface {

  use StringTranslationTrait;

  /**
   * Constructs the scene uninstall validator.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    TranslationInterface $translation,
  ) {
    $this->setStringTranslation($translation);
  }

  /**
   * {@inheritdoc}
   */
  public function validate($module): array {
    if ($module !== 'models_3d_scene') {
      return [];
    }
    $types = $this->entityTypeManager->getStorage('media_type')
      ->loadByProperties(['source' => 'models_3d_scene']);
    // The module owns the package field storage. Removing it would also
    // remove any fields that site builders added to unrelated Media types.
    $storage = $this->entityTypeManager->getStorage('field_storage_config')
      ->load('media.' . Packages::FIELD);
    if ($storage instanceof FieldStorageConfigInterface && array_diff($storage->getBundles(), array_keys($types))) {
      return [(string) $this->t('Migrate the scene package field on other Media types and remove it from those types before uninstalling 3D Model Scenes')];
    }

    // Include unpublished scenes even if the administrator cannot view them.
    if ($types && $this->entityTypeManager->getStorage('media')->getQuery()
      ->accessCheck(FALSE)
      ->condition('bundle', array_keys($types), 'IN')
      ->range(0, 1)
      ->execute()) {
      return [(string) $this->t('Migrate or delete all 3D scene Media items, including drafts, before uninstalling 3D Model Scenes')];
    }
    // Core cannot clean up a dedicated URI after its wrapper is uninstalled.
    $files = $this->entityTypeManager->getStorage('file')->getQuery();
    $dedicated = $files->orConditionGroup()
      ->condition('uri', SceneStream::PREFIX, 'STARTS_WITH')
      ->condition('uri', S3Stream::PREFIX, 'STARTS_WITH');
    if ($files->accessCheck(FALSE)
      ->condition($dedicated)
      ->range(0, 1)
      ->execute()) {
      return [(string) $this->t('Retire remaining dedicated scene files, including temporary previews, before uninstalling 3D Model Scenes. Run cron after the temporary file retention period.')];
    }
    return [];
  }

}
