(function modelsViewer(Drupal, once, settings) {
  const viewers = new WeakMap();
  // Each renderer returns a draw function with the same camera controls.
  async function threeView(canvas, data, format, signal) {
    const path = settings.models3dPath;
    const [THREE, loader] = await Promise.all([
      import(`${path}three.js`),
      import(path + (format === 'obj' ? 'OBJLoader.js' : 'STLLoader.js')),
    ]);
    signal.throwIfAborted();
    const renderer = new THREE.WebGLRenderer({ canvas, antialias: true });
    const scene = new THREE.Scene();
    const camera = new THREE.PerspectiveCamera(45, 1, 0.01, 100);
    const surface = new THREE.MeshNormalMaterial({
      side: THREE.DoubleSide,
    });

    signal.addEventListener('abort', () => {
      scene.traverse((node) => node.geometry?.dispose());
      surface.dispose();

      renderer.dispose();
    });
    const model =
      format === 'obj'
        ? new loader.OBJLoader().parse(new TextDecoder().decode(data))
        : new THREE.Mesh(new loader.STLLoader().parse(data), surface);
    model.traverse((node) => {
      if (node.isMesh && node.material !== surface) {
        [node.material].flat().forEach((material) => material.dispose());
        node.material = surface;
      }
    });
    const sphere = new THREE.Box3()
      .setFromObject(model)
      .getBoundingSphere(new THREE.Sphere());
    if (!Number.isFinite(sphere.radius) || sphere.radius <= 0) {
      throw new Error('Invalid model bounds');
    }
    model.position.copy(sphere.center).negate();
    const pivot = new THREE.Group();
    pivot.add(model);
    pivot.scale.setScalar(1 / sphere.radius);
    scene.add(pivot);
    scene.background = new THREE.Color(0xf1f3f6);

    return (width, height, view) => {
      pivot.rotation.set(view.x, view.y, 0);
      renderer.setSize(width, height, false);
      camera.aspect = width / height;
      camera.position.z = 3 / view.zoom;
      camera.position.x = view.pan;
      camera.updateProjectionMatrix();
      renderer.render(scene, camera);
    };
  }
  async function googleView(element, source, root, modulePath, signal) {
    if (!customElements.get('model-viewer')) {
      if (!modulePath) throw new Error('Missing local viewer');
      await import(modulePath);
    }
    signal.throwIfAborted();
    const blob = await Drupal.models3dBlob(source, root.dataset.format, signal);
    element.style.height = 'min(75vw, 480px)';
    element.alt = root.getAttribute('aria-label');
    element.loading = 'eager';
    element.interactionPrompt = 'none';
    await new Promise((resolve, reject) => {
      element.addEventListener('load', resolve, { once: true, signal });
      element.addEventListener('error', reject, { once: true, signal });
      signal.addEventListener('abort', reject, { once: true });
      element.src = blob;
    });
    const orbit = element.getCameraOrbit();
    const target = element.getCameraTarget();
    return (width, height, view) => {
      const phi = Math.max(0.01, Math.min(Math.PI - 0.01, orbit.phi + view.x));
      element.cameraOrbit = [
        `${orbit.theta - view.y}rad`,
        `${phi}rad`,
        `${orbit.radius / view.zoom}m`,
      ].join(' ');
      element.cameraTarget = [
        target.x + (view.pan * orbit.radius) / 3,
        target.y,
        target.z,
      ]
        .map((v) => `${v}m`)
        .join(' ');
      element.jumpCameraToGoal();
    };
  }

  function attachViewer(root) {
    const lifetime = new AbortController();
    viewers.set(root, lifetime);
    const panel = document.createElement('div');
    root.insertBefore(panel, root.querySelector('.models-3d__download'));
    lifetime.signal.addEventListener('abort', () => panel.remove());
    const status = document.createElement('p');
    status.setAttribute('role', 'status');
    panel.append(status);
    const button = (label, action) => {
      const control = document.createElement('button');
      control.type = 'button';
      control.className = root.dataset.buttonClass || 'button';
      control.textContent = label;
      control.addEventListener('click', action);
      panel.append(control);
      return control;
    };
    const start = button(Drupal.t('View in 3D'), async () => {
      if (start.dataset.busy) {
        return;
      }
      const attempt = new AbortController();
      lifetime.signal.addEventListener('abort', () => attempt.abort(), {
        once: true,
      });
      start.setAttribute('aria-disabled', 'true');
      start.dataset.busy = 'true';
      status.textContent = Drupal.t('Loading model…');
      try {
        const engine = root.dataset.renderer;
        const source = root.querySelector('.models-3d__download').href;
        const modulePath = settings.models3dEngines?.[engine];
        const canvas = document.createElement(
          engine === 'google' ? 'model-viewer' : 'canvas',
        );
        attempt.signal.addEventListener('abort', () => canvas.remove());
        canvas.style.width = '100%';
        canvas.style.display = 'block';
        panel.insertBefore(canvas, start);
        let render;
        if (engine === 'google') {
          render = await googleView(
            canvas,
            source,
            root,
            modulePath,
            attempt.signal,
          );
        } else {
          canvas.setAttribute('aria-hidden', 'true');
          const [createView, response] = await Promise.all([
            modulePath
              ? import(modulePath).then((module) => module.createView)
              : threeView,
            fetch(source, {
              signal: attempt.signal,
              mode: 'same-origin',
              redirect: 'error',
            }),
          ]);
          if (
            !response.ok ||
            Number(response.headers.get('Content-Length')) > 134217728
          ) {
            throw new Error('Invalid model response');
          }
          const data = await response.arrayBuffer();
          lifetime.signal.throwIfAborted();
          if (!data.byteLength || data.byteLength > 134217728) {
            throw new Error('Invalid model size');
          }
          render = await createView(
            canvas,
            data,
            root.dataset.format,
            attempt.signal,
          );
        }
        attempt.signal.throwIfAborted();
        const view = { x: 0, y: 0, zoom: 1, pan: 0 };
        const draw = () => {
          const width = Math.max(1, panel.clientWidth);
          render(width, Math.min(width, 480), view);
        };
        const observer = new ResizeObserver(draw);
        attempt.signal.addEventListener('abort', () => observer.disconnect());
        observer.observe(panel);
        draw();
        const moveFocus = document.activeElement === start;
        start.hidden = true;
        const rotate = (axis, angle) => () => {
          view[axis] += angle;
          draw();
        };
        const left = button(Drupal.t('Rotate left'), rotate('y', -0.25));
        button(Drupal.t('Rotate right'), rotate('y', 0.25));
        button(Drupal.t('Tilt up'), rotate('x', -0.25));
        button(Drupal.t('Tilt down'), rotate('x', 0.25));
        button(Drupal.t('Zoom in'), () => {
          view.zoom = Math.min(2, view.zoom * 1.2);
          draw();
        });
        button(Drupal.t('Zoom out'), () => {
          view.zoom = Math.max(0.5, view.zoom / 1.2);
          draw();
        });
        button(Drupal.t('Pan left'), () => {
          view.pan = Math.max(-0.75, view.pan - 0.15);
          draw();
        });
        button(Drupal.t('Pan right'), () => {
          view.pan = Math.min(0.75, view.pan + 0.15);
          draw();
        });
        button(Drupal.t('Reset view'), () => {
          view.x = 0;
          view.y = 0;
          view.zoom = 1;
          view.pan = 0;
          draw();
        });
        status.textContent = Drupal.t(
          'Model ready. Use the buttons to change the view.',
        );
        if (moveFocus) {
          left.focus();
        }
      } catch {
        attempt.abort();
        if (lifetime.signal.aborted) {
          return;
        }
        status.textContent = Drupal.t(
          'The 3D preview is unavailable. You can still read the description or download the file.',
        );
        start.removeAttribute('aria-disabled');
        delete start.dataset.busy;
      }
    });
    if (root.dataset.loading === 'immediate') {
      start.click();
    }
  }
  Drupal.behaviors.models3d = {
    attach(context) {
      once('models-3d', '.models-3d', context).forEach(attachViewer);
    },
    detach(context, localSettings, trigger) {
      if (trigger === 'unload') {
        once.remove('models-3d', '.models-3d', context).forEach((root) => {
          viewers.get(root)?.abort();
          viewers.delete(root);
        });
      }
    },
  };
})(Drupal, once, drupalSettings);
