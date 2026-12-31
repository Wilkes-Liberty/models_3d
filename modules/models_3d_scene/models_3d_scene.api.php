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
 * For controls inside the standard viewer, set library to a Drupal library
 * and description to a translated hint for the editor. A provider registers
 * its panel factory in Drupal.models3d.sceneTools using the profile ID.
 * Only eligible profiles can attach a library. Uploaded manifests supply
 * an ID, never a script or library path.
 *
 * An optional preview callback accepts the same arguments as build, using
 * temporary editor URLs. Return a render array with no external actions and
 * a button marked data-part="launch" for the disposable preview dialog.
 *
 * The build callback receives the saved manifest, protected part URLs keyed
 * by file name and the digest map. Return a Drupal render array. Recheck
 * support before rendering and use the supplied URLs for geometry.
 *
 * A site may register a reviewed original ZIP by its exact SHA-256 digest.
 * Use a trusted local inventory. Count all entries including directories.
 * List every nonempty mesh relative to the prefix with size and SHA-256.
 * Only these meshes are delivered. Other files remain in the private ZIP.
 * Never derive a profile from metadata submitted with an upload.
 */
function hook_models_3d_scene_profiles(): array {
  return [
    'assembly' => [
      'label' => t('Assembly instructions'),
      'prepare' => [AssemblyProfile::class, 'prepare'],
      'build' => [AssemblyProfile::class, 'build'],
      'source_archives' => [
        AssemblyProfile::ARCHIVE_SHA256 => [
          'label' => t('Workshop demonstration'),
          'entries' => 4,
          'prefix' => 'kit/',
          'files' => [
            'housing.obj' => [1240, AssemblyProfile::HOUSING_SHA256],
            'lid.obj' => [812, AssemblyProfile::LID_SHA256],
          ],
        ],
      ],
    ],
  ];
}
