# Create and reuse a 3D scene

A scene is one revisioned Drupal Media item. Use it for an assembly whose
parts share a coordinate system. The block places the scene on a page.
Edit the Media item to update all its placements.

## Prepare the site

1. Install [3D Models](https://www.drupal.org/project/models_3d) and
   [build the viewer](../../README.md#install). Enable Media Library, the PHP ZIP
   extension and [Upload Guard](https://www.drupal.org/project/upload_guard).
   Configure a scanner and check that it is ready. Test with a small ZIP first.
2. Set a local private file directory outside the web root. Allow enough
   temporary storage for scanning and repackaging. Run cron regularly to
   clean up unused temporary files. Align the web server, PHP and scanner
   limits with the packages your editors will use.
3. Enable **3D Model Scenes**. Give editors the appropriate Media create,
   edit and view permissions, **Import and assemble 3D scenes** and
   **View published 3D scenes**. Give **Export 3D scene packages** only to
   people allowed to take a copy of all the files.
4. Grant **View published 3D scenes** and ordinary Media access to the
   intended audience. Everyone who can view the scene can retrieve every
   part, even a hidden one. Remove restricted material before import.
   A private page alone cannot restrict a published Media item.

## Build an assembly

1. Choose **Content → Media → Add media → 3D scene**. Give it a name
   you can find when placing it.
2. Choose a **Scene ZIP** or search for published OBJ or STL models in
   local public storage. Select each suggestion before typing the next
   name. The scene copies the files. Editing or deleting an original
   model later leaves the scene unchanged.
3. Select **Preview parts**. Keep the tab open during scanning. Check
   the number of parts. Your private preview expires after two hours.
4. In **Parts**, select a part by name or click it in the preview.
   Use **Edit part** to change its label, group, position, orientation,
   scale, color or opacity. Leave at least one part visible.
5. In **Views & notes**, name a camera view or annotate a part. In
   **Viewer**, choose the controls available to visitors. A compatible
   interaction profile can add specialized controls on the saved page.
6. Write a **Text alternative** explaining what the assembly shows,
   where its parts are and what readers should learn. Follow your site's
   publishing workflow. Check the saved result with a visitor account.

## Place, replace or move a scene

In Layout Builder, choose **Add block → 3D scene from Media**. Find the
published scene by name, add the block and save the layout. The layout
editor shows a placeholder. Open the page and select **View in 3D**.
For a Media reference field, allow the **3D scene** bundle, select the
saved item in Media Library and display the rendered Media entity.

Use **Replace the parts** on the full Media edit form to preview a different
assembly. Starting with raw geometry creates fresh settings. To keep your
settings, use **Export scene (.zip)** on the saved page and import the
result. The ZIP contains the meshes and a version 1 scene.json with part
settings, views, notes, controls, profile ID and text alternative. It
excludes the Media name, grants, revision history and interaction code.

A receiving site needs its own scanner and the same profile module for
specialized interactions. If a profile is unavailable, restore the module
or explicitly accept a different viewer. Unpublishing removes access
through scene placements and delivery routes. It cannot recall copies.

## Prepare the ZIP

Use a standard unencrypted ZIP with regular OBJ and STL files. Use relative
names such as housing/body.obj. Keep the folder structure when an
interaction profile requires it. Remove hidden system files, material
libraries, textures, scripts, links and nested archives. The editor never
fetches external materials. Use a single-file model for a self-contained GLB.

Allow up to 95 parts and 96 entries including explicit folders and the
optional root scene.json. The limits are 64 MiB compressed, 96 MiB expanded,
1 MiB of metadata, a 100 to 1 expansion ratio per entry and one million
triangles in total. Site limits can be lower. A scene can have 12 views
and 24 annotations. Geometry and settings are validated again on save.

## Operations

Back up the Drupal database, including the models_3d_scene key-value
collection, and private files together. Restore them together and check a
placement. For migration between unrelated sites use export and import.
Copying the ZIP into private storage alone does not create a reviewed item.

Use [hook_models_3d_scene_profiles()](models_3d_scene.api.php) to register
a trusted interaction profile. Match the exact supported files and hashes.
Attach scripts through Drupal libraries. Keep credentials and service
authorization on the server. An uploaded package cannot install a profile.
