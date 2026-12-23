<?php

namespace Drupal\models_3d;

use Drupal\Component\Utility\Html;
use Drupal\Core\Url;

/**
 * Builds an accessible model with a download that works without JavaScript.
 */
final class Viewer {

  /**
   * Builds a viewer for a local URL after the caller has checked access.
   */
  public static function build(Url $url, string $format, string $title, string $alternative, ?int $triangles = NULL, string $loading = 'request'): array {
    if ($url->isExternal() || !in_array($format, ['obj', 'stl'], TRUE)) {
      throw new \InvalidArgumentException('Expected a local STL or OBJ resource.');
    }
    $download = t('Download @name (@format)', [
      '@name' => $title,
      '@format' => strtoupper($format),
    ]);
    $build = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['models-3d'],
        'role' => 'group',
        'aria-label' => $title,
        'data-format' => $format,
        'data-loading' => $loading,
      ],
      'title' => ['#type' => 'html_tag', '#tag' => 'strong', '#value' => Html::escape($title)],
      'description' => ['#type' => 'container', 'text' => ['#plain_text' => $alternative]],
      'download' => [
        '#type' => 'link',
        '#url' => $url,
        '#title' => $download,
        '#attributes' => ['class' => ['models-3d__download'], 'download' => ''],
        '#weight' => 10,
      ],
      '#attached' => [
        'library' => ['models_3d/viewer'],
        'drupalSettings' => ['models3dPath' => base_path() . models_3d_library_path()],
      ],
    ];
    if ($triangles !== NULL) {
      $build['count'] = [
        '#type' => 'container',
        'text' => ['#plain_text' => \Drupal::translation()->formatPlural($triangles, '1 triangle', '@count triangles')],
      ];
    }
    return $build;
  }

}
