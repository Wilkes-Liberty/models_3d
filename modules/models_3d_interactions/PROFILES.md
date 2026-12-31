# Create and approve an interaction profile

A profile describes how to assemble and operate a model. For example, a
visitor can switch between two enclosure designs, stretch a shell to a
specific length and adjust the shape of an insert. A site builder can
set this up in Drupal using the model owner's ZIP and a separate JSON
inventory.

## Choose a viewer

| What visitors need | What to choose under **Viewer** | What to supply |
| --- | --- | --- |
| Rotate an assembly, inspect parts, follow annotations or open saved views | **Interactive scene** in [3D Model Scenes](../models_3d_scene/README.md) | OBJ or STL parts, or a standard scene ZIP |
| Take a guided tour or reshape a visible part by moving its corners | **Guided exploration and shape editing** in [3D Interactions](README.md#create-a-tour) | The same scene, with saved views or notes for tour steps |
| Switch between interchangeable base models, adjust shape controls or reshape components with a grid | The title of an approved composite profile | A matching OBJ package and a reviewed version 2 inventory |

A **variant** is a base model and its alternative shapes. A **target** is
the shape the base approaches as the visitor moves a slider. An **editable
part** is a separate piece that the visitor can reshape independently.
Choose a composite profile when these relationships matter to the model.

## Try a complete example

On a development machine, open the `modules/models_3d_interactions`
directory inside [3D Models](https://www.drupal.org/project/models_3d).
Use PHP with ZIP and mbstring enabled. Give the
[example generator](tests/fixtures/create-example.php) a new directory
outside the web root.

```sh
php tests/fixtures/create-example.php "$HOME/interaction-example"
```

The command creates `shapes.zip` and `shapes.json` and prints the ZIP's
SHA-256 digest. Use the pair from the same run. The example has two
shells with controls for flare and length, plus three inserts. You can
try it without a generation service or a second scene.

## Approve the files

1. Follow the [scene setup instructions](../models_3d_scene/README.md#prepare-the-site).
   Confirm private storage, the [local viewer assets](../../README.md#install)
   and a working [Upload Guard](https://www.drupal.org/project/upload_guard)
   [import policy](../models_3d_scene/README.md#choose-how-to-check-scene-packages). Enable **3D Interactions**. New installations have no approved
   inventories.
2. Grant **Approve 3D interaction profiles** only to administrators who
   can authorize a source archive. An editor who imports a previously
   approved ZIP needs the scene permissions, without approval privileges.
3. Obtain the inventory from a trusted source independently of the ZIP.
   Confirm permission to serve every mesh, including hidden alternatives.
   Check export rights for the entire archive before granting export access.
   Compare the file's SHA-256 digest with both the inventory's `archive`
   value and a digest confirmed by the owner. On macOS, for example, run
   `shasum -a 256 "$HOME/interaction-example/shapes.zip"`.
4. Open **Configuration → Media → 3D interaction profiles**
   (`/admin/config/media/models-3d/interactions`). Under **Reviewed
   inventory (JSON)** choose `shapes.json`. Confirm your review and save.
   Check the approved digest, names of the variants and editable parts,
   and the shape controls.

An interaction profile identifies one exact ZIP. If the site accepts
only independently scanned ZIPs, obtain separate import approval for that
file. Drupal applies the import policy and checks the names, sizes and
hashes of the listed meshes. The viewer runs locally installed code. Supporting files
stay in the private original, and scripts in the ZIP never run.

## Build and check the scene

1. Select **Content → Media → Add media → 3D scene**. Enter a name,
   choose `shapes.zip` under **Scene ZIP** and select **Preview parts**.
   The example should have nine meshes. Check any warnings about missing
   materials or empty files with the model owner.
2. Under **Viewer**, confirm that **Practice with geometric shapes** is
   the selected interaction profile. Choose **Try interactive model**
   to test the controls, then **Close preview** to return to the editor.
   The preview never contacts a generation service. Add a text alternative,
   save and [place the published scene](../models_3d_scene/README.md#place-replace-or-move-a-scene).
3. Open the saved page with the intended visitor permissions. Choose
   **Explore the enclosure**. Switch between **Round** and **Square**,
   then adjust **Flare** and **Length**. Open **Parts → Edit parts**,
   move a control point and undo the change. Reload the page to verify
   that visitor edits leave the published Media item unchanged.
4. Use **View in 3D** to inspect the standard scene, including alternative
   meshes. Hidden files are still available to viewers with scene access.

## Prepare a version 2 inventory

Start with the generated `shapes.json` as a complete example. Use a UTF-8
JSON object of at most 128 KiB. Include every field below. Use plain text
without markup, control characters or URLs. The inventory is stored in
Drupal configuration. Keep credentials and personal information out of it.

| Field | Value |
| --- | --- |
| `version` | Integer `2` |
| `title`, `notes` | A title of up to 80 characters and source notes of up to 2,000 characters. Notes can be empty. |
| `archive`, `entries` | Lowercase SHA-256 of the entire ZIP and its total entry count, including explicit directory entries. Reviewed archives allow up to 256 entries. |
| `prefix` | The common folder ending in `/`, or `""` for the ZIP root. |
| `files` | Object keyed by relative OBJ path below the prefix. Each value contains the uncompressed `size` in bytes, lowercase `sha256` of the uncompressed file, `label` and `group`. Both names must be 1–80 characters. Include every nonempty mesh, up to 95. |
| `position`, `rotation` | Three numbers each in X, Y, Z order for aligning the editable parts to the base. Use model units (±1,000,000) and degrees (±360). |
| `variants` | A list of one or more objects containing a `label` and a `files` list. Put the base OBJ first, followed by one target per control in `morphs` order. The viewer starts with the first variant. |
| `morphs` | A list of slider definitions. Use `[]` for fixed variants. Each variant must use the same control order. |
| `parts` | One or more pairs of relative OBJ path and integer triangle count, in the order shown in the editor. Use 1–100,000 triangles per editable part. |
| `detail` | Use `[]` or supply one object per editable part in the same order. Each needs `file`, `size`, `sha256` and `triangles` for the matching high-resolution OBJ in a separate scene. |
| `text` | An object with up to 128 caption overrides. Use `{}` for the viewer defaults. Each key starts with a lowercase letter and contains letters, digits or underscores. Each value can contain up to 2,000 characters. |

Use a distinct listed file for every base, target and editable part.
Additional meshes remain available in the standard scene. Keep ZIP paths
relative and case-sensitive. The full path can have up to eight components
and 240 bytes. The [archive limits](../models_3d_scene/README.md#prepare-the-zip)
still apply to file size, expansion ratio and total geometry.

### Set up the shape controls

Export every target with the same triangle and vertex order as its base.
A target that has the same number of vertices in a different order can
distort the model. Check the minimum, maximum and starting position of
each slider on every variant. The example uses the following controls.

```json
[
  {"label":"Flare","min":0,"max":100,"initial":25,"unit":"%","blend":true},
  {"label":"Length","min":10,"max":25,"initial":15,"unit":"mm","blend":false}
]
```

Use a label of 1–80 characters. Set `unit` to the display unit or an
empty string. Use signed 32-bit integers for the limits and starting
value. The minimum must be below the maximum and the starting value
must fall within the range. Blended controls share a total of 100 and
each uses the range 0–100. Independent sliders use their own ranges.

Use `text` to adapt instructions to the model. For example,
`{"launch":"Explore the enclosure","parts":"Inserts"}` changes the launch
button and parts tab. The [viewer template](templates/models-3d-composite.html.twig)
shows the available caption keys and default wording. Keep the instructions
consistent with the actual controls and any enabled service.

## Optional connections and changes

- **More detail.** Import the additional OBJ package as a separate,
  published 3D scene. Select it under **Additional high-resolution scene**
  on the profile and save. Drupal checks every part against `detail`.
  Visitors must have access to both scenes to use the extra resolution.
  The original parts remain available if the second scene is unavailable.
- **Surface generation.** Follow the [3D Model Generation guide](../models_3d_generation/README.md).
  Configure and authorize a compatible service before checking **Offer
  surface generation and STL export**. This option starts off. Test
  accounts with and without permission using synthetic data.
- **New interaction types.** Developers can register different behavior
  through the [scene profile hook](../models_3d_scene/models_3d_scene.api.php).
  Keep executable logic and service endpoints out of the inventory.
- **Changes to the source.** Repacking changes the ZIP digest. Review
  the new files and approve a new inventory. To retire a profile, choose
  **Withdraw this approval** and save. Existing Media keeps its geometry
  and falls back to the standard viewer. Check affected placements after
  a change. Withdrawing a profile does not unpublish content.
