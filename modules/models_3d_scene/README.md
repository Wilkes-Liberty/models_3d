# Create and reuse a 3D scene

A scene is one revisioned Drupal Media item. Use it for an assembly whose
parts share a coordinate system. The block places the scene on a page.
Edit the Media item to update all its placements.

A museum can label the individual pieces of an artifact. A manufacturer
can illustrate how an enclosure fits together. A teacher can create
three views of a specimen and annotate a detail in each part. For a
single object, use the lighter 3D model Media type instead. Neither
workflow requires [Visualizations](https://www.drupal.org/project/visualizations)
or a remote service.

## Prepare the site

1. Install [3D Models](https://www.drupal.org/project/models_3d) and
   [build the viewer](../../README.md#install). Enable Media Library, the PHP ZIP
   extension and [Upload Guard](https://www.drupal.org/project/upload_guard).
   [Choose an import policy](#choose-how-to-check-scene-packages) and
   check that it is ready. Test with a small ZIP first.
2. Choose local private storage outside the web root, a
   [dedicated scene directory](#dedicated-scene-directory) or
   [private Amazon S3 storage](#private-amazon-s3-storage). Allow enough
   temporary space for scanning and repackaging. Run cron regularly to
   clean up unused temporary files. Align the web server, PHP and scanner
   limits with the packages your editors will use.
3. Enable **3D Model Scenes**. Give editors the appropriate Media create,
   edit and view permissions, **Import and assemble 3D scenes** and
   **View published 3D scenes**. Give **Export 3D scene packages** only to
   people who may take a copy of the geometry and settings. For access
   to source ZIPs, editors also need **Download original 3D source
   archives** and permission to update the Media item. The source may
   contain files that the viewer does not display.
4. Grant **View published 3D scenes** and ordinary Media access to the
   intended audience. Everyone who can view the scene can retrieve every
   part, even a hidden one. Remove restricted material before import.
   A private page alone cannot restrict a published Media item.

For models with a choice of shapes and editable components, enable
[3D Interactions](../models_3d_interactions/PROFILES.md). An authorized
administrator approves each inventory once. Editors can then upload the
unchanged ZIP. The scene editor selects the matching controls automatically.
Choose **Try interactive model** to check them before saving.

## Choose how to check scene packages

Live scanning remains the default. Sites using
[Upload Guard](https://www.drupal.org/project/upload_guard) 1.1 can
continue with their existing scanner. Upgrade to
[Upload Guard 1.2](https://www.drupal.org/project/upload_guard/releases/1.2.0)
or later before configuring a separate policy for scenes.

| Policy | When to use it | What editors can do |
| --- | --- | --- |
| **Live scanning** | An existing [ClamAV](https://www.drupal.org/project/clamav) service or [Antivirus](https://www.drupal.org/project/antivirus) provider is available. | Import a ZIP, assemble public models and export with permission. |
| **[On-demand scanning](https://git.drupalcode.org/project/upload_guard/-/blob/1.2.0/docs/on-demand.md)** | A local ClamAV executable and regularly updated signature database are available. | Use the same tools. A local scan runs for each package check. Allow time and memory for startup, scanning and ZIP processing. |
| **Approved ZIPs only** | A reviewer independently scanned the complete ZIP and its files and recorded a time-limited approval. | Upload the exact ZIP, adjust views, labels and controls and edit the text alternative. Drupal keeps those settings separate. Assembly and all ZIP downloads are disabled. |

An administrator with **Administer Upload Guard settings** can set the
maximum file size and check readiness at **Configuration → Media → Upload
Guard**. The 64 MiB scene limit also applies. Allow for the total size of
expanded files when setting the on-demand scanner limit.

For a separate scene policy, the deployment team configures
`$settings['upload_guard']['package_policies']['models_3d_scene']`
in `settings.php`. Use the
[Upload Guard setup guide](https://git.drupalcode.org/project/upload_guard/-/blob/1.2.0/docs/package-policies.md)
for the required scanner IDs, local paths or approval records. This option
requires **Explicit integrations only**. That choice disables automatic
Upload Guard checks during ordinary Drupal file validation across the site.
Review coverage for every other upload first. Keep the default scope when
the site needs automatic scanning.

A matching [interaction profile](../models_3d_interactions/PROFILES.md)
describes the parts and controls. It does not grant import approval. In
approved mode, ask the reviewer to verify the original ZIP, retain the
scan evidence and supply an approval for its SHA-256 digest. Recompressing
the same files can change the ZIP and invalidate the approval. Renew
approvals before expiry. An invalid policy or unavailable required scanner
blocks imports and package downloads. Rebuild caches after changing settings.

Check **Reports → Status report → 3D scene imports**. Preview an allowed
ZIP, save it and reopen the Media item. In approved mode, also confirm that
a changed ZIP is rejected and that no export links appear. Removing an
approval prevents a new import or republication of that archive. To withdraw
a published model from visitors, unpublish its Media item. You can use
the **Unpublish media** action in **Content → Media** without importing
the package again. Viewing existing geometry does not start a scan.

## Dedicated scene directory

By default, Drupal stores packages under `private://models-3d-scenes`.
Sites that use object storage for private files can give scenes their own
persistent local directory. Other uploads keep their existing settings.
An administrator with access to the server configures this option.

1. Provide a separate directory accessible to PHP and cron on every
   application server. Use the same shared, persistent filesystem and
   path on each server. Restrict access to the service accounts that
   need it. Keep the directory outside the web root and separate from
   public and private storage. Never serve it through a web alias or CDN.
2. Add the absolute, canonical directory path to the site's `settings.php`.
   Use an existing writable directory, without symlinks or a trailing slash.

   ```php
   $settings['models_3d_scene_path'] = '/mnt/site-3d-scenes';
   ```

3. Rebuild caches. Check **Reports → Status report**, then preview and
   save a small scene on a test site. Confirm the new package appears in
   that directory. Verify that an authorized reader can open the scene
   and that unpublishing the scene blocks new requests for its parts.

New packages use a hidden `models3d://` file scheme. The importer
checks the archive and its members under the same policy. Drupal manages
file usage and cleanup.
Only the scene routes can serve the parts and authorized exports. The
Files list provides no direct download for these packages.

An invalid setting stops new imports and exports that need a working
directory. Check the mount, permissions and path before retrying. Existing
packages keep their original storage scheme. Changing the setting never
moves them. Preserve access to both locations and back up each with the
database. If you relocate the dedicated directory, restore all its files
under the new path before reopening the site. Remove the setting only
after retiring or migrating every package that uses it. Before uninstalling,
allow cron to remove expired previews and check for unused dedicated
files. Drupal needs the module in order to remove those files safely.

## Private Amazon S3 storage

Use this option when several servers need the same archives and you
already have an S3 bucket. Editors keep using the same Media form.
Only scene packages use this setting. Other file fields keep their
current storage and permissions.

1. Install the [AWS SDK for PHP](https://packagist.org/packages/aws/aws-sdk-php)
   with `composer require 'aws/aws-sdk-php:^3.342'` if the site does not
   already have a compatible version. No Drupal storage module is required.
2. Reserve a private prefix for this site and environment. Exclude it from
   public bucket policies, file listings, download aliases and CDN routes.
   Give the web and cron roles `s3:GetObject`, `s3:PutObject` and
   `s3:DeleteObject` on that prefix only. Check key permissions if the
   bucket uses a customer-managed encryption key. Use the
   [SDK credential chain](https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/guide_credentials_default_chain.html).
   Keep credentials out of Drupal configuration and source control.
3. Have the deployment team set the bucket, region and prefix in
   `settings.php` on every server. Use a prefix without a leading or
   trailing slash. For example, a test site might use the following.

   ```php
   $settings['models_3d_scene_s3'] = [
     'bucket' => 'example-private-uploads',
     'region' => 'us-east-1',
     'prefix' => 'test/models-3d-scenes',
   ];
   ```

4. Keep PHP's temporary directory outside the web root on a filesystem
   that supports hard links and file locking. Run web and cron processes
   under the same user where possible. Allow local
   space for scanning, ZIP processing and up to four cached archives
   (256 MiB per site, server and operating system user) plus active requests. Protect this space
   like other private files.
5. Rebuild caches and check **Reports → Status report**. On a test site,
   preview a small ZIP, save it and reopen it from another server.
   Confirm that an unsigned request to the object fails and that an
   authorized reader can view the scene. Unpublish it and check that
   visitors lose access. Confirm that cron removes expired previews.

New files use `models3ds3://` when this setting is present. The importer
checks the package before storing it. Drupal checks access and verifies
the package before serving scene data. A missing object, changed content
or unavailable storage stops the operation. Check the setting, service
role and network access before retrying. The module never switches a
failed S3 upload to another location.

Existing archives keep their original URIs. Keep older storage available
for existing revisions, including the dedicated directory if configured.
Back up the database and objects together. Each registration is bound
to its bucket and key. Restore the original names when recovering data.
Changing the bucket or prefix makes earlier S3 files inaccessible. Remove the
setting only when no file or revision needs it. Check version retention
and replication policies when estimating storage or retiring a site.

## Build an assembly

1. Choose **Content → Media → Add media → 3D scene**. Give it a name
   you can find when placing it.
2. Choose a **Scene ZIP**. When your site allows assembly, you can
   instead search for published OBJ or STL models in local public
   storage. Select each suggestion before typing the next name. The scene
   copies the files. Editing or deleting an original model later leaves
   the scene unchanged.
3. Select **Preview parts**. Keep the tab open during inspection. Check
   the part count and expand any missing paths. A missing material or
   image may change the intended appearance. Ask the creator for the
   matching file and preview a new copy, or continue with part colors.
   The private preview expires after two hours.
   Select **Review scene** to check missing files, jump to the text
   alternative or explore suggestions. **Review file paths** opens the
   inventory when references are missing. Counts refer to references,
   so a single missing file may affect many parts.
4. In **Parts**, select a part by name or click it in the preview.
   Use **Edit part** to change its label, group, position, orientation,
   scale, color or opacity. **Live preview** updates with each change.
   **Compare original settings** shows the opening part settings at the
   same angle. Select **Return to my edits** to resume. Leave at least
   one part visible.
5. In **Suggestions**, try the front, side and top angles without saving
   them. Use **Restore angle** to return. Add all three if they help your
   audience, or use **Views & notes** to save a custom angle or annotation.
   If visitor controls are hidden, select **Show saved views** or **Show
   annotations**. With [3D Interactions](../models_3d_interactions/README.md)
   enabled, a standard scene with views or notes can also offer **Use
   guided exploration**. This suggestion leaves approved profiles alone.
   Use **Undo** or **Redo** to review the effect of a change. In
   **Viewer**, choose the controls available to visitors. A compatible
   interaction profile can add specialized controls on the saved page.
6. Write a **Text alternative** explaining what the assembly shows,
   where its parts are and what readers should learn. Follow your site's
   publishing workflow. Check the saved result with a visitor account.

### Preview a tour or shape editor

With [3D Interactions](../models_3d_interactions/README.md) enabled, open
**Viewer** and choose **Guided exploration and shape editing**. Select
**Try visitor tools** to check the experience before saving. Close the
preview to return to the editor. The preview discards visitor edits.

## Place, replace or move a scene

In Layout Builder, choose **Add block → 3D scene from Media**. Find the
published scene by name, add the block and save the layout. The layout
editor shows a placeholder. Open the page and select **View in 3D**.
For a Media reference field, allow the **3D scene** bundle, select the
saved item in Media Library and display the rendered Media entity.

Use **Replace the parts** on the full Media edit form to preview a different
assembly. Check the lists of new, changed and missing files and any
annotations the replacement would lose. Confirm the replacement only
after reviewing the new settings. Leaving without saving keeps the
previous scene intact.

With live or on-demand scanning and the required permissions,
**Download unchanged original (.zip)** returns the uploaded ZIP exactly
as it arrived, including its supporting files. **Export geometry and scene
settings (.zip)** creates a separate portable copy of the meshes and the
current scene.json. Scenes assembled from existing Media offer **Export
scene (.zip)**. Both portable exports include labels, views, annotations,
controls, the profile ID and text alternative. They exclude source
companions, the Media name, grants, revision history and interaction code.

A receiving site needs its own import policy and the same profile module for
specialized interactions. If a profile is unavailable, restore the module
or explicitly accept a different viewer. Unpublishing removes access
through scene placements and delivery routes. It cannot recall copies.

## Prepare the ZIP

Use a standard unencrypted ZIP with regular OBJ and STL files. Use relative
names such as housing/body.obj. Keep the folder structure when an
interaction profile requires it. Keep an unchanged source copy.
The editor inventories MTL files, PNG and JPEG images and reports missing
local paths referenced by OBJ and MTL files. Supporting files stay in the
private original. The viewer uses part colors and never fetches external
materials. Ordinary scene ZIPs cannot contain scripts, hidden system
files, links or nested archives. Use a single-file model for a self-contained GLB.

Allow up to 95 parts and 96 entries including explicit folders and the
optional root scene.json. The limits are 64 MiB compressed, 96 MiB expanded,
1 MiB of metadata, a 100 to 1 expansion ratio per entry and one million
triangles in total. Site limits can be lower. A scene can have 12 views
and 24 annotations. Geometry and settings are validated again on save.

## Preserve a reviewed application archive

For an archive that includes an application, ask the model owner for an
[interaction profile](../models_3d_interactions/PROFILES.md) describing
the geometry. Approve its digest and inventory in Drupal. The viewer uses
the approved files and controls. For a different interface, developers
can use the [interaction profile hook](models_3d_scene.api.php). A reviewed source
may have up to 256 entries, including folders. The site checks the
ZIP and each nonempty file under the selected policy. Empty supporting files are reported. Every
nonempty OBJ and STL must match the inventory and pass validation. The
site provides any additional controls. Uploaded code never runs.

Changing even one byte requires a new review to use that profile. Verify
rights to redistribute each part before publication. When export is allowed,
keep both exports to move the source and edited settings to a second site.

## Operations

Back up the Drupal database, including the models_3d_scene key-value
collection, and private files together. Restore them together and check a
placement. For migration between unrelated sites, use export and import if allowed.
Copying the ZIP into private storage alone does not create a reviewed item.

Use [hook_models_3d_scene_profiles()](models_3d_scene.api.php) to register
a trusted interaction profile. Match the exact supported files and hashes.
Attach scripts through Drupal libraries. Keep credentials and service
authorization on the server. An uploaded package cannot install a profile.
