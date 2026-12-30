<?php

declare(strict_types=1);

namespace Drupal\models_3d_scene\Install\Requirements;

use Drupal\Core\Extension\InstallRequirementsInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;

/**
 * Checks ZIP support before installation on recent Drupal versions.
 */
final class SceneRequirements implements InstallRequirementsInterface {

  /**
   * {@inheritdoc}
   */
  public static function getRequirements(): array {
    if (class_exists(\ZipArchive::class)) {
      return [];
    }
    return [
      'models_3d_scene_zip' => [
        'title' => t('3D scene import'),
        'description' => t('Enable the PHP ZIP extension to import and export scenes.'),
        'severity' => RequirementSeverity::Error,
      ],
    ];
  }

}
