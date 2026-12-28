# 3D Models changes

## 1.0.0-alpha3

Viewer controls now announce the zoom level, pan limits and reset in the active viewer. Resizing the window does not repeat the announcement.

Rebuild Drupal caches after updating. The update requires no new permissions or configuration. See [issue #6](https://git.drupalcode.org/project/models_3d/-/work_items/6) for the remaining work.

## 1.0.0-alpha2

Validate packaged glTF resources and improve viewer cancellation, retry and cleanup. A restricted metadata endpoint checks publication, translation, source, download and individual field access. Field Guard policies apply through Drupal field access. Rebuild the JavaScript libraries from the lockfile before serving pages.

The base module works without MCP, Sentinel or Audit Chain. On compatible
Drupal 11.4 sites, the optional read-only MCP tool requires MCP Sentinel.
The separate Audit Chain observer works without a connector. Both features
are disabled by default. See the [setup instructions](README.md).

### Upgrading from alpha1

Back up the site and test the upgrade on a copy. Run the normal Drupal
database updates and rebuild caches. Review any new permissions before
assigning them. No additional feature needs to be enabled on upgrade.

Run `npm ci --ignore-scripts` and `npm run build` inside the module. Include the generated js/vendor assets and license files in the deployment.

This is a prerelease for testing. Keep a matching database and code
snapshot for rollback. Remove new feature configuration and references
before removing supporting code.
