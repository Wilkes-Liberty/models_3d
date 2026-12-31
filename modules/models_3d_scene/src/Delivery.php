<?php

declare(strict_types=1);

namespace Drupal\models_3d_scene;

use Drupal\Core\Url;
use Drupal\Core\Controller\ControllerBase;
use Drupal\media\MediaInterface;
use Drupal\models_3d\ModelMedia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Delivers only verified geometry through access-checked, non-cacheable URLs.
 */
final class Delivery extends ControllerBase {

  /**
   * Looks up a preview scoped to an editor and the current access grant.
   */
  public static function review(string $token, bool $refresh = FALSE): array {
    $record = \Drupal::service('tempstore.private')->get('models_3d_scene')->get($token);
    if (!$record || time() > $record['expires'] || !\Drupal::currentUser()->hasPermission('assemble 3d scenes')) {
      throw new NotFoundHttpException();
    }
    if (isset($record['mid'])) {
      /** @var \Drupal\Core\Entity\ContentEntityStorageInterface $storage */
      $storage = \Drupal::entityTypeManager()->getStorage('media');
      if ($refresh) {
        $storage->resetCache([$record['mid']]);
      }
      $revision = $storage->getLatestRevisionId($record['mid']);
      $media = $revision ? $storage->loadRevision($revision) : NULL;
      if (!$media instanceof MediaInterface || !$media->access('update') || !$media->get(Packages::FIELD)->access('edit')
        || !$media->get(Packages::FIELD)->access('view') || $media->getRevisionId() != $record['revision']) {
        throw new NotFoundHttpException();
      }
    }
    else {
      $manager = \Drupal::entityTypeManager();
      $media = $manager->getStorage('media')->create(['bundle' => 'model_scene']);
      if (!$manager->getAccessControlHandler('media')->createAccess('model_scene')
        || !$media->get(Packages::FIELD)->access('view') || !$media->get(Packages::FIELD)->access('edit')) {
        throw new NotFoundHttpException();
      }
    }
    return $record;
  }

  /**
   * Returns a part for a private, expiring preview.
   */
  public function preview(string $token, string $part): Response {
    return self::deliver(self::review($token), $part);
  }

  /**
   * Rechecks default revision publication and file and field access.
   */
  public function published(MediaInterface $media, string $digest, string $part): Response {
    if (!ModelMedia::inspect($media, $this->currentUser(), ['zip'])['access']->isAllowed()
      || !($record = Packages::record($media)) || !hash_equals(self::version($record), $digest)
      || (in_array($part, ['export', 'original'], TRUE) && (!$this->currentUser()->hasPermission('export 3d scenes') || !ScenePolicy::allowsExport()))
      || ($part === 'original' && (!isset($record['original']) || !$media->access('update')
        || !$this->currentUser()->hasPermission('download original 3d sources')))) {
      throw new NotFoundHttpException();
    }
    return self::deliver($record, $part);
  }

  /**
   * Invalidate old links when settings change on a byte-identical ZIP.
   */
  public static function version(array $record): string {
    return isset($record['original']) ? hash('sha256', $record['digest'] . ':' . $record['fid']) : $record['digest'];
  }

  /**
   * Reads a known entry by server-side ordinal. Never extracts file paths.
   */
  private static function deliver(array $record, string $part): Response {
    try {
      $path = Packages::verify($record);
      $name = 'scene.zip';
      if ($part === 'export' && isset($record['original'])) {
        $bytes = Packages::export($path, $record);
        $hash = NULL;
      }
      elseif ($part === 'export' || $part === 'original') {
        if ($part === 'original') {
          $name = 'original.zip';
        }
        $bytes = file_get_contents($path);
        $hash = $record['digest'];
      }
      else {
        $entry = array_keys($record['files'])[(int) $part] ?? NULL;
        $zip = new \ZipArchive();
        if (!$entry || $zip->open($path, \ZipArchive::RDONLY) !== TRUE) {
          throw new NotFoundHttpException();
        }
        $bytes = $zip->getFromName(($record['original']['prefix'] ?? '') . $entry, 100663297);
        $hash = $record['files'][$entry];
        $name = 'part-' . $part . '.' . strtolower(pathinfo($entry, PATHINFO_EXTENSION));
        $zip->close();
      }
      if (!is_string($bytes) || ($hash !== NULL && !hash_equals($hash, hash('sha256', $bytes)))) {
        throw new NotFoundHttpException();
      }
      return new Response($bytes, 200, [
        'Content-Type' => 'application/octet-stream',
        'Content-Disposition' => 'attachment; filename="' . $name . '"',
        'Cache-Control' => 'private, no-store, max-age=0',
        'X-Content-Type-Options' => 'nosniff',
        'Content-Security-Policy' => "default-src 'none'; sandbox",
      ]);
    }
    catch (\Throwable) {
      throw new NotFoundHttpException();
    }
  }

