<?php

namespace Drupal\models_3d;

use Drupal\Component\Utility\Html;
use Drupal\Core\Url;

/**
 * Builds an accessible model with a download that works without JavaScript.
 */
final class Viewer {

  /**
   * Checks for both supported loaders in the deployed library directory.
   */
  public static function hasThreeFiles(): bool {
    $path = \Drupal::root() . '/' . models_3d_library_path();
    $three = TRUE;
    foreach (['three.js', 'three.core.min.js', 'OBJLoader.js', 'STLLoader.js'] as $file) {
      $three = $three && is_readable($path . $file) && filesize($path . $file);
    }
    return $three;
  }

  /**
   * Offers only engines deployed on this site.
   */
  public static function rendererElement(string $selected, bool $inherit = TRUE): array {
    $options = ['three' => 'Three.js'];
    if (models_3d_babylon_path()) {
      $options['babylon'] = 'Babylon.js';
    }
    if (models_3d_asset('vtk.js')) {
      $options['vtk'] = 'VTK.js';
    }
    if ($inherit) {
      $options = ['site' => t('Site default')] + $options;
    }
    return [
      '#type' => 'select',
      '#title' => t('Rendering library'),
      '#options' => $options,
      '#default_value' => isset($options[$selected]) ? $selected : 'three',
      '#description' => t('Use Three.js for the default STL or OBJ view. Preview the model before switching libraries. GLB and glTF always use Google model-viewer.'),
    ];
  }

  /**
   * Falls back to visitor activation for missing or invalid configuration.
   */
  public static function defaultLoading(): string {
    return \Drupal::config('models_3d.settings')->get('loading') === 'immediate' ? 'immediate' : 'request';
  }

  /**
   * Builds a viewer for a local URL after the caller has checked access.
   */
  public static function build(Url $url, string $format, string $title, string $alternative, ?int $triangles = NULL, string $loading = 'request', string $renderer = 'three'): array {
    if ($url->isExternal() || !in_array($format, ['obj', 'stl', 'glb', 'gltf'], TRUE)) {
      throw new \InvalidArgumentException('Expected a supported local model.');
    }
    $inherit = $renderer === 'site' || $loading === 'site';
    if ($renderer === 'site') {
      $renderer = \Drupal::config('models_3d.settings')->get('renderer') ?? 'three';
    }
    if ($loading === 'site') {
      $loading = self::defaultLoading();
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
      'instructions' => [
        '#type' => 'details',
        '#title' => t('How to explore this model'),
        'text' => [
          '#plain_text' => t('Use Tab to reach the controls and Enter or Space to activate them. Rotate or tilt to see another angle. Zoom to examine details. Reset view returns to the starting position. The download keeps the original model unchanged.'),
        ],
      ],
      'download' => [
        '#type' => 'link',
        '#url' => $url,
        '#title' => $download,
        '#attributes' => ['class' => ['models-3d__download'], 'download' => ''],
        '#weight' => 10,
      ],
      '#attached' => [
        'library' => ['models_3d/viewer'],
        'drupalSettings' => [
          'models3dPath' => base_path() . models_3d_library_path(),
          'models3dDecoders' => self::decoderSettings(),
        ],
      ],
    ];
    if ($inherit) {
      $build['#cache']['tags'][] = 'config:models_3d.settings';
    }
    if ($triangles !== NULL) {
      $build['count'] = [
        '#type' => 'container',
        'text' => ['#plain_text' => \Drupal::translation()->formatPlural($triangles, '1 triangle', '@count triangles')],
      ];
    }
    // Existing placements continue to work if the optional bundle is removed.
    $asset = match ($renderer) {
      'babylon' => models_3d_babylon_path(),
      'vtk' => models_3d_asset('vtk.js'),
      default => NULL,
    };
    if (in_array($format, ['glb', 'gltf'], TRUE)) {
      $renderer = 'google';
      $asset = models_3d_asset('model-viewer.js');
      $build['#attached']['library'][] = 'models_3d/gltf';
    }
    elseif (!$asset) {
      $renderer = 'three';
      // Avoid fetching a large file when its local renderer cannot run.
      $directory = \Drupal::root() . '/' . models_3d_library_path();
      $loader = $format === 'obj' ? 'OBJLoader.js' : 'STLLoader.js';
      foreach (['three.js', 'three.core.min.js', $loader] as $file) {
        if (!is_readable($directory . $file) || !filesize($directory . $file)) {
          unset($build['#attached'], $build['instructions']);
          $build['unavailable'] = [
            '#plain_text' => t('The 3D preview is unavailable. You can still read the description or download the file.'),
          ];
          $build['#attributes']['data-preview'] = 'unavailable';
          break;
        }
      }
    }
    $build['#attributes']['data-renderer'] = $renderer;
    if ($asset) {
      $build['#attached']['drupalSettings']['models3dEngines'][$renderer] = base_path() . $asset;
    }
    if (!isset($build['unavailable']) && ($renderer !== 'google' || $asset)) {
      $build['engine'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => match ($renderer) {
          'babylon' => t('Preview uses Babylon.js.'),
          'vtk' => t('Preview uses VTK.js.'),
          'google' => t('Preview uses Google model-viewer.'),
          default => t('Preview uses Three.js.'),
        },
        '#attributes' => ['class' => ['visually-hidden']],
      ];
    }
    return $build;
  }

  /**
   * Returns local decoder directories when the build deployed them.
   *
   * @return array{draco?: string, ktx2?: string}
   *   Trailing-slash URLs relative to the site base path.
   */
  private static function decoderSettings(): array {
    $directory = models_3d_library_path();
    $root = \Drupal::root();
    $decoders = [];
    foreach ([
      'draco' => 'decoders/draco/draco_decoder.wasm',
      'ktx2' => 'decoders/basis/basis_transcoder.wasm',
    ] as $key => $file) {
      $path = $directory . $file;
      if (is_readable($root . '/' . $path) && filesize($root . '/' . $path)) {
        $decoders[$key] = base_path() . dirname($path) . '/';
      }
    }
    return $decoders;
  }

}
