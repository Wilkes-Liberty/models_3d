import { Engine } from '@babylonjs/core/Engines/engine.js';
import { Scene } from '@babylonjs/core/scene.js';
import { Vector3 } from '@babylonjs/core/Maths/math.vector.js';
import { Color3, Color4 } from '@babylonjs/core/Maths/math.color.js';
import { FreeCamera } from '@babylonjs/core/Cameras/freeCamera.js';
import { HemisphericLight } from '@babylonjs/core/Lights/hemisphericLight.js';
import { StandardMaterial } from '@babylonjs/core/Materials/standardMaterial.js';
import { TransformNode } from '@babylonjs/core/Meshes/transformNode.js';
import { OBJFileLoader } from '@babylonjs/loaders/OBJ/objFileLoader.pure.js';
import { STLFileLoader } from '@babylonjs/loaders/STL/stlFileLoader.pure.js';

// Keep model axes consistent with the original coordinates.
STLFileLoader.DO_NOT_ALTER_FILE_COORDINATES = true;

/**
 * Loads one local mesh without resolving material files or remote textures.
 */
export async function createView(canvas, data, format, signal) {
  const engine = new Engine(canvas, true, { canvasTabIndex: -1, audioEngine: false });
  const scene = new Scene(engine);
  // Keep the canvas out of the tab order and retain page scrolling on touch.
  scene.detachControl();
  canvas.style.touchAction = 'pan-y';
  signal.addEventListener(
    'abort',
    () => {
      scene.dispose();
      engine.dispose();
    },
    { once: true },
  );
  scene.useRightHandedSystem = true;
  scene.clearColor = new Color4(0.945, 0.953, 0.965, 1);
  const camera = new FreeCamera('camera', new Vector3(0, 0, 3), scene);
  camera.setTarget(Vector3.Zero());
  camera.minZ = 0.01;
  camera.fov = Math.PI / 4;
  const light = new HemisphericLight('light', new Vector3(1, 1, 1), scene);
  light.groundColor = new Color3(0.28, 0.32, 0.45);
  const surface = new StandardMaterial('surface', scene);
  surface.backFaceCulling = false;
  surface.twoSidedLighting = true;
  surface.diffuseColor = new Color3(0.17, 0.53, 0.73);

  if (format === 'obj') {
    const loader = new OBJFileLoader({
      skipMaterials: true,
      computeNormals: true,
    });
    await loader.importMeshAsync(
      null,
      scene,
      new TextDecoder().decode(data),
      '',
    );
  } else {
    const loader = new STLFileLoader();
    if (!loader.importMesh(null, scene, data, '', [])) {
      throw new Error('Invalid STL file');
    }
  }
  signal.throwIfAborted();
  const pivot = new TransformNode('pivot', scene);
  const model = new TransformNode('model', scene);
  scene.meshes.forEach((mesh) => {
    mesh.material = surface;
    mesh.parent = model;
  });
  const { min, max } = model.getHierarchyBoundingVectors();
  const radius = Vector3.Distance(min, max) / 2;
  if (!scene.meshes.length || !Number.isFinite(radius) || radius <= 0) {
    throw new Error('Invalid model bounds');
  }
  model.position.copyFrom(min.add(max).scale(-0.5));
  model.parent = pivot;
  pivot.scaling.setAll(1 / radius);
  await scene.whenReadyAsync();
  return (width, height, view) => {
    engine.setSize(width, height);
    pivot.rotation.set(view.x, view.y, 0);
    camera.position.set(view.pan, view.vertical, 3 / view.zoom);
    scene.render();
  };
}
