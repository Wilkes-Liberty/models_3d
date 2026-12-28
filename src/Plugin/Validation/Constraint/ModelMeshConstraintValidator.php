<?php

namespace Drupal\models_3d\Plugin\Validation\Constraint;

use Drupal\file\FileInterface;
use Drupal\models_3d\Mesh;
use Drupal\models_3d\MissingResourceException;
use Drupal\models_3d\ModelInspectionException;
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
    $format = strtolower(pathinfo($value->getFilename(), PATHINFO_EXTENSION));
    try {
      Mesh::inspect($handle, $format);
    }
    catch (MissingResourceException) {
      $this->context->addViolation($constraint->missingMessage);
    }
    catch (ModelInspectionException $exception) {
      $this->context->addViolation(match ($exception->reason) {
        ModelInspectionException::EMPTY => $constraint->emptyMessage,
        ModelInspectionException::TOO_LARGE => match ($format) {
          'glb' => $constraint->glbSizeMessage,
          'gltf' => $constraint->gltfSizeMessage,
          default => $constraint->tooLargeMessage,
        },
        ModelInspectionException::LINE => $constraint->lineMessage,
        ModelInspectionException::INDEX => $constraint->indexMessage,
        ModelInspectionException::GEOMETRY => $constraint->geometryMessage,
        ModelInspectionException::FORMAT => $constraint->formatMessage,
        ModelInspectionException::MALFORMED => $constraint->malformedMessage,
        ModelInspectionException::UNSUPPORTED => $constraint->unsupportedMessage,
        ModelInspectionException::EXTERNAL => $constraint->externalMessage,
        default => $constraint->message,
      });
    }
    catch (\UnexpectedValueException) {
      $this->context->addViolation($constraint->message);
    }
    finally {
      fclose($handle);
    }
  }

}
