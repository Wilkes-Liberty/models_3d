<?php

declare(strict_types=1);

namespace Drupal\models_3d_scene;

/**
 * Reports the declared entry count without opening the oversized directory.
 */
final class EntryLimitException extends \RuntimeException {

  public function __construct(public readonly int $entries, public readonly int $limit) {
    parent::__construct("The ZIP lists $entries entries. The limit is $limit, including folders.");
  }

}
