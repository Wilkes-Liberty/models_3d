<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d_scene\Kernel;

/**
 * Exercises the scoped package contract without an external scan service.
 */
final class ScenePackagePolicy {

  /**
   * Optional approved package digest.
   */
  public ?string $approved = NULL;

  /**
   * Scanned files in each operation.
   */
  public array $operations = [];

  /**
   * Optional digest of a member to refuse.
   */
  public ?string $reject = NULL;

  /**
   * Creates a test policy.
   */
  public function __construct(public string $mode) {}

  /**
   * Restricts this policy to scene imports.
   */
  public function status(string $scope): array {
    return ['mode' => $this->mode, 'ready' => $scope === 'models_3d_scene'];
  }

  /**
   * Records the archive and every member offered for inspection.
   */
  public function inspect(string $scope, callable $inspect): array {
    if ($scope !== 'models_3d_scene') {
      throw new \RuntimeException('Incorrect scope.');
    }
    $index = count($this->operations);
    $this->operations[$index] = [];
    return $inspect(function (string $path) use ($index): void {
      $digest = hash_file('sha256', $path);
      if (!$this->operations[$index] && $this->mode === 'approved' && $this->approved !== $digest) {
        throw new \RuntimeException('Unknown ZIP.');
      }
      if ($digest === $this->reject) {
        throw new \RuntimeException('Refused member.');
      }
      $this->operations[$index][] = $digest;
    });
  }

}
