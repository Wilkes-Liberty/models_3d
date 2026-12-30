<?php

declare(strict_types=1);

namespace Drupal\models_3d_scene\Plugin\media\Source;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\media\Attribute\MediaSource;
use Drupal\media\Plugin\media\Source\File;

/**
 * Only the full editor can create packages. The library selects saved scenes.
 */
#[MediaSource(
  id: 'models_3d_scene',
  label: new TranslatableMarkup('3D scene package'),
  description: new TranslatableMarkup('One scanned package with geometry and scene settings.'),
  allowed_field_types: ['file'],
)]
final class Scene extends File {

}
