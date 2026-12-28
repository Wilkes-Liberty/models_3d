<?php

declare(strict_types=1);

namespace Drupal\models_3d;

/**
 * Names a closed set of inspection failures without echoing file contents.
 */
final class ModelInspectionException extends \UnexpectedValueException {

  public const INVALID = 'invalid';
  public const EMPTY = 'empty';
  public const TOO_LARGE = 'too_large';
  public const LINE = 'line';
  public const INDEX = 'index';
  public const GEOMETRY = 'geometry';
  public const FORMAT = 'format';
  public const MALFORMED = 'malformed';
  public const UNSUPPORTED = 'unsupported';
  public const EXTERNAL = 'external';

  /**
   * Constructs an exception whose public text is independent of the input.
   */
  public function __construct(public readonly string $reason) {
    parent::__construct(match ($reason) {
      self::MALFORMED => 'Invalid or incomplete glTF model.',
      self::UNSUPPORTED => 'Unsupported glTF variant.',
      self::EXTERNAL => 'External model resources are not allowed.',
      default => 'Invalid or incomplete mesh.',
    });
  }

}
