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
   * Default correction for an unsupported or incomplete model.
   */
  public string $message = 'Upload a complete STL, a triangular OBJ or a self-contained GLB or glTF 2.0 model. Check for missing, invalid or collapsed triangles.';

  /**
   * Correction when the uploaded file has no bytes.
   */
  public string $emptyMessage = 'The uploaded file is empty. Export a complete STL, OBJ, GLB or glTF model and try again.';

  /**
   * Correction when the file exceeds the inspector limit.
   */
  public string $tooLargeMessage = 'The model is larger than 128 MiB. Export a smaller file.';

  /**
   * Correction for an oversized binary container or its JSON chunk.
   */
  public string $glbSizeMessage = 'The GLB file exceeds a size limit. Export a file of at most 32 MiB with a JSON section of at most 16 MiB.';

  /**
   * Correction for an oversized standalone glTF document.
   */
  public string $gltfSizeMessage = 'The glTF file is larger than 16 MiB. Export a smaller file.';

  /**
   * Correction when a text record exceeds the line limit.
   */
  public string $lineMessage = 'A line in the model is longer than 4096 bytes. Export shorter records and try again.';

  /**
   * Correction when a face index is out of range.
   */
  public string $indexMessage = 'A face refers to a missing vertex. Export triangular faces that use only vertices listed in this file.';

  /**
   * Correction when a triangle is collapsed or nonfinite.
   */
  public string $geometryMessage = 'A triangle has no area or uses nonfinite coordinates. Export valid triangles and try again.';

  /**
   * Correction when the extension or primitive set is not accepted.
   */
  public string $formatMessage = 'Use binary or ASCII STL, a triangular OBJ without materials, or a self-contained GLB or glTF 2.0 file.';

  /**
   * Correction when the glTF container cannot be parsed.
   */
  public string $malformedMessage = 'The GLB or glTF file is truncated or not valid glTF 2.0. Export a complete file and try again.';

  /**
   * Correction when the glTF variant uses features the viewer rejects.
   */
  public string $unsupportedMessage = 'This glTF variant is not supported. Export triangle primitives without compression, sparse accessors or extensions.';

  /**
   * Correction when the model names an external resource.
   */
  public string $externalMessage = 'The model refers to an external file or URL. Embed buffers and textures, or import a staged glTF package, then try again.';

  /**
   * Correction when a staged package omits a named local resource.
   */
  public string $missingMessage = 'A referenced buffer or texture is missing from the staged files. Add the local resource and import the package again.';

}
