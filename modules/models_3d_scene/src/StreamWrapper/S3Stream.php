<?php

declare(strict_types=1);

namespace Drupal\models_3d_scene\StreamWrapper;

use Drupal\Core\StreamWrapper\LocalReadOnlyStream;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\models_3d_scene\S3Storage;

/**
 * Exposes file metadata and managed cleanup without exposing archive bytes.
 *
 * Only the scene service can obtain a local copy for inspection or delivery.
 * Generic file APIs must never receive a signed object URL or a cache path.
 */
final class S3Stream extends LocalReadOnlyStream {

  use StringTranslationTrait;

  public const PREFIX = 'models3ds3://';

  /**
   * {@inheritdoc}
   */
  public static function getType(): int {
    return StreamWrapperInterface::HIDDEN;
  }

  /**
   * {@inheritdoc}
   */
  public function getName(): TranslatableMarkup {
    return $this->t('Private S3 scene packages');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('Private S3 storage for reviewed 3D scenes.');
  }

  /**
   * {@inheritdoc}
   */
  public function getExternalUrl(): string {
    return (new SceneStream())->getExternalUrl();
  }

  /**
   * {@inheritdoc}
   */
  public function getDirectoryPath(): string {
    return '';
  }

  /**
   * {@inheritdoc}
   */
  protected function getLocalPath($uri = NULL): bool {
    return FALSE;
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
   *
   * File saves and cleanup only need the size and mode of a registered file.
   */
  // phpcs:ignore Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps -- PHP stream wrapper callback.
  public function url_stat($uri, $flags): array|false {
    $record = S3Storage::record($uri);
    return $record ? ['mode' => 0100400, 'size' => $record['size']] : FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function unlink($uri): bool {
    return S3Storage::remove($uri);
  }

}