  /**
   * Builds the isolated preview or the live scene with optional controls.
   */
  public static function viewer(MediaInterface $media, array $record, ?string $token = NULL): array {
    $edit = $token !== NULL;
    $route = $edit ? 'models_3d_scene.preview' : 'models_3d_scene.part';
    $params = $edit ? ['token' => $token] : ['media' => $media->id(), 'digest' => self::version($record)];
    $urls = [];
    foreach (array_keys($record['files']) as $index => $name) {
      $urls[$name] = Url::fromRoute($route, $params + ['part' => $index])->toString();
    }
    $profiles = Packages::profiles();
    $manifest = $record['manifest'];
    $options = [];
    $descriptions = [];
    $libraries = ['models_3d_scene/scene'];
    foreach ($profiles as $id => $profile) {
      if (!isset($profile['prepare']) || $profile['prepare'](array_replace($manifest, ['profile' => 'standard']), $record['files'])['profile'] === $id) {
        $options[$id] = (string) $profile['label'];
        if (isset($profile['library']) && ($edit || $manifest['profile'] === $id)) {
          $libraries[] = $profile['library'];
          $descriptions[$id] = (string) ($profile['description'] ?? '');
        }
      }
    }
    if (!isset($options[$manifest['profile']])) {
      $manifest['profile'] = 'standard';
    }
    $build = ['#cache' => ['max-age' => 0]];
    $build['scene'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['models-3d-scene'],
        'data-scene' => json_encode([
          'edit' => $edit,
          'manifest' => $manifest,
          'vendor' => base_path() . models_3d_library_path(),
          'urls' => $urls,
          'profiles' => $options,
          'descriptions' => $descriptions,
          'review' => $edit && isset($record['review']) ? [
            'empty' => count($record['review']['empty']),
            'materials' => count($record['review']['missing_materials']),
            'textures' => count($record['review']['missing_textures']),
          ] : NULL,
        ], JSON_THROW_ON_ERROR),
      ],
      '#attached' => ['library' => $libraries],
    ];
    if ($edit) {
      foreach (array_keys($options) as $id) {
        if (!isset($profiles[$id]['preview'])) {
          continue;
        }
        $viewer = $profiles[$id]['preview'](array_replace($manifest, ['profile' => $id]), $urls, $record['files']);
        if ($viewer) {
          // Keep controls inert and out of the Media form until requested.
          $build['scene']['previews'][$id] = [
            '#type' => 'inline_template',
            '#template' => '<template data-profile="{{ id }}">{{ viewer }}</template>',
            '#context' => ['id' => $id, 'viewer' => $viewer],
          ];
        }
      }
    }
    else {
      $profile = $profiles[$manifest['profile']];
      if (isset($profile['build'])) {
        $build['interaction'] = $profile['build']($manifest, $urls, $record['files']);
        $build['interaction']['#weight'] = -1;
      }
      if (\Drupal::currentUser()->hasPermission('export 3d scenes') && ScenePolicy::allowsExport()) {
        if (isset($record['original']) && $media->access('update')
          && \Drupal::currentUser()->hasPermission('download original 3d sources')) {
          $build['original'] = [
            '#type' => 'link',
            '#title' => t('Download unchanged original (.zip)'),
            '#url' => Url::fromRoute($route, $params + ['part' => 'original']),
            '#suffix' => ' ',
          ];
        }
        $build['export'] = [
          '#type' => 'link',
          '#title' => isset($record['original']) ? t('Export geometry and scene settings (.zip)') : t('Export scene (.zip)'),
          '#url' => Url::fromRoute($route, $params + ['part' => 'export']),
        ];
      }
    }
    return $build;
  }

}
