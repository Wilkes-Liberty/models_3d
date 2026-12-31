<?php

declare(strict_types=1);

namespace Drupal\models_3d_scene;

use Drupal\Core\Site\Settings;

/**
 * Applies the site's package policy to scene imports and generated archives.
 */
final class ScenePolicy {

  private const SCOPE = 'models_3d_scene';

  /**
   * Keeps the original live scanner on sites without scoped policies.
   */
  public static function status(): array {
    $invalid = ['mode' => 'invalid', 'ready' => FALSE];
    try {
      if (\Drupal::hasService('upload_guard.packages')) {
        $status = \Drupal::service('upload_guard.packages')->status(self::SCOPE);
        if (in_array($status['mode'] ?? NULL, ['live', 'approved', 'on_demand'], TRUE)
          && is_bool($status['ready'] ?? NULL)) {
          return $status;
        }
        return $invalid;
      }
      $container = \Drupal::getContainer();
      $key = $container->hasParameter('upload_guard.settings_key') ? $container->getParameter('upload_guard.settings_key') : 'upload_guard';
      $settings = Settings::get($key, []);
      if (!is_array($settings) || (array_key_exists('package_policies', $settings)
        && (!is_array($settings['package_policies']) || !$settings['package_policies'] || array_key_exists(self::SCOPE, $settings['package_policies'])))) {
        return $invalid;
      }
      return ['mode' => 'live', 'ready' => \Drupal::service('upload_guard.policy')->ready()];
    }
    catch (\Throwable) {
      return $invalid;
    }
  }

  /**
   * Checks the current grant and policy even for a previously opened form.
   */
  public static function authorize(bool $original): void {
    if (!\Drupal::currentUser()->hasPermission('assemble 3d scenes')) {
      throw new \RuntimeException('You need permission to import and assemble 3D scenes.');
    }
    self::check($original);
  }

  /**
   * Prevents direct Media saves from reusing a withdrawn approval.
   */
  public static function validateAttachment(string $path, array $record): void {
    $mode = self::status()['mode'];
    if ($mode === 'invalid') {
      throw new \RuntimeException('Ask an administrator to check the scene policy in Upload Guard.');
    }
    if ($mode === 'approved') {
      self::authorize(isset($record['original']) && empty($record['sources']));
      self::inspect($path, TRUE, $record['digest'], Packages::profiles());
    }
  }

  /**
   * Never let approval for one ZIP authorize a newly generated package.
   */
  private static function check(bool $original): void {
    $status = self::status();
    if (!$status['ready']) {
      throw new \RuntimeException('Ask an administrator to check the 3D scene policy and scanner in Upload Guard before trying again.');
    }
    if (!$original && $status['mode'] === 'approved') {
      throw new \RuntimeException('Use an approved ZIP without changing its contents. This site does not allow assembly or export.');
    }
  }

  /**
   * Rechecks the current policy for old links as well as new viewer controls.
   */
  public static function allowsExport(): bool {
    $status = self::status();
    return $status['ready'] && $status['mode'] !== 'approved';
  }

  /**
   * Keeps archive and member checks inside one scoped inspection.
   */
  public static function inspect(string $path, bool $original, ?string $digest = NULL, array $profiles = []): array {
    self::check($original);
    $inspect = static fn(callable $scan): array => SceneArchive::inspect($path, $scan, $digest, $profiles);
    if (\Drupal::hasService('upload_guard.packages')) {
      return \Drupal::service('upload_guard.packages')->inspect(self::SCOPE, $inspect);
    }
    return $inspect(Packages::scan(...));
  }

}
