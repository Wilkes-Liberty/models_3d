# 3D Models Audit Chain

Enable `models_3d_audit_chain` to record changes to model Media. It works
on Drupal 11.4 and later in the 11.x series with [Audit Chain](https://www.drupal.org/project/audit_chain)
1.14.2 or later. The [base module](../../README.md) works independently.
Logging requires neither the [Drupal MCP Connector](https://www.npmjs.com/package/drupal-mcp-connector)
nor [MCP Sentinel](https://www.drupal.org/project/mcp_sentinel).

## What gets recorded

For a Media type with a File source, select **3D model viewer** for the
source field on the active default display. Each insert, update or deletion
adds one record with the numeric Media and revision IDs. Two flags show
whether the revision is published and whether it is the default revision.
A draft can appear in the log before readers can see it.

The integration adds no permissions. It skips views, access checks and
file changes made outside a Media save. It sends no labels, descriptions
or file paths.

## Privacy and verification

Review retention and privacy before enabling the module. [Audit Chain](https://www.drupal.org/project/audit_chain)
records the account ID and request details, including the client IP address
and user agent when available. Check signing, encryption and scheduled
verification separately. If logging fails, the save can still succeed.
Monitor the `models_3d_audit_chain` log channel for these failures.

On a test site, edit one model and confirm that exactly one `models_3d`
record appears. View the model and edit an unrelated item. Neither action
should add a record to this channel. Verify the chain.

To stop recording changes, uninstall only `models_3d_audit_chain`.
Keep the base module and existing [Audit Chain](https://www.drupal.org/project/audit_chain) records.
