(function modelsViewer(Drupal, once, settings) {
  const viewers = new WeakMap();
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
        const path = settings.models3dPath;
        const [THREE, loader, response] = await Promise.all([
          import(`${path}three.js`),
          import(
            path +
              (root.dataset.format === 'obj' ? 'OBJLoader.js' : 'STLLoader.js')
          ),
          fetch(root.querySelector('.models-3d__download').href, {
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
        const renderer = new THREE.WebGLRenderer({ antialias: true });
        const scene = new THREE.Scene();
        const camera = new THREE.PerspectiveCamera(45, 1, 0.01, 100);
        const surface = new THREE.MeshNormalMaterial({
          side: THREE.DoubleSide,
        });
        let observer;
        attempt.signal.addEventListener('abort', () => {
          observer?.disconnect();
          scene.traverse((node) => node.geometry?.dispose());
          surface.dispose();
          renderer.domElement.remove();
          renderer.dispose();
        });
        const model =
          root.dataset.format === 'obj'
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
        const canvas = renderer.domElement;
        canvas.setAttribute('aria-hidden', 'true');
        canvas.style.width = '100%';
        canvas.style.display = 'block';
        panel.insertBefore(canvas, start);
        let zoom = 1;
        let pan = 0;
        const draw = () => {
          const width = Math.max(1, panel.clientWidth);
          const height = Math.min(width, 480);
          renderer.setSize(width, height, false);
          camera.aspect = width / height;
          camera.position.z = 3 / zoom;
          camera.position.x = pan;
          camera.updateProjectionMatrix();
          renderer.render(scene, camera);
        };
        observer = new ResizeObserver(draw);
        observer.observe(panel);
        draw();
        const moveFocus = document.activeElement === start;
        start.hidden = true;
        const rotate = (axis, angle) => () => {
          pivot.rotation[axis] += angle;
          draw();
        };
        const left = button(Drupal.t('Rotate left'), rotate('y', -0.25));
        button(Drupal.t('Rotate right'), rotate('y', 0.25));
        button(Drupal.t('Tilt up'), rotate('x', -0.25));
        button(Drupal.t('Tilt down'), rotate('x', 0.25));
        button(Drupal.t('Zoom in'), () => {
          zoom = Math.min(2, zoom * 1.2);
          draw();
        });
        button(Drupal.t('Zoom out'), () => {
          zoom = Math.max(0.5, zoom / 1.2);
          draw();
        });
        button(Drupal.t('Pan left'), () => {
          pan = Math.max(-0.75, pan - 0.15);
          draw();
        });
        button(Drupal.t('Pan right'), () => {
          pan = Math.min(0.75, pan + 0.15);
          draw();
        });
        button(Drupal.t('Reset view'), () => {
          pivot.rotation.set(0, 0, 0);
          zoom = 1;
          pan = 0;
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
