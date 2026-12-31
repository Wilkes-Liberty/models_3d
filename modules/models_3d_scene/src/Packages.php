<?php

declare(strict_types=1);

namespace Drupal\models_3d_scene;

use Drupal\Core\File\FileSystemInterface;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\media\Entity\Media;
use Drupal\media\MediaInterface;
use Drupal\models_3d\ModelMedia;
use Drupal\models_3d_scene\StreamWrapper\S3Stream;
use Drupal\models_3d_scene\StreamWrapper\SceneStream;

/**
 * Binds each inspected package to its Media item and exact file content.
 */
final class Packages {

  public const FIELD = 'field_scene_package';
  public const DIRECTORY = 'private://models-3d-scenes';

  /**
   * Reads the pre-save entity on both supported generations of Drupal.
   */
  public static function original(object $media): ?MediaInterface {
    return method_exists($media, 'getOriginal') ? $media->getOriginal() : ($media->original ?? NULL);
  }

  /**
   * Only installed modules can supply interaction code.
   */
  public static function profiles(): array {
    return ['standard' => ['label' => t('Interactive scene')]]
      + \Drupal::moduleHandler()->invokeAll('models_3d_scene_profiles');
  }

  /**
   * Covers both current and historical package URIs regardless of settings.
   */
  public static function protectedUri(string $uri): bool {
    return str_starts_with($uri, self::DIRECTORY . '/')
      || str_starts_with($uri, SceneStream::PREFIX)
      || str_starts_with($uri, S3Stream::PREFIX);
  }

