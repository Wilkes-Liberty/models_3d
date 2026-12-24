# 3D Models

I use this module to display local STL, OBJ, GLB and glTF files in Drupal File fields
and place published Media in Layout Builder. The default surface viewer uses Three.js.
Descriptions and downloads work without JavaScript or WebGL.

## Site builder walkthrough

With core Help enabled, open **Help → Publishing an accessible 3D model**
(`/admin/help/topic/models_3d.setup`). The walkthrough explains setup,
access and verification. The instructions below also work without Help.

## Install

Use Drupal 10.3 or later in the 10.x series, or Drupal 11. Enable 3D Models
and its core File and Media dependencies. The module adds no roles or grants.

In the module directory, build the local viewer during deployment.

    npm ci --ignore-scripts
    npm run build

Deploy js/vendor with the module, including all license files. Do not deploy
node_modules. The build copies the pinned Three.js ES modules, rewrites their
imports to local paths and produces separate local bundles for the other renderers.
Each placement loads only its selected rendering library. No third-party hosting or import map is
required. Sites that already provide these files can implement
hook_models_3d_library_path_alter() instead. Check Reports → Status report
for missing assets. Clear Drupal caches after changing the library path.

## Choose a renderer

| Input | Renderer | Use |
| --- | --- | --- |
| STL and OBJ | Three.js | Default surface colors based on orientation |
| STL and OBJ | Babylon.js | Lit surfaces |
| STL and OBJ | VTK.js | Polygon surface rendering |
| GLB and glTF | Google model-viewer | Automatic local preview |
| GLB and glTF | ArcGIS Maps SDK | Optional placement in an approved scene |

Select a surface renderer on the Media block or File formatter. Only installed
bundles appear. The surface renderer falls back to Three.js if its bundle is
removed. For glTF, deploy js/vendor/model-viewer.js. The viewer reuses a
registered model-viewer element if present. The original download is unchanged.
The standalone preview has no dependency on the ArcGIS SDK.

## Configure a model

1. Under Structure → Media types, add a type with the File source.
2. Edit the source field. Allow stl, obj, glb and gltf, keep a single value and enable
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

## Place a model in an ArcGIS scene

1. Install [ArcGIS](https://www.drupal.org/project/arcgis) and enable the
   optional **3D Models for ArcGIS** submodule (models_3d_arcgis).
2. Under Configuration → Media → ArcGIS approve a public web scene. Enable
   interactive content only where the site allows the external SDK.
3. Place **Maps → 3D model in an ArcGIS scene** in Layout Builder. Choose
   published GLB or glTF Media, explain its location and choose the scene.
4. Supply longitude and latitude in WGS84 decimal degrees. Enter the real
   model height and base offset above ground in meters and clockwise heading
   from north in degrees. Check placement against a known geographic reference.
5. Open the scene using the keyboard. Confirm the location and accessible
   download, then collapse it. A second map should use the same SDK bootstrap.

The block uses the installed ArcGIS module's catalog, consent controls and
scene element. It never injects a separate SDK. It places a bottom-anchored
graphic in a temporary layer in the visitor's browser. It does not write to
the portal. The ArcGIS SDK runs in the page and has access to the displayed
model. Use only data cleared for that environment. Coordinates are printed
alongside the model. Removing scene approval removes the scene, while the
standalone download follows Media and file access.

## File limits

GLB 2.0 uploads have a 32 MiB limit. The JSON portion and standalone glTF 2.0
files have a 16 MiB limit. Use embedded buffers and PNG or JPEG resources.
Export triangle primitives without compression, sparse accessors or extensions.
The validator checks chunk boundaries, buffer ranges, declared triangle counts
and the active node hierarchy. It is not a full glTF conformance validator.
Browser previews also reject external resource references. Verify that the
site content security policy allows local blob URLs for model resources.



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
