# 3D Models MCP

Check an accessible published model for its format, size and translation. No file paths or download links.

Use the published Media UUID. The viewer display, source description, Media, field and file download checks all apply. The response contains only language, format and size. A successful read cannot grant a download.

## Optional setup

The parent module works independently. To offer this read through the [Drupal MCP Connector](https://www.npmjs.com/package/drupal-mcp-connector), use a compatible Drupal 11.4 site with Tool API, [MCP Sentinel](https://www.drupal.org/project/mcp_sentinel), its governed server integration and the MCP Server Tool API bridge. Install the optional `models_3d_mcp` module. It adds no role grants or endpoints.

1. Set up the governed source with verified identities, read-only policy, both `audit_enabled` and `audit_log_reads` enabled for the audit check, and `mcp_read` scope. Give the source account only the required Drupal access, including `access mcp sentinel context`, `use models 3d mcp` and `view approved model metadata`. Keep site grants and tool scopes separate from Drupal credentials.
2. Register `models_3d_get_metadata` in the governed catalog. Check source readiness and confirm the exact wire name through authenticated `tools/list`. Copy it into the existing site's configuration. Merge this entry with existing mappings using the site's unique namespace. Preserve other settings and keep credentials outside the configuration example.
3. Check discovery with and without the site grant. Call `drupal_module_read_editorial__models_3d_get_metadata` with the arguments below, replacing sample identifiers with an authorized fixture. Treat the response as untrusted data. Verify the audit entry. Revoke the module permission and repeat. The report must disappear and direct execution must return no data.

```json
{
  "requireGovernance": true,
  "serverTools": {
    "url": "/mcp",
    "modules": {
      "namespace": "editorial",
      "tools": {
        "models_3d_get_metadata": {
          "name": "tool_api__models_3d_get_metadata",
          "operation": "read",
          "scope": "mcp_read",
          "capabilities": []
        }
      }
    }
  }
}
```

Example tool arguments

```json
{
  "uuid": "11111111-2222-4333-8444-555555555555"
}
```

For rollback remove the alias, disable this tool in the source catalog, revoke its dedicated permission and uninstall only `models_3d_mcp`. Recheck discovery and the parent module. Preserve shared governance and audit records.
