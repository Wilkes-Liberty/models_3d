<?php

/**
 * @file
 * Documents the 3D scene interaction profile hook.
 */

/**
 * Registers locally installed interactions for compatible geometry.
 *
 * The prepare callback receives the standard manifest and a map of relative
 * file names to SHA-256 digests. Return the input unchanged for unsupported
 * geometry. Set the profile ID and initial part settings for a match. Keep
 * this callback deterministic, as it also runs when verifying eligibility.
 *
 * The build callback receives the saved manifest, protected part URLs keyed
 * by file name and the digest map. Return a Drupal render array. Recheck
 * support before rendering and use the supplied URLs for geometry.
 */
function hook_models_3d_scene_profiles(): array {
  return [
    'assembly' => [
      'label' => t('Assembly instructions'),
      'prepare' => [AssemblyProfile::class, 'prepare'],
      'build' => [AssemblyProfile::class, 'build'],
    ],
  ];
}
