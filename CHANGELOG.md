# 3D Models changes

## Unreleased

Validation names empty files, oversize uploads, overlong lines, bad indices,
collapsed triangles, malformed glTF, unsupported variants and external
resources without echoing file contents. A refused upload leaves the original
bytes unchanged. Sidecar glTF stays on the staged package API. Viewer assets
record lockfile versions in `js/vendor/NOTICE.txt` and can be rebuilt twice
from `package-lock.json` with `npm run verify-assets`. `VERIFY_OFFLINE=1`
rebuilds from a populated local npm cache with the registry refused.
Headless Chromium checks Three.js, Babylon.js, VTK.js and model-viewer under
a production-like Content-Security-Policy that allows local blob URLs.
Keyboard navigation at 320 pixels, reduced motion and French control labels
are covered. Layout Builder and Views UI can place the Media block and
formatter. Display access is
rechecked for the formatter, Media block and private files after a file
replacement, field restriction or withdrawal. Renderers announce which engine
is in use and keep a text alternative when a bundle is missing. Keyboard
controls wrap at 320 pixels and honor reduced motion. Help and an optional
Tour cover upload correction, description and fallback. The read-only
[Drupal MCP Connector](https://www.npmjs.com/package/drupal-mcp-connector)
tool still returns no file URL after source access changes.

Rebuild Drupal caches after updating. Rebuild `js/vendor` from the lockfile
before serving pages. No new permissions are granted.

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
