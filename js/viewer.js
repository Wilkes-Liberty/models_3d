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
      camera.position.y = view.vertical;
      camera.updateProjectionMatrix();
      renderer.render(scene, camera);
    };
  }
  async function googleView(element, source, root, modulePath, signal) {
    if (!customElements.get('model-viewer')) {
      if (!modulePath) throw new Error('Missing local viewer');
      const decoders = settings.models3dDecoders || {};
      window.ModelViewerElement = Object.assign(
        window.ModelViewerElement || {},
        {
          ...(decoders.draco ? { dracoDecoderLocation: decoders.draco } : {}),
          ...(decoders.ktx2 ? { ktx2TranscoderLocation: decoders.ktx2 } : {}),
        },
      );
      await import(modulePath);
    }
    signal.throwIfAborted();
    const blob = await Drupal.models3dBlob(source, root.dataset.format, signal);
    signal.throwIfAborted();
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
        target.y + (view.vertical * orbit.radius) / 3,
        target.z,
      ]
        .map((v) => `${v}m`)
        .join(' ');
      element.jumpCameraToGoal();
    };
  }

  function attachViewer(root) {
    // A different placement on this page may have loaded the behavior.
    if (root.dataset.preview === 'unavailable') {
      return;
    }
    const lifetime = new AbortController();
    viewers.set(root, lifetime);
    const panel = document.createElement('div');
    panel.className = 'models-3d__controls';
    root.insertBefore(panel, root.querySelector('.models-3d__download'));
    lifetime.signal.addEventListener('abort', () => panel.remove());
    const status = document.createElement('p');
    status.setAttribute('role', 'status');
    panel.append(status);
    const reduced =
      typeof matchMedia === 'function' &&
      matchMedia('(prefers-reduced-motion: reduce)').matches;
    root.dataset.reducedMotion = reduced ? 'true' : 'false';
    const step = reduced ? 0.1 : 0.25;
    if (
      root.dataset.renderer === 'google' &&
      !settings.models3dEngines?.google &&
      !customElements.get('model-viewer')
    ) {
      status.textContent = Drupal.t(
        'The 3D preview is unavailable. You can still read the description or download the file.',
      );
      return;
    }
    const button = (label, action) => {
      const control = document.createElement('button');
      control.type = 'button';
      control.className = root.dataset.buttonClass || 'button';
      control.textContent = label;
      control.addEventListener('click', action);
      panel.append(control);
      return control;
    };
    let active;
    const start = button(Drupal.t('View in 3D'), async () => {
      if (active) {
        active.abort();
        active = null;
        start.textContent = Drupal.t('View in 3D');
        status.textContent = Drupal.t('Loading canceled.');
        return;
      }
      const attempt = new AbortController();
      active = attempt;
      lifetime.signal.addEventListener('abort', () => attempt.abort(), {
        once: true,
        signal: attempt.signal,
      });
      start.textContent = Drupal.t('Cancel loading');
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
          // Name the focusable host while keeping its image and live region.
          canvas.setAttribute('role', 'group');
          render = await googleView(
            canvas,
            source,
            root,
            modulePath,
            attempt.signal,
          );
        } else {
          canvas.setAttribute('role', 'img');
          const [createView, data] = await Promise.all([
            modulePath
              ? import(modulePath).then((module) => module.createView)
              : threeView,
            Drupal.models3d.readBytes(source, 134217728, attempt.signal),
          ]);
          attempt.signal.throwIfAborted();
          render = await createView(
            canvas,
            data,
            root.dataset.format,
            attempt.signal,
          );
        }
        attempt.signal.throwIfAborted();
        const view = { x: 0, y: 0, zoom: 1, pan: 0, vertical: 0 };
        const draw = () => {
          if (attempt.signal.aborted) return;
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
        const left = button(Drupal.t('Rotate left'), rotate('y', -step));
        button(Drupal.t('Rotate right'), rotate('y', step));
        button(Drupal.t('Tilt up'), rotate('x', -step));
        button(Drupal.t('Tilt down'), rotate('x', step));
        // Only button actions update this viewer's live region. Resizing and
        // repeated presses at a limit should not repeat an announcement.
        const announce = (message) => {
          if (!attempt.signal.aborted && status.textContent !== message) {
            status.textContent = message;
          }
        };
        const zoomBy = (factor) => () => {
          view.zoom = Math.max(0.5, Math.min(2, view.zoom * factor));
          draw();
          const args = { '@percent': Math.round(view.zoom * 100) };
          if (view.zoom === 2) {
            announce(Drupal.t('Maximum zoom, @percent%.', args));
          } else if (view.zoom === 0.5) {
            announce(Drupal.t('Minimum zoom, @percent%.', args));
          } else {
            announce(Drupal.t('Zoom @percent%.', args));
          }
        };
        button(Drupal.t('Zoom in'), zoomBy(1.2));
        button(Drupal.t('Zoom out'), zoomBy(1 / 1.2));
        const panBy = (distance) => () => {
          view.pan = Math.max(-0.75, Math.min(0.75, view.pan + distance));
          draw();
          if (view.pan === -0.75) {
            announce(Drupal.t('Left pan limit reached.'));
          } else if (view.pan === 0.75) {
            announce(Drupal.t('Right pan limit reached.'));
          } else {
            announce(
              distance < 0
                ? Drupal.t('Panned left.')
                : Drupal.t('Panned right.'),
            );
          }
        };
        button(Drupal.t('Pan left'), panBy(-0.15));
        button(Drupal.t('Pan right'), panBy(0.15));
        const reset = () => {
          view.x = 0;
          view.y = 0;
          view.zoom = 1;
          view.pan = 0;
          view.vertical = 0;
          draw();
          announce(Drupal.t('View reset. Zoom 100%.'));
        };
        button(Drupal.t('Reset view'), reset);
        canvas.tabIndex = 0;
        canvas.setAttribute(
          'aria-label',
          root.getAttribute('aria-label') || Drupal.t('3D model'),
        );
        canvas.setAttribute(
          'aria-description',
          Drupal.t(
            'Drag or use arrow keys to rotate. Hold Shift to pan. Use plus and minus to zoom and Home to reset.',
          ),
        );
        Drupal.models3d.navigate(
          canvas,
          ({ x = 0, y = 0, pan = [0, 0], zoom = 1, reset: home }) => {
            if (home) return reset();
            view.x += x;
            view.y += y;
            view.pan = Math.max(-0.75, Math.min(0.75, view.pan - pan[0]));
            view.vertical = Math.max(
              -0.75,
              Math.min(0.75, view.vertical + pan[1]),
            );
            view.zoom = Math.max(0.5, Math.min(2, view.zoom * zoom));
            draw();
          },
          () => {},
          attempt.signal,
        );
        status.textContent = reduced
          ? Drupal.t(
              'Model ready. Reduced motion is on. Use the buttons to change the view in steps.',
            )
          : Drupal.t(
              'Model ready. Drag to rotate, hold Shift and drag to pan, or use the buttons.',
            );
        if (moveFocus) {
          left.focus();
        }
      } catch {
        if (attempt.signal.aborted) {
          return;
        }
        status.textContent = Drupal.t(
          'The 3D preview is unavailable. You can still read the description or download the file.',
        );
        attempt.abort();
        active = null;
        start.textContent = Drupal.t('View in 3D');
      }
    });
    if (root.dataset.loading === 'immediate') {
      start.click();
    }
  }
  // An AJAX fragment can be the viewer itself.
  function placements(context) {
    const selector = '.models-3d';
    const children = context.querySelectorAll(selector);
    return context.matches?.(selector) ? [context, ...children] : children;
  }

  Drupal.behaviors.models3d = {
    attach(context) {
      once('models-3d', placements(context)).forEach(attachViewer);
    },
    detach(context, localSettings, trigger) {
      if (trigger === 'unload') {
        once.remove('models-3d', placements(context)).forEach((root) => {
          viewers.get(root)?.abort();
          viewers.delete(root);
        });
      }
    },
  };
})(Drupal, once, drupalSettings);
