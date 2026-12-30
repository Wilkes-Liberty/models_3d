# 3D Anatomy

A teaching collection can pair a reviewed respiratory model with native
controls for face variants, cutaways and six-part airway editing. The
model is a [3D scene](../models_3d_scene/README.md) in Media. A site builder
can approve its data file in Drupal and reuse the scene in Layout Builder.
Each visitor has a private working copy in the browser. Leaving the page
discards the visitor's edits. Editing the Media item updates its placements.

The viewer implements a specific arrangement of anatomical parts. A ZIP
of unrelated models can use the standard scene viewer. A complete web
application with its own executable interface needs a separate review.
See the [Visualizations application guide](https://git.drupalcode.org/project/visualizations/-/blob/1.x/modules/visualizations_app/README.md).

## Set up the viewer

1. Install [3D Models](https://www.drupal.org/project/models_3d) on Drupal
   10.3 or later in the 10.x series, or Drupal 11. Follow the
   [local build instructions](../../README.md#install). Rebuild after an
   upgrade so the local viewer includes OrbitControls, TransformControls
   and STLExporter. No remote JavaScript is required.
2. Follow the [scene prerequisites](../models_3d_scene/README.md#prepare-the-site)
   for Media Library, ZIP, private files, [Upload Guard](https://www.drupal.org/project/upload_guard)
   and a working scanner. Review the scanner's effect on other upload forms
   before enabling it. Enable **3D Anatomy** under Extend. No profiles
   are approved by default.
3. Grant **Approve 3D anatomy source archives** only to people authorized
   to approve the original files. Obtain the JSON inventory separately
   from a trusted model owner. Confirm the ZIP's SHA-256 digest with that
   owner and establish permission to serve every listed part.
4. Under **Configuration → Media → 3D anatomy profiles**, choose the JSON
   file, confirm the review and save. Check the displayed title, part
   count and digest. You can withdraw an approval on this screen.
5. As a scene editor, go to **Content → Media → Add media → 3D scene**.
   Enter a name and select the unchanged ZIP. Choose **Preview parts**.
   Review the component list and any missing materials or empty files.
   Select the named interaction profile under **Viewer**, add a text
   alternative and save. Publish only when access and content are approved.
6. Place **Media → 3D scene from Media** on a page, select the published
   scene by name and save the layout. Open the saved page and select
   **Launch respiratory model**. The standard **View in 3D** control also
   lets readers explore alternate parts outside the guided interaction.

The scanned archive stays in private storage. Only the reviewed geometry
is served through the scene's access checks. All authorized viewers can
read hidden parts. Access to the unchanged ZIP additionally requires
Media update access, **Export 3D scene packages** and **Download original
3D source archives**. Withdrawing a profile removes its controls and
keeps the standard scene. To withdraw the content, unpublish the Media.

## Try the viewer with sample shapes

You can practice the approval and placement steps without real model
files or a generation service. On a workstation with PHP CLI, ZIP and
mbstring, open the `modules/models_3d_anatomy` directory and run the
[offline example generator](tests/fixtures/create-example.php). Choose
a new output directory outside the web root.

```sh
php tests/fixtures/create-example.php "$HOME/3d-practice"
```

On a test site, follow steps 1–3 above. In step 4 approve `shapes.json`
and compare the displayed digest with the one printed by the command.
In step 5 upload the matching `shapes.zip` unchanged. Expect 30 parts
and the **Practice with geometric shapes** profile. For a text alternative,
try “A diamond-shaped shell surrounds six smaller shapes in two columns.”
Save and place the scene as in step 6.

Choose **Upper airway** and **Inspect the six parts**. Select **Review
model**, then increase **Face transparency** to see the shapes inside
the shell. Return to **Upper airway**, select **Edit upper airway** and
try moving a point and undoing the change. The four outer shells each
have five shape variations. The labels demonstrate the controls and have
no anatomical meaning in this example. Leave generation off for this scene.

## Explore and edit

Drag to turn the model, scroll to zoom or use the camera buttons.
**Autorotate** spins the scene independently. Turning off **Drag and zoom**
reveals a recovery button below the model. Face transparency and cutaway
settings only change the view.

Choose **Upper airway** to inspect the parts. Choose **Edit upper airway**
to isolate one part, select points and move the arrows. Keyboard users
can select points from the list, enter coordinates and choose **Move
points**. Hiding the arrows keeps the points selected. Undo and redo
retain up to 20 changes on the current grid. Switching parts, grid or
resolution starts a new history. The summary compares all six shapes to
the originals. A click without movement keeps redo available.

## Optional detail and generation

The original scene works independently. To offer more detail, import a
second ZIP containing the six reviewed high-resolution OBJ files as its
own scene. On the profile settings page, select this published scene in
**Additional high-resolution scene**. Drupal checks its full inventory
and each viewer's access. If it is withdrawn or inaccessible, only the
original set is offered. The original ZIP never changes.

[3D Model Generation](../models_3d_generation/README.md) adds optional
lower airway generation and STL export. Configure the approved provider
and permissions first. Select **Offer lower airway generation and STL
export** on the relevant profile and save. Both switches start off.
Without authorization visitors can review the model without entering
measurements. With authorization, use synthetic inputs to test the
service and verify the combined surface with a subject specialist.
The export includes the selected upper airway and generated lower
surface. It excludes the face. A successful download does not establish
scientific accuracy.

## Inventory format for model providers

Use a separate UTF-8 JSON object of at most 128 KiB. The approved data
is stored in Drupal configuration. Do not include secrets, personal
data or restricted file names. The form rejects unknown keys. See the
[synthetic inventory fixture](tests/src/Fixtures/ReviewedInventory.php)
for a complete structure.

| Field | Contents |
|---|---|
| `version`, `title`, `notes` | Integer 1, a plain title of up to 80 characters, and a plain note of up to 2,000 characters, which may be empty. |
| `archive`, `prefix`, `entries` | Lowercase SHA-256 of the entire ZIP, a relative folder ending in a slash or an empty string, and the total entry count including folders. Up to 256 entries. |
| `files` | Object keyed by relative OBJ path under the prefix. Each value has `size` in bytes, `sha256`, `label` and `group`. List every nonempty mesh, up to 95 parts. |
| `position`, `rotation` | Three numbers each, in X, Y, Z order. Use model units and degrees respectively. |
| `faces` | Four keys, `male-closed`, `female-closed`, `male-open` and `female-open`. Each lists six compatible OBJ paths in order. Supply the base, African, East Asian, European, South Asian and older age targets. All must share the base vertex order. |
| `parts` | Six pairs of OBJ path and triangle count in left nasal, right nasal, pharynx, oral cavity, larynx and trachea order. The 30 target and airway paths must be distinct. |
| `detail` | Empty list or six objects with `file`, `size`, `sha256` and `triangles` for the supplemental scene in the same order. |

A changed source needs fresh approval. Configuration never installs a
script, designates a remote service or bypasses scanning. Keep the
approved inventory with the site's configuration, separate from the
content archive. When transferring a scene, also transfer its profile
and any supplemental Media item with the same UUID.
