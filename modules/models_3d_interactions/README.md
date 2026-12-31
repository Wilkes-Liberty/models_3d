# 3D Interactions

Use a guided tour to walk visitors around a sculpture, or let them adjust
the fit of a lid on an enclosure. Both use the same scene editor. You can
start with one OBJ, several STL files or a mix of the two.

## Set up the site

Enable **3D Interactions** (`models_3d_interactions`) after setting up
[3D Model Scenes](../models_3d_scene/README.md#prepare-the-site). It uses
the same [import policy](../models_3d_scene/README.md#choose-how-to-check-scene-packages),
private storage, viewer assets and Media permissions.
Guided tours and corner editing need no extra permissions or external
service. Enabling the module leaves existing scenes and profiles unchanged.

For interchangeable bases, shape sliders and a grid editor, follow the
[composite profile guide](PROFILES.md). It includes a working example,
the **Approve 3D interaction profiles** permission and instructions for
reviewing an inventory separately from its ZIP.

## Create a tour

1. [Build an assembly](../models_3d_scene/README.md#build-an-assembly)
   or edit an existing 3D scene. Name the parts so visitors can identify
   them without relying on color.
2. In **Views & notes**, save the angles you want to show. Add annotations
   for details worth examining. The tour visits saved views in order and
   then steps through annotations. You can also offer shape editing alone.
3. In **Viewer**, choose **Guided exploration and shape editing** under
   **Interaction profile**. Check which visitor controls are available.
   The tour skips disabled sections and appears only if a step remains.
4. Select **Try visitor tools**. Use **Next step** and **Previous step**.
   Open **Reshape** and choose a visible part. Drag the numbered handle or
   choose a control point and use the arrow keys on the X, Y and Z sliders.
   Check the result from another angle.
5. Close the preview. Your editor settings are unchanged. Complete the
   text alternative, save the Media item and check it on the page with
   the intended visitor permissions.

## What visitors can change

On a narrow screen, open **View controls** for zoom, camera settings and
the cross section if enabled. Close it to keep the model and sliders in view.

Each part has eight control points at the corners of its bounding box.
Moving a corner also moves nearby vertices. The sliders measure distance
as a percentage of the part’s longest side. **Whole part settings** adjusts
rotation and opacity. When several parts are visible, visitors can also
shift and resize one relative to the others. The camera fits the assembly
automatically.

**Undo edit**, **Redo edit** and **Reset part** apply to the selected part.
Changes stay within that viewer. Reloading restores the published scene.
Visitors cannot save edits to Media or alter a source file through these
controls. Hiding a part does not restrict access to its file.

To remove the tools from one scene, choose **Interactive scene** and save.
If you disable the module, the standard viewer remains available. Recheck
the selected profile before saving a scene while its provider is disabled.