  /**
   * Provides a bounded, private destination outside the document root.
   */
  private static function path(): string {
    if (S3Storage::configured()) {
      return S3Storage::stage();
    }
    if (SceneStream::configured()) {
      $path = SceneStream::directory();
      if (!$path || !is_writable($path)) {
        throw new \RuntimeException('Ask an administrator to check the dedicated 3D scene storage directory.');
      }
      return $path . '/' . bin2hex(random_bytes(24)) . '.zip';
    }
    $fs = \Drupal::service('file_system');
    $directory = self::DIRECTORY;
    if (!$fs->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY)
      || !($path = $fs->realpath($directory)) || realpath($path) !== $path
      || str_starts_with($path . '/', realpath(DRUPAL_ROOT) . '/')) {
      throw new \RuntimeException('Configure local private file storage outside the web root.');
    }
    return $path . '/' . bin2hex(random_bytes(24)) . '.zip';
  }

  /**
   * Resolves an approved snapshot without trusting the client file name.
   */
  public static function local(FileInterface $file): string {
    $uri = $file->getFileUri();
    if (str_starts_with($uri, S3Stream::PREFIX)) {
      return S3Storage::local($uri);
    }
    if (!preg_match('~^(?:private://models-3d-scenes/|models3d://)[a-f0-9]{48}\.zip$~D', $uri)) {
      throw new \RuntimeException('The scene package is unavailable.');
    }
    $fs = \Drupal::service('file_system');
    $root = str_starts_with($uri, SceneStream::PREFIX) ? SceneStream::directory() : $fs->realpath(self::DIRECTORY);
    $path = $fs->realpath($uri);
    if (!$root || !$path || $path !== $root . '/' . basename($uri) || !is_file($path)
      || is_link($path) || realpath($path) !== $path || str_starts_with($path, realpath(DRUPAL_ROOT) . '/')) {
      throw new \RuntimeException('The scene package is unavailable.');
    }
    return $path;
  }

  /**
   * Requires a fresh verdict on every archive and every member.
   */
  public static function scan(string $path): void {
    $file = File::create(['uri' => $path, 'filesize' => filesize($path)]);
    if (\Drupal::service('upload_guard.policy')->inspect($file) !== NULL) {
      throw new \RuntimeException('The file did not pass inspection. Check the file and scanner status, then try again.');
    }
  }

  /**
   * Gets only published, downloadable, local public surfaces for snapshotting.
   */
  private static function sources(array $ids): array {
    $sources = [];
    if (count($ids) > 95) {
      throw new \RuntimeException('Select up to 95 models.');
    }
    foreach ($ids as $id) {
      $media = Media::load($id);
      if ($media) {
        $media = \Drupal::service('entity.repository')->getTranslationFromContext($media);
      }
      if (!$media || !$media->get('name')->access('view')) {
        throw new \RuntimeException('Choose a model you can view.');
      }
      $item = ModelMedia::inspect($media, \Drupal::currentUser(), ['obj', 'stl']);
      $file = $item['file'] ?? NULL;
      if (!$file || !str_starts_with($file->getFileUri(), 'public://')
        || !($path = \Drupal::service('file_system')->realpath($file->getFileUri()))
        || !is_file($path) || is_link($path)) {
        throw new \RuntimeException('Select published OBJ or STL models in public local storage.');
      }
      $sources['part-' . (count($sources) + 1) . '.' . $item['format']] = $path;
    }
    return $sources;
  }

  /**
   * Keeps previews temporary and unavailable through normal file downloads.
   */
  public static function preview(?string $upload, array $ids, MediaInterface $media): array {
    ScenePolicy::authorize((bool) $upload && !$ids);
    if ($upload && $ids) {
      throw new \RuntimeException('Choose one ZIP or existing models, not both.');
    }
    $path = self::path();
    try {
      $profiles = self::profiles();
      if ($upload) {
        if (filesize($upload) > 67108864 || !copy($upload, $path) || !chmod($path, 0600)) {
          throw new \RuntimeException('Choose a ZIP of at most 64 MiB.');
        }
      }
      else {
        $sources = self::sources($ids);
        $initial = Manifest::initial(array_map(static fn($p) => hash_file('sha256', $p), $sources), $profiles);
        foreach ($ids as $index => $id) {
          $initial['parts'][$index]['label'] = mb_substr(\Drupal::service('entity.repository')->getTranslationFromContext(Media::load($id))->label(), 0, 80);
        }
        SceneArchive::pack($path, $sources, $initial);
      }
      $record = ScenePolicy::inspect($path, (bool) $upload, NULL, $profiles);
      if ($upload) {
        $record['original'] ??= $record['inventory'];
      }
      unset($record['inventory']);
      $record['manifest'] ??= Manifest::initial($record['files'], $profiles);
      if (isset($record['manifest']['alternative'])) {
        $text = $record['manifest']['alternative'];
        if (!is_string($text) || mb_strlen($text) > 4000 || str_contains($text, "\0")) {
          throw new \RuntimeException('Use a text alternative of up to 4,000 characters.');
        }
        $record['alternative'] = $text;
        unset($record['manifest']['alternative']);
      }
      $profile = $record['manifest']['profile'] ?? NULL;
      if (is_string($profile) && !isset($profiles[$profile])) {
        $record['confirm_fallback'] = TRUE;
        $record['manifest']['profile'] = 'standard';
      }
      Manifest::validate($record['manifest'], $record['files'], $profiles);
      $record['sources'] = $ids;
      $result = self::register($path, $media, $record);
      $path = NULL;
      return $result;
    }
    finally {
      if (isset($path) && is_file($path)) {
        unlink($path);
      }
    }
  }

  /**
   * Registers verified bytes with Drupal's temporary file lifecycle.
   */
  private static function register(string $path, MediaInterface $media, array $record): array {
    $remote = S3Storage::configured();
    $prefix = $remote ? S3Stream::PREFIX : (SceneStream::configured() ? SceneStream::PREFIX : self::DIRECTORY . '/');
    $uri = $prefix . basename($path);
    if (!$remote && \Drupal::service('file_system')->realpath($uri) !== $path) {
      throw new \RuntimeException('The scene storage location changed. Preview the package again.');
    }
    $file = File::create([
      'uri' => $uri,
      'filename' => basename($path),
      'filemime' => 'application/zip',
      'filesize' => filesize($path),
      'uid' => \Drupal::currentUser()->id(),
      'status' => 0,
    ]);
    if ($remote) {
      S3Storage::store($uri, $path, $record['digest']);
    }
    try {
      $file->save();
    }
    catch (\Throwable $error) {
      if ($remote) {
        S3Storage::remove($uri);
      }
      throw $error;
    }
    finally {
      if ($remote && is_file($path)) {
        unlink($path);
      }
    }
    $record['fid'] = $file->id();
    $record['uuid'] = $media->uuid();
    return $record;
  }

  /**
   * Rejects a changed source or revoked access, including between form steps.
   */
  public static function verify(array $record): string {
    $file = File::load($record['fid']);
    if (!$file || !$file->access('download')) {
      throw new \RuntimeException('The preview expired or access changed. Preview the package again.');
    }
    $path = self::local($file);
    if (filesize($path) > 67108864 || !hash_equals($record['digest'], hash_file('sha256', $path))) {
      throw new \RuntimeException('The package changed. Preview it again.');
    }
    if (!empty($record['sources'])) {
      foreach (self::sources($record['sources']) as $name => $original) {
        if (!hash_equals($record['files'][$name], hash_file('sha256', $original))) {
          throw new \RuntimeException('A selected model changed. Preview the selection again.');
        }
      }
    }
    return $path;
  }

  /**
   * Writes a new immutable version without changing any previous revision.
   */
  public static function commit(MediaInterface $media, array $record, array $manifest, string $description): FileInterface {
    ScenePolicy::authorize(isset($record['original']) && empty($record['sources']));
    Manifest::validate($manifest, $record['files'], self::profiles());
    $path = self::verify($record);
    if ($record['uuid'] !== $media->uuid()) {
      throw new \RuntimeException('Reopen this scene and try again.');
    }
    $parts = [];
    foreach ($record['files'] as $name => $hash) {
      $parts[$name] = [$path, $name];
    }
    $target = self::path();
    try {
      if (isset($record['original'])) {
        if (!copy($path, $target) || !chmod($target, 0600)) {
          throw new \RuntimeException('Cannot preserve the original package.');
        }
        $verified = ScenePolicy::inspect($target, TRUE, $record['digest'], self::profiles());
        $verified['original'] ??= $verified['inventory'];
        if ($verified['original'] !== $record['original'] || $verified['files'] !== $record['files']) {
          throw new \RuntimeException('The source inventory changed. Review the original again.');
        }
        $verified['manifest'] = $manifest;
      }
      else {
        ScenePolicy::inspect($path, FALSE, $record['digest']);
        $manifest['alternative'] = $description;
        SceneArchive::pack($target, $parts, $manifest);
        $verified = ScenePolicy::inspect($target, FALSE);
        if ($record['files'] !== $verified['files'] || $manifest != $verified['manifest']) {
          throw new \RuntimeException('The parts changed. Preview the package again.');
        }
      }
      $verified['alternative'] = $description;
      unset($verified['manifest']['alternative'], $verified['inventory']);
      $verified = self::register($target, $media, $verified);
      $target = NULL;
      $file = File::load($verified['fid']);
      \Drupal::keyValue('models_3d_scene')->set($file->uuid(), $verified);
      return $file;
    }
    finally {
      if (isset($target) && is_file($target)) {
        unlink($target);
      }
    }
  }

  /**
   * Builds a portable scene from approved geometry without copying other files.
   */
  public static function export(string $path, array $record): string {
    if (!ScenePolicy::allowsExport() || !\Drupal::currentUser()->hasPermission('export 3d scenes')) {
      throw new \RuntimeException('Scene export is unavailable.');
    }
    $source = new \ZipArchive();
    $zip = new \ZipArchive();
    $target = self::path();
    try {
      if ($source->open($path, \ZipArchive::RDONLY) !== TRUE
        || $zip->open($target, \ZipArchive::CREATE | \ZipArchive::EXCL) !== TRUE) {
        throw new \RuntimeException('The original or export location is unavailable.');
      }
      $remaining = 100663296;
      foreach ($record['files'] as $file => $hash) {
        $content = $source->getFromName($record['original']['prefix'] . $file, $remaining + 1);
        if (!is_string($content) || strlen($content) > $remaining || !hash_equals($hash, hash('sha256', $content))
          || !$zip->addFromString($file, $content)) {
          throw new \RuntimeException('A part could not be verified for export.');
        }
        $remaining -= strlen($content);
      }
      $manifest = $record['manifest'] + ['alternative' => $record['alternative']];
      $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
      if (strlen($json) > min(1048576, $remaining) || !$zip->addFromString('scene.json', $json)
        || !$zip->close() || !chmod($target, 0600) || filesize($target) > 67108864) {
        throw new \RuntimeException('Unable to create a portable scene within the package limits.');
      }
      $verified = ScenePolicy::inspect($target, FALSE);
      $bytes = file_get_contents($target);
      if ($bytes === FALSE || !hash_equals($verified['digest'], hash('sha256', $bytes))) {
        throw new \RuntimeException('The export changed. Try again.');
      }
      return $bytes;
    }
    finally {
      unset($source, $zip);
      if (is_file($target)) {
        unlink($target);
      }
    }
  }

  /**
   * Associates a scene with a particular file, never a caller's field value.
   */
  public static function record(MediaInterface $media): ?array {
    if ($media->bundle() !== 'model_scene' || !$media->hasField(self::FIELD)) {
      return NULL;
    }
    /** @var \Drupal\file\FileInterface|null $file */
    $file = $media->get(self::FIELD)->entity;
    $record = $file ? \Drupal::keyValue('models_3d_scene')->get($file->uuid()) : NULL;
    return $record && $record['uuid'] === $media->uuid() && $record['fid'] == $file->id() ? $record : NULL;
  }

}
