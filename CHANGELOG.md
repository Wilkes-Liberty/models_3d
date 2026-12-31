# 3D Models changes

## 2.2.0

[Issue #16](https://git.drupalcode.org/project/models_3d/-/work_items/16)
adds [scene import policies](modules/models_3d_scene/README.md#choose-how-to-check-scene-packages)
with [Upload Guard](https://www.drupal.org/project/upload_guard) 1.2.
Sites can choose a live scanner, run a local scan on demand or accept only
unchanged ZIPs with independent scan approval. The editor explains which
options are available. Approved-only sites disable assembly and ZIP
downloads. Existing live scanning remains the default. Rebuild caches
and check **Reports → Status report → 3D scene imports** after updating.

## 2.1.0

[Issue #15](https://git.drupalcode.org/project/models_3d/-/work_items/15)
adds [private Amazon S3 storage](modules/models_3d_scene/README.md#private-amazon-s3-storage)
for scene archives. Sites can share packages across web servers without
a shared filesystem. Existing packages stay in place. The AWS SDK for
PHP is optional. Rebuild Drupal caches after updating.

## 2.0.0

[Issue #14](https://git.drupalcode.org/project/models_3d/-/work_items/14)
adds optional [3D Interactions](modules/models_3d_interactions/README.md).
Editors can preview guided tours and shape controls before publishing a
scene. Visitors can experiment with individual parts and undo their edits.
The Media form flags common file issues. Scene editors can check missing
references, review hidden controls and undo suggestions before saving.
Administrators can approve reusable interaction profiles for complete
archives. Editors can try the model before saving. Follow the
[upgrade instructions](UPGRADE.md) before replacing 1.x, including the
new direct service mapping.

## 1.1.0

[Issue #12](https://git.drupalcode.org/project/models_3d/-/work_items/12)
adds optional [3D Anatomy](https://git.drupalcode.org/project/models_3d/-/blob/1.1.0/modules/models_3d_anatomy/README.md) profiles
and [3D Model Generation](modules/models_3d_generation/README.md).
Rebuild the [local viewer assets](README.md#install) and clear Drupal
caches before enabling the new controls. Existing sites retain their
current viewer, scanner and access settings.

[Issue #13](https://git.drupalcode.org/project/models_3d/-/work_items/13)
adds a [dedicated storage directory](modules/models_3d_scene/README.md#dedicated-scene-directory)
for sites with remote private files. Existing packages stay in their
original location. Keep all previous storage available during upgrades.

## 1.0.0

The first stable release of [3D Models](https://www.drupal.org/project/models_3d)
supports single files, reusable model Media and [multipart scenes](modules/models_3d_scene/README.md).
A site can use all three without [Visualizations](https://www.drupal.org/project/visualizations).
Scenes require core Media Library, PHP ZIP, local private storage and a
working [Upload Guard](https://www.drupal.org/project/upload_guard)
scanner. When you import a ZIP, the scene preserves the original archive
and renders supported geometry.
For a complete application with its own scripts and navigation, see the
[interactive application guide](https://git.drupalcode.org/project/visualizations/-/blob/1.x/modules/visualizations_app/README.md).

The GLB and glTF viewer now exposes a named group to assistive technology
while keeping its image and keyboard instructions available.

After upgrading, run Drupal database updates,
[rebuild the local viewer files](README.md#install) and clear caches. Deploy the decoder files and
license notices with the bundles. Check **Configuration → Media → 3D Models**
and test a published model with and without WebGL. Existing placements
keep their explicit library and loading choices.

## 1.0.0-beta5

Site administrators can check local viewer files and set the preferred
library and loading behavior under Configuration → Media → 3D Models.
Single-model blocks can follow these defaults or keep their own choices.

## 1.0.0-beta4

The surface viewers support drag, pan, pinch and keyboard navigation. The
optional [scene editor](modules/models_3d_scene/README.md) combines OBJ and
STL parts in a reusable Media item. Editors can label and position parts,
save views, annotate the scene and export it with its text alternative.
A live preview lets editors compare changes, try suggested views and
review missing resources. Editors can keep an unchanged source ZIP and
export the current geometry and scene settings separately. A replacement
report identifies changed parts and annotations that need attention.

Rebuild local viewer assets and clear Drupal caches. Existing single-file
models keep their current storage and permissions. Enable the scene editor
only after configuring a scanner and private storage.

## 1.0.0-beta3

Released 2026-12-29.

The module has a Help page at `/admin/help/models_3d`.

Refused uploads on the 3D model widget name the source field instead of
showing a generic empty-value message. The Media add form, custom managed
file form and Media block form keep visible titles and descriptions. The
viewer build strips source maps and ships local Draco and Basis decoder
files so the preview does not request missing maps or remote decoder URLs.
The optional ArcGIS submodule provides Help at `/admin/help/models_3d_arcgis`,
with a link to the 3D Models help page.

Clear Drupal caches after updating. If you build the viewer from source,
rebuild `js/vendor` from the lockfile. There are no database updates.

## 1.0.0-beta2

This is the first published beta. The beta1 tag was held after the second
configuration import failed during testing. The lifecycle test now submits
both imports through Drupal’s synchronization form and verifies each result.
The viewer and file handling code is unchanged from that tag.

Validation names empty files, oversize uploads, overlong lines, bad indices,
collapsed triangles, malformed glTF, unsupported variants and external
resources without echoing file contents. A refused upload leaves the original
bytes unchanged. Sidecar glTF stays on the staged package API. Viewer assets
record lockfile versions in `js/vendor/NOTICE.txt` and can be rebuilt twice
from `package-lock.json` with `npm run verify-assets`. `VERIFY_OFFLINE=1`
rebuilds from a populated local npm cache with the registry refused.

Headless Chromium tests exercise Three.js, Babylon.js, VTK.js and
model-viewer with a content security policy that allows local blob URLs.
They cover keyboard navigation at 320 pixels, reduced motion and French
control labels. Editors can place the Media block in Layout Builder and
choose the formatter in Views.

The formatter, Media block and private file delivery recheck access after
file replacement, field restrictions or withdrawal. Renderers announce the
active engine and keep a text alternative when a bundle is missing. Help
and an optional [Tour](https://www.drupal.org/project/tour) explain how
to correct an upload, add a description and provide a fallback. The
module Help page at `/admin/help/models_3d` describes the module and
links to the setup Help Topic. The
read-only [Drupal MCP Connector](https://www.npmjs.com/package/drupal-mcp-connector)
tool withholds the file URL if the requester loses access.

The setup tour targets the model Media type. Review any earlier tour
configuration and rebuild Drupal caches after updating. Rebuild
`js/vendor` from the lockfile before serving pages. No new permissions
are granted.

## 1.0.0-alpha3

The active viewer announces zoom percentages, pan limits and the return
to 100% zoom after a reset. Resizing the window or pressing a button
again at a limit leaves the announcement unchanged.

Rebuild Drupal caches after updating. No new permissions or configuration
are required. See [issue #6](https://git.drupalcode.org/project/models_3d/-/work_items/6) for the remaining work.

## 1.0.0-alpha2

The module validates packaged glTF resources and lets visitors cancel or
retry a preview. The metadata endpoint checks publication, translation,
source and download access. It respects [Field Guard](https://www.drupal.org/project/field_guard)
policies on individual fields. Rebuild the JavaScript libraries from the
lockfile before serving pages.

Two optional features are available on Drupal 11.4 and later in the 11.x
series. The read-only tool uses [MCP Sentinel](https://www.drupal.org/project/mcp_sentinel)
and works with the [Drupal MCP Connector](https://www.npmjs.com/package/drupal-mcp-connector).
The [Audit Chain](https://www.drupal.org/project/audit_chain) integration runs
independently. Both are off by default. See the [setup instructions](README.md).

### Upgrading from alpha1

Back up the site and test the upgrade on a copy. Run the normal Drupal
database updates and rebuild caches. Review any new permissions before
assigning them. No additional feature needs to be enabled on upgrade.

Run `npm ci --ignore-scripts` and `npm run build` inside the module. Include the generated js/vendor assets and license files in the deployment.

Keep matching snapshots of the database and code so you can roll back
this prerelease. Remove references to optional features and uninstall
their modules before removing the code.
