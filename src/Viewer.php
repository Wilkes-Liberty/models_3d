<?php

namespace Drupal\models_3d;

use Drupal\Component\Utility\Html;
use Drupal\Core\Url;

/**
 * Builds an accessible model with a download that works without JavaScript.
 */
final class Viewer {

  /**
   * Offers only engines deployed on this site.
   */
  public static function rendererElement(string $selected): array {
    $options = ['three' => 'Three.js'];
    if (models_3d_babylon_path()) {
      $options['babylon'] = 'Babylon.js';
    }
    return [
      '#type' => 'select',
      '#title' => t('Rendering library'),
      '#options' => $options,
      '#default_value' => isset($options[$selected]) ? $selected : 'three',
      '#description' => t('Three.js uses normal shading. Babylon.js uses a lit surface. Both provide the same keyboard controls.'),
      '#access' => count($options) > 1,
    ];
  }

  /**
   * Builds a viewer for a local URL after the caller has checked access.
   */
  public static function build(Url $url, string $format, string $title, string $alternative, ?int $triangles = NULL, string $loading = 'request', string $renderer = 'three'): array {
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
    // Existing placements continue to work if the optional bundle is removed.
    $babylon = $renderer === 'babylon' ? models_3d_babylon_path() : NULL;
    $build['#attributes']['data-renderer'] = $babylon ? 'babylon' : 'three';
    if ($babylon) {
      $build['#attached']['drupalSettings']['models3dBabylon'] = base_path() . $babylon;
    }
    return $build;
  }

}
