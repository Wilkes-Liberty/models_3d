<?php

declare(strict_types=1);

namespace Drupal\models_3d;

/**
 * Identifies an missing relative resource after path validation.
 */
final class MissingResourceException extends \UnexpectedValueException {

  /**
   * Constructs the exception without exposing the staging location.
   */
  public function __construct(public readonly string $member) {
    parent::__construct('Missing local model resource.');
  }

}
