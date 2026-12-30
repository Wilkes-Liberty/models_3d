<?php

declare(strict_types=1);

namespace Drupal\models_3d_scene\StreamWrapper;

use Drupal\Core\Site\Settings;
use Drupal\Core\StreamWrapper\LocalReadOnlyStream;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * Provides a dedicated private mount for immutable scene packages.
 *
 * Only the package importer writes files, using canonical local paths. Drupal
 * can read a registered package and remove it during normal file cleanup.
 */
final class SceneStream extends LocalReadOnlyStream {

  use StringTranslationTrait;

  public const PREFIX = 'models3d://';

  /**
   * An invalid explicit setting must never select a different destination.
   */
  public static function configured(): bool {
    return array_key_exists('models_3d_scene_path', Settings::getAll());
  }

  /**
   * Requires a pre-existing mount separate from web and normal file storage.
   */
  public static function directory(): ?string {
    $path = Settings::get('models_3d_scene_path');
    if (!is_string($path) || $path === '' || str_contains($path, "\0")
      || dirname($path) === $path || realpath($path) !== $path
      || !is_dir($path) || !is_readable($path)) {
      return NULL;
    }
    $root = realpath(DRUPAL_ROOT);
    if (!$root) {
      return NULL;
    }
    $roots = [$root, \Drupal::service('file_system')->realpath('public://')];
    $private = Settings::get('file_private_path');
    if (is_string($private) && $private !== '' && !str_contains($private, '://')) {
      $roots[] = realpath($private);
    }
    foreach (array_filter($roots) as $other) {
      if (str_starts_with($path . '/', $other . '/') || str_starts_with($other . '/', $path . '/')) {
        return NULL;
      }
    }
    return $path;
  }

  /**
   * {@inheritdoc}
   */
  public static function getType(): int {
    return StreamWrapperInterface::LOCAL_HIDDEN;
  }

  /**
   * {@inheritdoc}
   */
  public function getName(): TranslatableMarkup {
    return $this->t('3D scene packages');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('Private local storage for reviewed 3D scenes.');
  }

  /**
   * {@inheritdoc}
   */
  public function getDirectoryPath(): string {
    return self::directory() ?? '';
  }

  /**
   * {@inheritdoc}
   *
   * File listings and serializers need a valid URI. Never link to the ZIP.
   */
  public function getExternalUrl(): string {
    // The existing download hook denies this fixed, non-file target.
    return Url::fromRoute('system.private_file_download', [
      'filepath' => 'models-3d-scenes/unavailable',
    ], ['absolute' => TRUE, 'path_processing' => FALSE])->toString();
  }

  /**
   * {@inheritdoc}
   *
   * Reject aliases, subdirectories, symlinks and arbitrary local filenames.
   */
  protected function getLocalPath($uri = NULL): string|false {
    $uri ??= $this->uri;
    if (!preg_match('~^models3d://[a-f0-9]{48}\.zip$~D', $uri)
      || !($root = self::directory())) {
      return FALSE;
    }
    $path = $root . '/' . basename($uri);
    return is_file($path) && !is_link($path) && realpath($path) === $path ? $path : FALSE;
  }

  /**
   * {@inheritdoc}
   */
  // phpcs:ignore Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps -- PHP stream wrapper callback.
  public function dir_opendir($uri, $options): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function unlink($uri): bool {
    $path = $this->getLocalPath($uri);
    return $path !== FALSE && unlink($path);
  }

}
