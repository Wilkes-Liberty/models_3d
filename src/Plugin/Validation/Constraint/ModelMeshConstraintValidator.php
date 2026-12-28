<?php

declare(strict_types=1);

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
      $this->reject($constraint->message);
      return;
    }
    $format = strtolower(pathinfo($value->getFilename(), PATHINFO_EXTENSION));
    try {
      Mesh::inspect($handle, $format);
    }
    catch (MissingResourceException) {
      $this->reject($constraint->missingMessage);
    }
    catch (ModelInspectionException $exception) {
      $this->reject(match ($exception->reason) {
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
      $this->reject($constraint->message);
    }
    finally {
      fclose($handle);
    }
  }

  /**
   * Records a correction on the file URI so form mapping can name the field.
   */
  private function reject(string $message): void {
    $this->context->buildViolation($message)
      ->atPath('uri')
      ->addViolation();
  }

}
