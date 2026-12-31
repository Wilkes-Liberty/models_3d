<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d_scene\Kernel;

/**
 * An in-memory S3 client for sites that do not install the optional SDK.
 */
final class SceneObjectStore {

  /**
   * Object contents indexed by key.
   *
   * @var array<string, string>
   */
  public array $objects = [];

  /**
   * Simulates loss of write access.
   */
  public bool $readOnly = FALSE;

  /**
   * Simulates a change of object size before download.
   */
  public ?int $size = NULL;

  /**
   * Number of object downloads.
   */
  public int $downloads = 0;

  /**
   * Accepts only immutable, private writes to the configured location.
   */
  public function putObject(array $request): array {
    $key = $request['Key'];
    if ($this->readOnly || $request['Bucket'] !== 'example-scenes'
      || !preg_match('~^library/scenes/[0-9a-f]{48}\.zip$~D', $key)
      || isset($request['ACL']) || isset($this->objects[$key])
      || ($request['IfNoneMatch'] ?? NULL) !== '*') {
      throw new \RuntimeException('Write denied.');
    }
    $data = stream_get_contents($request['Body']);
    if (strlen($data) !== $request['ContentLength']
      || base64_encode(hash('sha256', $data, TRUE)) !== $request['ChecksumSHA256']) {
      throw new \RuntimeException('Invalid upload.');
    }
    $this->objects[$key] = $data;
    return $this->headObject($request);
  }

  /**
   * Reports the size and opaque version of the current object.
   */
  public function headObject(array $request): array {
    $data = $this->objects[$request['Key']] ?? NULL;
    if ($request['Bucket'] !== 'example-scenes' || $data === NULL) {
      throw new \RuntimeException('Object unavailable.');
    }
    return [
      'ContentLength' => $this->size ?? strlen($data),
      'ETag' => '"' . hash('sha256', $data) . '"',
    ];
  }

  /**
   * Reads an object only when its version still matches.
   */
  public function getObject(array $request): array {
    $this->downloads++;
    $metadata = $this->headObject($request);
    if ($request['IfMatch'] !== $metadata['ETag']) {
      throw new \RuntimeException('Version changed.');
    }
    $body = fopen('php://memory', 'w+b');
    fwrite($body, $this->objects[$request['Key']]);
    rewind($body);
    return $metadata + ['Body' => $body];
  }

  /**
   * Simulates a successful delete, even when the object is already absent.
   */
  public function deleteObject(array $request): array {
    unset($this->objects[$request['Key']]);
    return [];
  }

}
