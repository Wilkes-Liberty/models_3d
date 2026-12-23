<?php

namespace Drupal\models_3d\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Requires complete, self-contained geometry.
 */
#[Constraint(
  id: 'ModelMesh',
  label: new TranslatableMarkup('3D model geometry'),
  type: 'file',
)]
final class ModelMeshConstraint extends SymfonyConstraint {

  /**
   * Message shown for an unsupported model.
   */
  public string $message = 'Upload a complete STL or a triangular OBJ with only vertices and faces. Check for missing, invalid or collapsed triangles.';

}
