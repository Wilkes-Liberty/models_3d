<?php

namespace Drupal\models_3d\Plugin\Validation\Constraint;

use Drupal\file\FileInterface;
use Drupal\models_3d\Mesh;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Inspects a managed upload before Drupal stores it.
 */
final class ModelMeshConstraintValidator extends ConstraintValidator {

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    if (!$constraint instanceof ModelMeshConstraint) {
      throw new UnexpectedTypeException($constraint, ModelMeshConstraint::class);
    }
    if (!$value instanceof FileInterface) {
      throw new UnexpectedTypeException($value, FileInterface::class);
    }
    $handle = fopen($value->getFileUri(), 'rb');
    if (!$handle) {
      $this->context->addViolation($constraint->message);
      return;
    }
    try {
      Mesh::inspect($handle, strtolower(pathinfo($value->getFilename(), PATHINFO_EXTENSION)));
    }
    catch (\UnexpectedValueException) {
      $this->context->addViolation($constraint->message);
    }
    finally {
      fclose($handle);
    }
  }

}
