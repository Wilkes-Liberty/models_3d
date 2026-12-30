import '@kitware/vtk.js/Rendering/Profiles/Geometry.js';
import vtkActor from '@kitware/vtk.js/Rendering/Core/Actor.js';
import vtkMapper from '@kitware/vtk.js/Rendering/Core/Mapper.js';
import vtkRenderer from '@kitware/vtk.js/Rendering/Core/Renderer.js';
import vtkWindow from '@kitware/vtk.js/Rendering/Core/RenderWindow.js';
import vtkOpenGL from '@kitware/vtk.js/Rendering/OpenGL/RenderWindow.js';
import vtkSTL from '@kitware/vtk.js/IO/Geometry/STLReader.js';
import vtkOBJ from '@kitware/vtk.js/IO/Misc/OBJReader.js';

/**
 * Render a polygon surface on demand, without a second set of input handlers.
 */
export function createView(canvas, data, format, signal) {
  const reader = format === 'obj' ? vtkOBJ.newInstance() : vtkSTL.newInstance();
  const scene = vtkRenderer.newInstance({ background: [0.95, 0.96, 0.98] });
  const renderWindow = vtkWindow.newInstance();
  const gl = vtkOpenGL.newInstance({ canvas });
  const actor = vtkActor.newInstance();
  const mapper = vtkMapper.newInstance();
  signal.addEventListener(
    'abort',
    () => {
      renderWindow.removeView(gl);
      [gl, renderWindow, scene, actor, mapper, reader].forEach((item) =>
        item.delete(),
      );
    },
    { once: true },
  );
  if (format === 'obj') {
    reader.parseAsText(new TextDecoder().decode(data));
  } else {
    reader.parseAsArrayBuffer(data);
  }
  const surface = reader.getOutputData();
  if (!surface?.getNumberOfCells()) throw new Error('Empty surface');
  mapper.setInputData(surface);
  actor.setMapper(mapper);
  actor.getProperty().setColor(0.1, 0.52, 0.65);
  actor.setOrigin(...actor.getCenter());
  scene.addActor(actor);
  renderWindow.addRenderer(scene);
  renderWindow.addView(gl);
  scene.resetCamera();
  const camera = scene.getActiveCamera();
  const center = [...camera.getFocalPoint()];
  const distance = camera.getDistance();
  return (width, height, view) => {
    gl.setSize(width, height);
    actor.setOrientation((view.x * 180) / Math.PI, (view.y * 180) / Math.PI, 0);
    const x = center[0] + (view.pan * distance) / 3;
    const y = center[1] + (view.vertical * distance) / 3;
    camera.setFocalPoint(x, y, center[2]);
    camera.setPosition(x, y, center[2] + distance / view.zoom);
    scene.resetCameraClippingRange();
    renderWindow.render();
  };
}
