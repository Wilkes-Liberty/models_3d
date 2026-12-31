# 3D Models

Display local STL, OBJ, GLB and glTF files in Drupal File fields or place
published Media in Layout Builder. The default surface viewer uses Three.js.
Descriptions and downloads work without JavaScript or WebGL.

## Core compatibility and upgrades

Use a supported Drupal 11 release for new sites. The base module still
declares compatibility with Drupal 10.3 and later 10.x releases for sites
in transition. [Drupal 10 has reached end of life](https://www.drupal.org/project/drupal/releases/10.6.24).
A fresh install on that branch can fail dependency resolution.

Back up the database and files. Deploy the viewer assets described below,
run database updates and rebuild caches. Test an existing model and its
text alternative as a visitor before publishing new content. See the [change history](CHANGELOG.md).

## Choose what to create

- Use **3D model** for a single public file. Enable the optional 3D Models Library
  to get the Media type. Drag to rotate a surface, Shift-drag to pan and
  pinch to zoom. Keyboard users can rotate with the arrow keys, pan with
  Shift and the arrow keys, zoom with + and −, and reset with Home.
- Use **3D scene** to assemble OBJ or STL parts, add views and annotations,
  and reuse the result. The optional [scene editor](modules/models_3d_scene/README.md)
  preserves the original ZIP, reports missing material and texture paths
  and lets you try different angles in a live preview. Compare changes
  before replacing a scene. This workflow requires
  [Upload Guard](https://www.drupal.org/project/upload_guard). Live scanning
  is the default. Version 1.2 adds [on-demand scanning and approved ZIP
  imports](modules/models_3d_scene/README.md#choose-how-to-check-scene-packages).
  Store archives in local private storage, a dedicated directory or
  [a private Amazon S3 prefix](modules/models_3d_scene/README.md#private-amazon-s3-storage).
  Only the S3 option requires the [AWS SDK for PHP](https://packagist.org/packages/aws/aws-sdk-php).
- Use [Visualizations](https://www.drupal.org/project/visualizations) when
  you also need a catalog of approved providers. Both Media types work
  independently of that catalog.

## Site builder walkthrough

With core Help enabled, open **Help → 3D Models** (`/admin/help/models_3d`)
or **Help → Publishing an accessible 3D model**
(`/admin/help/topic/models_3d.setup`). The walkthrough explains setup,
access and verification. When 3D Models for ArcGIS is enabled, open
**Help → 3D Models for ArcGIS** (`/admin/help/models_3d_arcgis`) for
placement in an approved scene. The instructions below also work without Help.

## Guided tours and shape editing

Enable [3D Interactions](modules/models_3d_interactions/README.md) to
turn saved views and annotations into a tour. In the scene editor, open
**Viewer**, select **Guided exploration and shape editing** and choose
**Try visitor tools**. Visitors can reshape a local copy of a part with
a pointer or keyboard. The published Media item stays unchanged.

## Models with variants and editable parts

A site administrator can [approve a model profile](modules/models_3d_interactions/PROFILES.md)
once. Editors upload the unchanged ZIP, select **Preview parts** and choose
**Try interactive model**. Drupal matches the files to their approved
controls. Add a text alternative and save the Media item. Choose **3D scene
from Media** to place it on a page.

[3D Interactions](modules/models_3d_interactions/README.md) supports
different outer shapes, adjustable features, editable parts and optional
high-resolution detail. [3D Model Generation](modules/models_3d_generation/README.md)
adds a separate, permission-controlled service for generating surfaces.
Both are optional. Read the [upgrade instructions](UPGRADE.md) before
replacing a 1.x installation.

## Install

Enable [3D Models](https://www.drupal.org/project/models_3d) with core File
and Media. The module adds no roles or grants.

In the module directory, build the local viewer during deployment.

    npm ci --ignore-scripts
    npm run build

A distribution without `js/vendor` still enables the module. Descriptions and
downloads work. The status report lists missing preview files. After the
documented build, run `npm run verify-assets` to rebuild twice from
`package-lock.json` and compare hashes. `VERIFY_OFFLINE=1 npm run verify-assets`
repeats the build from the npm cache.

Deploy js/vendor with the module, including NOTICE.txt, license files and
the decoder files under js/vendor/decoders. Do not deploy
node_modules. The build copies the pinned Three.js ES modules, rewrites their
imports to local paths, strips source map comments and produces separate local
bundles for the other renderers. Draco and Basis decoder files stay next to
the bundles so Google model-viewer does not request missing maps or remote
decoder URLs.
Each placement loads only its selected rendering library. No third-party hosting or import map is
required. Sites that already provide these files can implement
hook_models_3d_library_path_alter() instead. Check Reports → Status report
for missing assets. Clear Drupal caches after changing the library path.

## Set site defaults

1. Grant **Administer 3D model settings** to trusted site administrators.
   Open **Configuration → Media → 3D Models** at
   `/admin/config/media/models-3d`, or choose **Configure** on Extend.
2. Check which viewer files are present. Ask the deployment team to build
   missing libraries. Choose a local library for STL and OBJ. GLB and glTF
   always use Google model-viewer.
3. Leave **When requested** selected to avoid downloading large models before
   a visitor asks. **When the page opens** starts loading every model that
   follows this setting. Save and test a representative page on a phone.
4. Under **Manage display**, choose **Site default** in the formatter to
   follow the site library. A single-model block can inherit either setting
   or specify its own. Saved explicit choices stay in effect. Scenes use
   their own viewer. Settings controlled by a deployment appear read-only.

After an upgrade, run database updates and rebuild caches. Existing sites
start with Three.js and visitor activation. Saving these defaults does not
grant access to files, change storage or install JavaScript.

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
registered model-viewer element if present. If the preview is unavailable, visitors can still read
the description and download the file. Clear the Drupal cache after deploying new bundles.
The standalone preview has no dependency on the [ArcGIS](https://www.drupal.org/project/arcgis) SDK.

| Combination | Result |
| --- | --- |
| STL or OBJ + Three.js | Default local surface preview |
| STL or OBJ + Babylon.js | Lit surface preview when `babylon.js` is deployed |
| STL or OBJ + VTK.js | Polygon preview when `vtk.js` is deployed |
| STL or OBJ + missing optional bundle | Falls back to Three.js, then to description and download |
| GLB or glTF + model-viewer | Local preview when `model-viewer.js` is deployed |
| GLB or glTF + surface renderer setting | Ignored; model-viewer is used |
| GLB or glTF + missing model-viewer | Description and download only |
| GLB or glTF + [ArcGIS](https://www.drupal.org/project/arcgis) scene | Optional placement in an approved scene |

## Add a reusable model

For a new collection of **public files**, enable **3D Models Library**
(`models_3d_library`) on the Extend page. This optional module enables core
Media Library and adds the **3D model** Media type (`model`). Its source
field, `field_model_file`, accepts a single file. New revisions are enabled.
You can keep using other Media types and File fields. No role changes are
made. Review permissions for creating, editing, viewing and selecting Media
and for changing page layouts.

When you choose a file, the browser checks up to the first 256 KiB for
common problems. An OBJ may name external materials or contain multiple
objects. A glTF or GLB may refer to separate images or buffers. The check
reads a glTF JSON section only if it fits in the sample. It never follows
a link or rewrites your file. Drupal still validates the upload. The widget
also reminds you to describe the model.

**Check storage first.** This setup uses public storage. Anyone who knows a
public file URL can download it even after you unpublish the Media item.
For restricted files, configure a dedicated type with private storage and
check who can download the file before uploading it. If you already use the
`model` type or `field_model_file` storage, follow the existing site setup
below. Drupal checks for configuration conflicts during installation.

### Create once and place on several pages

1. Open **Content → Media → Add media → 3D model**. Give the model a name
   other editors can find. Upload a file and describe its shape, scale and
   important details in **Text alternative**. Save and publish it through
   your normal review process.
2. On a page, open **Layout → Add block → Media → 3D model from Media**.
   Search by name. Suggestions show the file format. If you can create
   models, **Add a 3D model** opens a new tab so you can keep your layout
   open. Return to the first tab and search for the published item.
3. Leave **Text alternative** blank to use the description saved with the
   model. Enter a different explanation when the page needs more context.
   If the model has no description, you must enter one here.
4. Choose when to load the viewer, add the block and save the layout.
   Check the saved page and select **View in 3D**. Repeat the placement on
   another page using the same Media item.
5. Edit the model under **Content → Media** to replace the file. A published
   replacement updates every placement. Check the pages for any descriptions
   that now need revision. To change only one page, create a separate Media
   item and select it on that page.

You can also add a Media reference field to a content type, limit it to
**3D model**, choose the **Media library** widget on Manage form display and
use **Rendered entity** with the default view mode on Manage display.

### Reuse existing Media

Search for the existing published Media item before uploading another file.
A compatible File source with one accessible model can be used directly.
The block records its UUID and checks the file before accepting the placement.
It leaves the Media type, file, revisions and permissions intact. A standalone
file on a node can use the formatter directly. It does not become a Media
item automatically.

Removing the optional setup module leaves the Media type and existing items
in place. Keep the main module enabled for its widget, viewer and blocks.
Review references and revisions before deleting any Media or file.

### Configure an existing site manually

1. Under Structure → Media types, add a type with the File source.
2. Edit the source field. Allow stl, obj, glb and gltf, keep a single value and enable
   descriptions. Set a site-appropriate upload limit and storage scheme.
3. Under Manage form display choose **3D model upload** to check new
   uploads. Under Manage display choose **3D model viewer**. Save both.
4. Add Media, upload a model and describe its shape, scale and significant
   features. Follow the site's editorial review process.
5. In Layout Builder place **Media → 3D model from Media**. Select the
   published item, review the text alternative for this placement and choose
   when to load the file. Loading on request is the default.

The formatter also works on ordinary file fields. Use it on dedicated model
fields. It omits unsupported file formats. The block follows the current
translation, publication state and Media and field access. For protected
downloads configure Drupal private storage and verify file access separately.
The formatter and block require download access before exposing a link.
A public file remains public even if its Media is unpublished.

### Configure the optional Tour

The **Publish a 3D model** tour targets the add form for the sample Media
type `model` provided by 3D Models Library. If your Media type has another machine name, set
`routes.0.route_params.media_type` in `tour.tour.models_3d_setup` to that
name in your site configuration. Both tips target the **3D model upload**
widget. Check that they appear on the model form and stay off unrelated
forms. The Help topic also works without Tour.

### Read model metadata

Grant **View approved 3D model metadata** to an authenticated role that
needs it. The module grants no permissions. Use
`GET /models-3d/media/{uuid}` for a single Media UUID. The route uses the
current content language and checks the published Media, source field and
file download access before returning data.

For a Media type, enable descriptions on its single model file
source and select **3D model viewer** for that field on the default Media
display. Add a supported file, describe it and publish the Media item. Removing the formatter, withdrawing
publication or losing access makes it unavailable. An authorized request
for unknown or unavailable Media returns 404.

The response contains `uuid`, `language`, `format` and `bytes`. The size
comes from the managed file record. The route reads no model bytes and
includes no file name, URL, credentials or editorial text. A client must
obtain the accessible description through the authorized published content
it displays. It cannot rely on metadata alone for a text alternative.
Drupal varies its cache by access and language and invalidates results
when the Media, file or relevant configuration changes. The response
instructs browsers and proxies to avoid storing it.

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
The validator checks chunk boundaries, buffer ranges, indexed and sequential
triangle coordinates and the active node hierarchy. An out-of-range index,
nonfinite position or collapsed triangle prevents acceptance. A model may contain and draw
up to one million triangles. A mesh used by several nodes counts each time.
This is not a full glTF conformance validator.
Inspection distinguishes truncated or malformed files, unsupported variants
such as extensions or non-triangle primitives, and missing staged resources.
External `http`, `https` and relative sidecar URIs are refused and are not
downloaded during inspection. Import sidecars with `GltfPackage::convert()`
after the caller has staged private local files. Browser previews also reject
external resource references. Google model-viewer fetches the local blob URL
with the Fetch API and applies inline styles. A production policy must allow
`connect-src` for `blob:` and `data:`, and `style-src 'unsafe-inline'`, in
addition to same-origin scripts. Standalone glTF files fetch embedded
`data:` buffers. If those directives are absent, the preview is unavailable
and the description and download remain.

### Import a staged glTF package

A trusted importer can call `GltfPackage::convert($entries)` with a map of
archive member names to absolute, private local files. The importer must first
validate the archive, scan each member and keep the staging area isolated
and immutable. It must clean up staging on every outcome. Do not pass a web
request or extract an archive into a public directory. Remote storage needs
local staging. This API has no scanner, publication or network side effects.

Use one glTF 2.0 descriptor (up to 1 MiB), separate binary buffers ending
in .bin, and optional PNG or JPEG textures. Use simple relative names
such as `mesh.bin` and `textures/color.png` below the descriptor directory.
Use letters, digits, dots, hyphens and underscores. Supply each resource
once and reference it once. Extra members, links, encoded URLs, parent
paths and external references are refused. The converter accepts up to
128 files, 8 nested directories and 255 bytes per path. Textures require
PHP GD and a combined maximum of 4,194,304 pixels.

The result is standalone glTF JSON under the existing 16 MiB limit,
including base64 overhead. The binary values are unchanged. The method
throws a RuntimeException for invalid input. Validate the final file
through the normal managed file pipeline before using it in draft Media.
Already embedded models can use the regular single-file widget directly.

### STL and OBJ files

The upload widget accepts binary and ASCII STL and triangular OBJ with
vertices, positive face indices and comments. Export OBJ without material
files, textures, normals or external references. The validator checks record
lengths, finite coordinates, indices and nonzero triangle area. It rejects
empty files, files above 128 MiB, text lines over 4096 bytes and OBJ files
over one million vertices or faces. Set lower limits for constrained devices.

The widget checks its own uploads. For imports and custom forms use the
ModelMesh file validation constraint or call Mesh::inspect() on a seekable
local stream. A refused file is left unchanged. Review existing files before
enabling the formatter. Geometry validation cannot verify provenance,
scientific accuracy or malware safety.

## Scientific models

Use a licensed, non-client sample. Record provenance, units, resolution and
attribution in the Media description and in the placement text alternative.
WGS84 coordinates on the optional [ArcGIS](https://www.drupal.org/project/arcgis)
block are decimal degrees. Repeat ordinary viewing with the standalone viewer
so a missing scene integration still leaves a meaningful alternative.

## Integrate and verify

[Visualizations](https://www.drupal.org/project/visualizations) discovers
the block for placement reporting when enabled. The integration does not
enumerate private Media in the reusable item catalog.

Run the Drupal PHPUnit suite for tests/src from a Drupal development site.
From the module directory, `npm test` covers viewer controls without WebGL.
Check keyboard operation at narrow and wide widths, including 320 pixels.
Tab to View in 3D, press Enter and use the rotate, tilt, zoom and pan buttons.
Each viewer announces the zoom percentage, including the 50% and 200% limits.
It also announces when panning reaches either edge. Reset view restores the
initial position and announces 100% zoom. With two models on the page, verify
that only the active viewer reports changes. Resizing the page or pressing the
same button again at a limit should produce no further announcement. If the
model loads immediately, keyboard focus should stay where it was.
With reduced motion enabled, rotation uses smaller steps and the ready
announcement says so.

Physical phones, tablets, hardware WebGL limits and a live
[Drupal MCP Connector](https://www.npmjs.com/package/drupal-mcp-connector)
session are not a substitute for these automated checks and remain a manual
lab step.

Check the download and description with WebGL disabled. Unpublish the Media
and confirm that the block disappears on the next page load.

## Optional field access policies

Drupal field permissions apply to the model source and the file properties
used to display it. With [Field Guard](https://www.drupal.org/project/field_guard) on a supported site, protect the file
name to withhold the derived format, or protect the URI to prevent the
formatter from emitting a download URL. The metadata response also checks
the Media UUID, translation language and file size. A blocked property
returns the same unavailable response as a missing model. Test the policy
with an ordinary reader before and after revocation. Use private storage
for restricted files. Field access cannot recall a public file URL.

## Optional audit logging and governed reads

Both integrations are off by default. Review permissions and privacy before
enabling either one. Neither assigns permissions to roles.

- Record changes to model Media with [Audit Chain](https://www.drupal.org/project/audit_chain).
  Follow the [logging guide](modules/models_3d_audit_chain/README.md) to
  choose which Media types to track and verify the records.
- Look up a published model's format, size and language through the
  [Drupal MCP Connector](https://www.npmjs.com/package/drupal-mcp-connector).
  The [read-only tool](modules/models_3d_mcp/README.md) requires
  [MCP Sentinel](https://www.drupal.org/project/mcp_sentinel), a verified
  identity, explicit read permissions and a tool mapping for the site.

## Maintainer

[Jeremy Michael Cerda](https://www.drupal.org/u/jmcerda), Wilkes & Liberty, LLC.
