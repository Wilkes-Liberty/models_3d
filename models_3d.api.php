<?php

/**
 * @file
 * Integration points for 3D Models.
 */

/**
 * Supplies an existing local build of the Three.js modules.
 *
 * @param string $path
 *   Drupal root relative directory ending in a slash. Provide three.js,
 *   three.core.min.js, STLLoader.js, OBJLoader.js and, for glTF previews,
 *   decoders/draco and decoders/basis from the same build.
 */
function hook_models_3d_library_path_alter(string &$path): void {
  $path = 'libraries/models_3d/';
}
