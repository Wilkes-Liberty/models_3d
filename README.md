# 3D Models

I use this module to display local STL and OBJ files in Drupal File fields
and place published Media in Layout Builder. The default viewer uses Three.js. Babylon.js is also available.
Descriptions and downloads work without JavaScript or WebGL.

## Install

Use Drupal 10.3 or later in the 10.x series, or Drupal 11. Enable 3D Models
and its core File and Media dependencies. The module adds no roles or grants.

In the module directory, build the local viewer during deployment.

    npm ci --ignore-scripts
    npm run build

Deploy js/vendor with the module, including LICENSE.txt and BABYLON-LICENSE.md. Do not deploy
node_modules. The build copies the pinned Three.js ES modules, rewrites their
imports to local paths and bundles Babylon.js separately with esbuild.
Each placement loads only its selected rendering library. No third-party hosting or import map is
required. Sites that already provide these files can implement
hook_models_3d_library_path_alter() instead. Check Reports → Status report
for missing assets. Clear Drupal caches after changing the library path.

## Choose a renderer

The File formatter settings and Media block offer a rendering library
selector when js/vendor/babylon.js is installed. Choose Three.js for
orientation-based surface colors or Babylon.js for a lit surface. Both
use the same STL and OBJ uploads, keyboard controls and text alternative.
The renderer never changes the download. When the Babylon.js bundle is
absent, placements use Three.js. Rebuild caches after changing assets.

## Configure a model

1. Under Structure → Media types, add a type with the File source.
2. Edit the source field. Allow stl and obj, keep a single value and enable
   descriptions. Set a site-appropriate upload limit and storage scheme.
3. Under Manage form display choose **3D model upload** to check new
   uploads. Under Manage display choose **3D model viewer**. Save both.
4. Add Media, upload a model and describe its shape, scale and significant
   features. Follow the site's editorial review process.
5. In Layout Builder place **Media → 3D model from Media**. Select the
   published item, supply a text alternative for this placement and choose
   when to load the file. Loading on request is the default.

The formatter also works on ordinary file fields. Use it on dedicated model
fields. It omits unsupported file formats. The block follows the current
translation, publication state and Media and field access. For protected
downloads configure Drupal private storage and verify file access separately.
A public file remains public even if its Media is unpublished.

## File limits

The upload widget accepts binary and ASCII STL and triangular OBJ with
vertices, positive face indices and comments. Export OBJ without material
files, textures, normals or external references. The validator checks record
lengths, finite coordinates, indices and nonzero triangle area. It rejects
empty files, files above 128 MiB, text lines over 4096 bytes and OBJ files
over one million vertices or faces. Set lower limits for constrained devices.

The widget checks its own uploads. For imports and custom forms use the
ModelMesh file validation constraint or call Mesh::inspect() on a seekable
local stream. Review existing files before enabling the formatter. Geometry
validation cannot verify provenance, scientific accuracy or malware safety.

## Integrate and verify

[Visualizations](https://www.drupal.org/project/visualizations) discovers
the block for placement reporting when enabled. The integration does not
enumerate private Media in the reusable item catalog.

Run the Drupal PHPUnit suite for tests/src from a Drupal development site.
Check keyboard operation at narrow and wide widths. Tab to View in 3D,
press Enter and use the rotate, tilt, zoom and pan buttons. Reset view
restores the initial orientation. Immediate loading should leave focus alone.
Check the download and description with WebGL disabled. Unpublish the Media
and confirm that the block disappears on the next page load.

## Maintainer

[Jeremy Michael Cerda](https://www.drupal.org/u/jmcerda), Wilkes & Liberty, LLC.
