<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d\Unit;

/**
 * Reports an arbitrary size so limit tests do not allocate large buffers.
 */
// phpcs:disable Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps
final class FixtureStreamWrapper {

  /**
   * PHP stream context, unused.
   *
   * @var resource|null
   */
  public $context;

  /**
   * Size advertised to fstat().
   */
  public static int $size = 0;

  /**
   * Readable payload.
   */
  public static string $bytes = '';

  /**
   * Current read offset.
   */
  private int $offset = 0;

  /**
   * {@inheritdoc}
   */
  public function stream_open($path, $mode, $options, &$opened_path): bool {
    $this->offset = 0;
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function stream_read($count): string {
    $chunk = substr(self::$bytes, $this->offset, $count);
    $this->offset += strlen($chunk);
    return $chunk;
  }

  /**
   * {@inheritdoc}
   */
  public function stream_eof(): bool {
    return $this->offset >= strlen(self::$bytes);
  }

  /**
   * {@inheritdoc}
   */
  public function stream_stat(): array {
    return ['size' => self::$size];
  }

  /**
   * {@inheritdoc}
   */
  public function stream_seek($offset, $whence = SEEK_SET): bool {
    $origin = match ($whence) {
      SEEK_SET => 0,
      SEEK_CUR => $this->offset,
      SEEK_END => strlen(self::$bytes),
      default => NULL,
    };
    if ($origin === NULL || $offset < 0) {
      return FALSE;
    }
    $this->offset = $origin + $offset;
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function stream_tell(): int {
    return $this->offset;
  }

  /**
   * {@inheritdoc}
   */
  public function url_stat($path, $flags): array {
    return ['size' => self::$size];
  }

}
