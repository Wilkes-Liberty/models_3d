// Named functions share callbacks within each viewer. Variables must be initialized before use.
/* eslint no-use-before-define: ["error", { "functions": false }] */
(function compositeViewer(Drupal, once) {
  const instances = new WeakMap();
  let serial = 0;
  // An AJAX replacement can supply the block itself as the context.
  function viewers(context = document) {
    const selector = '.models-3d-composite';
    return context.matches?.(selector)
      ? [context]
      : context.querySelectorAll(selector);
  }

  Drupal.behaviors.models3dComposite = {
    attach(context) {
      once('models-3d-composite', viewers(context)).forEach((root) => {
        const lifetime = new AbortController();
        instances.set(root, lifetime);
        const launch = root.querySelector('[data-part="launch"]');
        launch.hidden = false;
        launch.addEventListener(
          'click',
          () => {
            mount(root, lifetime);
            launch.hidden = true;
          },
          { once: true, signal: lifetime.signal },
        );
      });
    },
    detach(context, settings, trigger) {
      if (trigger !== 'unload') return;
      once.remove('models-3d-composite', viewers(context)).forEach((root) => {
        instances.get(root)?.abort();
        instances.delete(root);
      });
    },
  };
  function mount(root, lifetime) {
    // On unload discard the old controls, listeners and any private inputs.
    // A move or serialization keeps the current editing session intact.
    const initial = root.cloneNode(true);

    // Cached blocks may appear repeatedly, including in a Layout Builder preview.
    serial += 1;
    const prefix = `models-3d-composite-${serial}-`;
    const part = (name) => root.querySelector(`[data-part="${name}"]`);
    Object.entries({
      part: 'id',
      unit: 'name',
      for: 'for',
      'aria-controls': 'aria-controls',
      'aria-labelledby': 'aria-labelledby',
      'aria-describedby': 'aria-describedby',
    }).forEach(([key, attr]) => {
      root
        .querySelectorAll(`[data-${key}]`)
        .forEach((el) =>
          el.setAttribute(attr, prefix + el.getAttribute(`data-${key}`)),
        );
    });
    const observer = new ResizeObserver(() => {
      resizeViewer();
      resizeFfdViewer();
      requestDraw();
    });
    const { makeGeometry, history, setOpacity } = Drupal.models3d.interactions;
    let tools;
    let THREE;
    let STLLoader;
    let STLExporter;
    let OBJLoader;
    let OrbitControls;
    let TransformControls;

    const options = JSON.parse(root.dataset.options);
    const routes = options.preview ? null : options.routes;
    const previewPath =
      /^\/(?:[a-zA-Z0-9_.-]+\/)*models-3d\/preview\/[a-f0-9]{48}\/[0-9]{1,2}$/;
    const publishedPath =
      /^\/(?:[a-zA-Z0-9_.-]+\/)*models-3d\/scene\/[0-9]+\/[a-f0-9]{64}\/[0-9]{1,2}$/;

    // Check all part paths before the first request. A preview and an
    // optional published supplement each belong to exactly one inventory.
    function checkPaths() {
      const sources = new Map();
      Object.entries(options.paths).forEach(([key, path]) => {
        const supplement = key.startsWith('detail:');
        const pattern =
          options.preview && !supplement ? previewPath : publishedPath;
        if (
          typeof path !== 'string' ||
          !pattern.test(path) ||
          new URL(path, window.location.origin).pathname !== path
        ) {
          throw new Error('Invalid protected part path.');
        }
        const source = path.slice(0, path.lastIndexOf('/'));
        if (sources.has(supplement) && sources.get(supplement) !== source) {
          throw new Error('Mixed part sources.');
        }
        sources.set(supplement, source);
      });
      if (
        typeof options.vendor !== 'string' ||
        !options.vendor.startsWith('/') ||
        !options.vendor.endsWith('/') ||
        new URL(options.vendor, window.location.origin).origin !==
          window.location.origin
      ) {
        throw new Error('Invalid viewer library path.');
      }
    }

    function localRoute(action) {
      const url = new URL(routes[action], window.location.origin);
      const suffix =
        action === 'token' ? '/session/token' : `/models-3d/generate/${action}`;
      if (
        url.origin !== window.location.origin ||
        url.search ||
        url.hash ||
        url.username ||
        url.password ||
        !url.pathname.endsWith(suffix)
      ) {
        throw new Error('Invalid generation route.');
      }
      return url;
    }

    const POLL_INTERVAL_MS = 2000;

    let alertBox;
    let progressPanel;
    let statusText;
    let progress;
    let progressText;
    let viewerElement;
    let autorotateButton;
    let orbitButton;
    let transparencySlider;
    let baseModelSelect;
    let heightUnitRadios;
    let weightUnitRadios;
    let useFfdButton;
    let useDefaultPartsButton;
    let resetModelButton;
    let serviceResults;
    let serviceOptions;
    let tabs;
    let tabPanels;

    let renderer;
    let scene;
    let camera;
    let controls;
    let previewCamera;
    let modelMesh;
    let generatedFor;
    let defaultModelGroup;
    let defaultBaseMesh;
    let defaultComponentsGroup;
    let mainFfdPartGroup;
    let originalBasePositions;
    let baseMorphPositions;
    let baseMorphValues = [];
    let animationFrame;
    let isOrbitEnabled = true;
    let defaultModelLoadId = 0;
    let variantRequest;
    let loadedVariant;
    let ffdRenderer;
    let ffdScene;
    let ffdCamera;
    let ffdControls;
    let ffdTransformControls;
    const resolution = part('cmp-resolution');
    const drafts = new Map();
    // A part can outlive its undo history when the grid or resolution changes.
    const originalPositions = new WeakMap();
    let ffdModels = [];
    let ffdBaseModel;
    let ffdLatticeMesh;
    let ffdControlPoints = [];
    let ffdLatticeGeometry;
    let ffdDeformationData = [];
    let ffdSelectedControlPoints = [];
    let ffdSelectionGroup;
    let ffdLatticeBuildId = 0;
    let ffdViewerInitialized = false;
    let ffdSelectedModel = 1;

    function setStatus(message, type = 'info') {
      alertBox.hidden = type !== 'error';
      statusText.textContent = alertBox.hidden ? message : '';
      if (!alertBox.hidden)
        alertBox.querySelector('.composite-alert__text').textContent = message;
    }
    function setProgressVisible(visible) {
      if (progressPanel) progressPanel.hidden = !visible;
    }

    function updateProgress(message) {
      progressText.textContent = message;

      if (message === 'Done') {
        progress.value = 100;
        return;
      }

      const match = message.match(/(\d+)\s+of\s+(\d+)\s+complete/i);
      if (match) {
        const completed = Number(match[1]);
        const total = Number(match[2]);
        progress.value = total > 0 ? Math.round((completed / total) * 100) : 0;
        return;
      }

      if (/^running/i.test(message)) {
        progress.value = Math.max(progress.value, 5);
      } else if (/adjusting model/i.test(message)) {
        progress.value = Math.max(progress.value, 95);
      }
    }

    // The service accepts metric dimensions and returns a generated STL.
    async function request(action, params, signal) {
      const url = localRoute(action);
      const requestOptions = { method: 'GET' };
      if (action === 'create') {
        requestOptions.method = 'POST';
        requestOptions.body = new URLSearchParams(params);
        const token = await fetch(localRoute('token'), {
          signal,
          mode: 'same-origin',
          credentials: 'same-origin',
          cache: 'no-store',
          redirect: 'error',
          referrerPolicy: 'same-origin',
        });
        if (!token.ok) throw new Error('Unable to authorize generation.');
        requestOptions.headers = { 'X-CSRF-Token': await token.text() };
      } else {
        url.search = new URLSearchParams(params);
      }
      const response = await fetch(url, {
        ...requestOptions,
        signal,
        credentials: 'same-origin',
        cache: 'no-store',
        redirect: 'error',
        referrerPolicy: 'same-origin',
        mode: 'same-origin',
      });
      if (!response.ok) throw new Error('Model service unavailable.');
      return response;
    }
    async function generate(signal) {
      const { height: h, weight: w } = getGenerationDimensions();
      const key = JSON.stringify([h, w]);
      // Local edits do not change service inputs.
      if (modelMesh && key === generatedFor) return;
      const { sessionID: id } = await (
        await request('create', { h, w }, signal)
      ).json();
      if (typeof id !== 'string' || !/^[a-f0-9]{64}$/.test(id))
        throw new Error('Unable to begin generation.');
      let status;
      while (status !== 'Done') {
        // Poll sequentially. Each response determines whether to request another.
        // eslint-disable-next-line no-await-in-loop
        ({ status } = await request('status', { id }, signal).then((response) =>
          response.json(),
        ));
        if (
          typeof status !== 'string' ||
          !status.trim() ||
          /expired|invalid|error|failed|daemon is not running/i.test(status)
        )
          throw new Error('Generation failed.');
        updateProgress(status);
        if (status === 'Done') break;
        // Wait for the polling interval before requesting the next status.
        // eslint-disable-next-line no-await-in-loop
        await new Promise((resolve) => {
          const timer = setTimeout(done, POLL_INTERVAL_MS);
          function done() {
            clearTimeout(timer);
            signal.removeEventListener('abort', done);
            resolve();
          }
          signal.addEventListener('abort', done, { once: true });
        });
        signal.throwIfAborted();
      }
      const data = await (await request('model', { id }, signal)).arrayBuffer();
      signal.throwIfAborted();
      if (data.byteLength < 84) throw new Error('Empty or truncated STL.');
      const count = new DataView(data).getUint32(80, true);
      if (84 + count * 50 !== data.byteLength) {
        const text = new TextDecoder('utf-8', { fatal: true }).decode(data);
        if (!/^\s*solid\s/.test(text) || !/\bendsolid[^\r\n]*\s*$/.test(text))
          throw new Error('Truncated or malformed STL.');
      }
      const geometry = new STLLoader().parse(data);
      validateGeometry(geometry);
      clearResult();
      modelMesh = new THREE.Mesh(geometry, new THREE.MeshNormalMaterial());
      generatedFor = key;
    }
    function validateGeometry(geometry) {
      const positions = geometry.getAttribute('position');
      if (
        !positions?.count ||
        positions.count % 3 ||
        !positions.array.every(Number.isFinite)
      )
        throw new Error('Invalid surface geometry.');
      const a = new THREE.Vector3();
      const b = new THREE.Vector3();
      const c = new THREE.Vector3();
      for (let i = 0; i < positions.count; i += 3) {
        a.fromBufferAttribute(positions, i);
        b.fromBufferAttribute(positions, i + 1);
        c.fromBufferAttribute(positions, i + 2);
        const area = b.sub(a).cross(c.sub(a)).lengthSq();
        if (!Number.isFinite(area) || area === 0)
          throw new Error('The surface contains an invalid triangle.');
      }
    }
    function initializeViewer() {
      scene = new THREE.Scene();

      camera = new THREE.PerspectiveCamera(45, 1, 0.1, 100000);
      camera.position.set(0, 0, 300);

      renderer = new THREE.WebGLRenderer({
        antialias: true,
        alpha: true,
        preserveDrawingBuffer: false,
      });
      renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
      viewerElement.appendChild(renderer.domElement);

      controls = new OrbitControls(camera, renderer.domElement);
      controls.enableDamping = true;

      scene.add(new THREE.HemisphereLight(0xffffff, 0x333333, 2));
      const keyLight = new THREE.DirectionalLight(0xffffff, 2);
      keyLight.position.set(100, 100, 100);
      scene.add(keyLight);

      resizeViewer();
      controls.addEventListener('change', requestDraw);
      renderer.domElement.addEventListener('webglcontextrestored', requestDraw);
      ['input', 'change', 'click', 'keydown', 'pointerdown'].forEach(
        (event) => {
          root.addEventListener(event, requestDraw, {
            signal: lifetime.signal,
          });
        },
      );
      requestDraw();
    }

    // Clip only the renderer. The exporter reads the complete mesh.
    function updateCutaway() {
      requestDraw();
      const axis = part('cmp-axis').value;
      const depth = part('cmp-depth');
      depth.disabled = !axis;
      part('cmp-depth-value').textContent = `${depth.value}%`;
      depth.setAttribute(
        'aria-valuetext',
        Drupal.t('@value percent', { '@value': depth.value }),
      );
      renderer.clippingPlanes = [];
      if (!axis) return;
      const bounds = new THREE.Box3().setFromObject(
        previewCamera ? defaultComponentsGroup : scene,
        true,
      );
      if (bounds.isEmpty()) return;
      const offset = THREE.MathUtils.lerp(
        bounds.max[axis],
        bounds.min[axis],
        depth.valueAsNumber / 100,
      );
      const normal = new THREE.Vector3();
      normal[axis] = -1;
      renderer.clippingPlanes = [new THREE.Plane(normal, offset)];
    }

    async function loadObject(file, signal) {
      signal.throwIfAborted();
      if (!Object.hasOwn(options.paths, file)) throw new Error('Missing part.');
      const url = new URL(options.paths[file], window.location.origin);
      if (url.origin !== window.location.origin)
        throw new Error('Invalid part URL.');
      const response = await fetch(url, {
        credentials: 'same-origin',
        mode: 'same-origin',
        redirect: 'error',
        cache: 'no-store',
        referrerPolicy: 'no-referrer',
        signal,
      });
      if (!response.ok) throw new Error('Unable to read a part.');
      const bytes = await response.arrayBuffer();
      if (bytes.byteLength !== options.sizes[file])
        throw new Error('Incomplete part.');
      const data = new TextDecoder().decode(bytes);
      signal.throwIfAborted();
      return new OBJLoader().parse(data);
    }

    // Limit concurrent reads regardless of the number of morph targets
    // or editable parts. Preserve the profile order for each loaded set.
    async function loadSet(files, partController) {
      const loaded = [];
      let cursor = 0;
      async function next() {
        const index = cursor;
        if (index >= files.length) return;
        cursor += 1;
        const object = await loadObject(files[index], partController.signal);
        loaded[index] = coordinatesOf(object);
        return next();
      }
      try {
        await Promise.all(
          Array.from({ length: Math.min(3, files.length) }, next),
        );
        return loaded;
      } catch (error) {
        partController.abort();
        throw error;
      }
    }

    function partRequest() {
      const partController = new AbortController();
      lifetime.signal.addEventListener('abort', () => partController.abort(), {
        once: true,
        signal: partController.signal,
      });
      return partController;
    }

    function fitCameraToObject(object) {
      object.updateMatrixWorld(true);
      const box = new THREE.Box3().setFromObject(object);
      const center = box.getCenter(new THREE.Vector3());
      const size = box.getSize(new THREE.Vector3());
      const radius = Math.max(size.length() / 2, 1e-6);

      object.position.set(-center.x, -center.y, -center.z);
      object.updateMatrixWorld(true);
      camera.position.set(0, 0, (radius * 2.2) / Math.min(1, camera.aspect));
      camera.near = radius / 1000;
      camera.far = radius * 100;
      camera.updateProjectionMatrix();
      controls.target.set(0, 0, 0);
      controls.update();
    }

    function disposeMainFfdParts() {
      if (!mainFfdPartGroup) return;
      scene.remove(mainFfdPartGroup);
      mainFfdPartGroup.traverse((child) => {
        child.geometry?.dispose();
        if (child.material) {
          if (Array.isArray(child.material))
            child.material.forEach((material) => material.dispose());
          else child.material.dispose();
        }
      });
      mainFfdPartGroup = null;
    }

    function disposeDefaultComponents() {
      if (!defaultComponentsGroup) return;
      scene.remove(defaultComponentsGroup);
      defaultComponentsGroup.traverse((child) => {
        child.geometry?.dispose();
        if (child.material) {
          if (Array.isArray(child.material))
            child.material.forEach((material) => material.dispose());
          else child.material.dispose();
        }
      });
      defaultComponentsGroup = null;
    }

    function positionMainFfdParts() {
      if (!mainFfdPartGroup) return;
      mainFfdPartGroup.position.copy(
        defaultModelGroup?.position || new THREE.Vector3(),
      );
      mainFfdPartGroup.updateMatrixWorld(true);
    }

    function positionDefaultComponents() {
      if (!defaultComponentsGroup) return;
      defaultComponentsGroup.position.copy(
        defaultModelGroup?.position || new THREE.Vector3(),
      );
      defaultComponentsGroup.updateMatrixWorld(true);
    }

    function acceptFfdComponents() {
      if (
        !ffdViewerInitialized ||
        ffdModels.length !== options.parts[resolution.value].length
      )
        return;
      // Snapshot edits so moving a point later cannot change an accepted mesh.
      const group = new THREE.Group();
      ffdModels.forEach((model) => {
        const copy = model.clone();
        copy.visible = true;
        copy.geometry = model.geometry.clone();
        copy.material = model.material.clone();
        copy.material.wireframe = false;
        group.add(copy);
      });
      disposeDefaultComponents();
      disposeMainFfdParts();
      group.userData.resolution = resolution.value;
      group.userData.edited = ffdModels.some((mesh) => {
        const original = originalPositions.get(mesh);
        return mesh.geometry.attributes.position.array.some(
          (value, i) => value !== original[i],
        );
      });
      mainFfdPartGroup = group;
      scene.add(group);
      positionMainFfdParts();
      closeFfdComponents();
      confirmComponents();
      goResult();
    }
    async function loadPartsModels(detail) {
      const parts = options.parts[detail];
      const partController = partRequest();
      try {
        const coordinates = await loadSet(
          parts.map(([file]) => file),
          partController,
        );
        return coordinates.map((data, index) =>
          prepareComponents(data, parts[index][1]),
        );
      } finally {
        partController.abort();
      }
    }

    function useDefaultComponents(models) {
      const group = new THREE.Group();
      group.userData.resolution = resolution.value;
      group.add(...models);
      disposeMainFfdParts();
      disposeDefaultComponents();
      group.name = 'Original components';
      defaultComponentsGroup = group;
      scene.add(defaultComponentsGroup);
      positionDefaultComponents();
    }

    // Fold all OBJ groups into one surface in file order. A target must
    // supply a position for every vertex, even when split across groups.
    function coordinatesOf(object) {
      const groups = [];
      let length = 0;
      object.traverse((node) => {
        if (node.isMesh) {
          const positions = node.geometry.getAttribute('position').array;
          groups.push(positions);
          length += positions.length;
        }
        node.geometry?.dispose();
        if (node.material)
          [].concat(node.material).forEach((material) => material.dispose());
      });
      if (!length || length % 9) throw new Error('Missing surface triangles.');
      const coordinates = new Float32Array(length);
      let offset = 0;
      groups.forEach((positions) => {
        coordinates.set(positions, offset);
        offset += positions.length;
      });
      if (!coordinates.every(Number.isFinite))
        throw new Error('Invalid coordinates.');
      return coordinates;
    }

    async function loadVariant(files, loadId) {
      const [base, ...targets] = await loadSet(files, variantRequest);
      if (loadId !== defaultModelLoadId) return;
      if (
        targets.length !== options.morphs.length ||
        targets.some((target) => target.length !== base.length)
      ) {
        throw new Error('Morph targets must match the base mesh topology.');
      }
      const geometry = new THREE.BufferGeometry();
      geometry.setAttribute(
        'position',
        new THREE.BufferAttribute(base.slice(), 3),
      );
      geometry.computeVertexNormals();
      return {
        mesh: new THREE.Mesh(geometry, new THREE.MeshNormalMaterial()),
        base,
        targets,
      };
    }

    function setDefaultMorphValue(index, value, drawNow = true) {
      if (
        !defaultBaseMesh ||
        !originalBasePositions ||
        !baseMorphPositions[index]
      )
        return;

      const { min, max, initial: fallback } = options.morphs[index];
      const numericValue = Number(value);
      const entered = Number.isFinite(numericValue) ? numericValue : fallback;
      baseMorphValues[index] = THREE.MathUtils.clamp(
        (entered - min) / (max - min),
        0,
        1,
      );
      if (!drawNow) return;

      const positions = defaultBaseMesh.geometry.getAttribute('position').array;
      for (let vertexIndex = 0; vertexIndex < positions.length; vertexIndex++) {
        let position = originalBasePositions[vertexIndex];
        for (
          let morphIndex = 0;
          morphIndex < baseMorphPositions.length;
          morphIndex++
        ) {
          position +=
            (baseMorphPositions[morphIndex][vertexIndex] -
              originalBasePositions[vertexIndex]) *
            baseMorphValues[morphIndex];
        }
        positions[vertexIndex] = position;
      }
      tools.refresh(defaultBaseMesh.geometry);
      requestDraw();
      if (part('cmp-axis').value) updateCutaway();
    }

    async function loadDefaultModel() {
      return loadBaseModel(baseModelSelect.value);
    }

    function disposeDefaultModel() {
      if (!defaultModelGroup) return;
      scene.remove(defaultModelGroup);
      defaultModelGroup.traverse((child) => {
        if (child.geometry) child.geometry.dispose();
        if (child.material) {
          if (Array.isArray(child.material))
            child.material.forEach((material) => material.dispose());
          else child.material.dispose();
        }
      });
      defaultModelGroup = null;
      defaultBaseMesh = null;
      originalBasePositions = null;
      baseMorphPositions = null;
      baseMorphValues = [];
    }

    function applyCurrentMorphValues() {
      root
        .querySelectorAll('[data-morph-index]')
        .forEach((control, index, list) => {
          setDefaultMorphValue(
            Number(control.dataset.morphIndex),
            control.value,
            index === list.length - 1,
          );
        });
    }

    async function loadBaseModel(modelKey) {
      const config = options.variants[Number(modelKey)];
      useFfdButton.disabled = true;
      useDefaultPartsButton.disabled = true;
      // The previous model stays visible while a replacement loads. Avoid
      // opening its part camera or approving stale generation inputs.
      part('cmp-panel-result').inert = true;
      variantRequest?.abort();
      variantRequest = partRequest();
      defaultModelLoadId += 1;
      const loadId = defaultModelLoadId;
      setStatus(
        Drupal.t('Loading @model…', {
          '@model': baseModelSelect.selectedOptions[0].textContent,
        }),
      );
      try {
        const result = await loadVariant(config.files, loadId);
        if (loadId !== defaultModelLoadId) return;
        const { mesh, base, targets } = result;
        // Keep the previous base visible until its replacement is complete.
        const replacement = new THREE.Group();
        replacement.add(mesh);
        clearResult();
        showGenerationResults(false);
        disposeDefaultModel();
        originalBasePositions = base;
        baseMorphPositions = targets;
        baseMorphValues = baseMorphPositions.map(() => 0);
        loadedVariant = modelKey;
        defaultModelGroup = replacement;
        defaultBaseMesh = mesh;
        scene.add(defaultModelGroup);
        fitCameraToObject(defaultModelGroup);
        positionMainFfdParts();
        positionDefaultComponents();
        updateCutaway();
        applyCurrentMorphValues();
        setTransparency(transparencySlider.value);
        requestDraw();
        setStatus(
          Drupal.t('@model ready.', {
            '@model': baseModelSelect.selectedOptions[0].textContent,
          }),
        );
      } catch (error) {
        if (loadId !== defaultModelLoadId) return;
        setStatus(
          Drupal.t('Unable to load @model.', {
            '@model': config.label,
          }),
          'error',
        );
        if (loadedVariant !== undefined) {
          baseModelSelect.value = loadedVariant;
          updateSelectedModelOptions();
        }
      } finally {
        if (loadId === defaultModelLoadId) {
          variantRequest.abort();
          part('cmp-panel-result').inert = false;
          useFfdButton.disabled = !defaultBaseMesh;
          useDefaultPartsButton.disabled = !defaultBaseMesh;
        }
      }
    }

    function resizeViewer() {
      if (!renderer || !camera) return;
      const width = viewerElement.clientWidth || 1;
      const height = viewerElement.clientHeight || 1;
      camera.aspect = width / height;
      camera.updateProjectionMatrix();
      renderer.setSize(width, height, false);
    }

    // Coalesce control changes and draw only the visible scene. OrbitControls
    // emits another change while damping or automatic rotation is active.
    function requestDraw() {
      if (lifetime.signal.aborted || animationFrame !== undefined) return;
      animationFrame = requestAnimationFrame(() => {
        animationFrame = undefined;
        if (!part('cmp-model-app').hidden) {
          controls.update();
          renderer.render(scene, camera);
        } else if (ffdRenderer && !part('cmp-ffd-page').hidden) {
          ffdControls.update();
          ffdRenderer.render(ffdScene, ffdCamera);
        }
      });
    }

    let pending;
    function clearResult() {
      if (!modelMesh) return;
      scene.remove(modelMesh);
      modelMesh.geometry.dispose();
      modelMesh.material.dispose();
      modelMesh = null;
    }
    function confirmComponents() {
      resetModelButton.hidden = false;
      updateCutaway();
      showGenerationResults(false);
      const selection = mainFfdPartGroup || defaultComponentsGroup;
      const high = selection.userData.resolution === 'high';
      if (selection.userData.edited) {
        part('cmp-selected-parts').textContent = high
          ? Drupal.t('Additional high-resolution parts, edited')
          : Drupal.t('Original parts, edited');
      } else {
        part('cmp-selected-parts').textContent = high
          ? Drupal.t('Additional high-resolution parts')
          : Drupal.t('Original parts');
      }
      setStatus(
        high
          ? Drupal.t('High-resolution parts selected.')
          : Drupal.t('Original parts selected.'),
      );
    }
    function goResult() {
      part('cmp-tab-result').click();
      (part('cmp-height') || part('cmp-generation-notice')).focus();
    }

    // Inspect the original parts without the base obscuring them. Restore the
    // user's camera when leaving the tab, without changing the export mesh.
    function showPartsPreview(show) {
      if (show === Boolean(previewCamera)) return;
      if (defaultModelGroup) defaultModelGroup.visible = !show;
      if (modelMesh) modelMesh.visible = !show;
      part('cmp-parts-review').hidden = !show;
      useDefaultPartsButton.hidden = show;
      if (show) {
        previewCamera = {
          position: camera.position.clone(),
          target: controls.target.clone(),
        };
        const box = new THREE.Box3().setFromObject(
          defaultComponentsGroup,
          true,
        );
        box.getCenter(controls.target);
        const radius = box.getSize(new THREE.Vector3()).length() / 2;
        const distance =
          radius / Math.sin(THREE.MathUtils.degToRad(camera.fov / 2));
        camera.position.copy(controls.target);
        camera.position.x += distance / Math.min(1, camera.aspect);
        part('cmp-parts-summary').textContent = Drupal.t(
          '@selection. Rotate or zoom to inspect the parts.',
          { '@selection': part('cmp-selected-parts').textContent },
        );
      } else {
        camera.position.copy(previewCamera.position);
        controls.target.copy(previewCamera.target);
        previewCamera = null;
      }
      controls.update();
      updateCutaway();
    }

    function resetGeneratedModel() {
      showPartsPreview(false);
      resetModelButton.hidden = true;
      clearResult();
      disposeDefaultComponents();
      disposeMainFfdParts();
      part('cmp-selected-parts').textContent =
        options.text.select || Drupal.t('Choose parts');
      part('cmp-axis').value = '';
      part('cmp-depth').value = '50';
      updateCutaway();
      setAutorotation(false);
      setOrbitControls(true);
      transparencySlider.value = '0';
      setTransparency(0);
      showGenerationResults(false);
      part('cmp-tab-model').click();
      baseModelSelect.focus();
      setStatus(
        routes
          ? Drupal.t('Choose parts to generate a new surface.')
          : Drupal.t('Choose parts to inspect or edit.'),
      );
    }
    function reviewDimensions() {
      const selection = mainFfdPartGroup || defaultComponentsGroup;
      if (!selection) {
        part('cmp-tab-parts').click();
        useDefaultPartsButton.focus();
        setStatus(Drupal.t('Select parts first.'), 'error');
        return;
      }
      const fields = ['cmp-height', 'cmp-weight'];
      for (let i = 0; i < fields.length; i += 1) {
        const id = fields[i];
        const input = part(id);
        if (!input.reportValidity()) {
          showGenerationResults(false);
          input.focus();
          return;
        }
      }
      const { height, weight } = getGenerationDimensions();
      if (height < 0.5 || height > 3 || weight < 5 || weight > 500) {
        showGenerationResults(false);
        const badHeight = height < 0.5 || height > 3;
        setStatus(
          badHeight
            ? Drupal.t(
                'Enter a height between 0.5 and 3 meters (about 1.65 to 9.84 feet).',
              )
            : Drupal.t(
                'Enter a weight between 5 and 500 kilograms (about 11.03 to 1,102 pounds).',
              ),
          'error',
        );
        part(badHeight ? 'cmp-height' : 'cmp-weight').focus();
        return;
      }
      return { height, weight };
    }

    async function finish(download) {
      if (pending || !reviewDimensions()) return;
      const selection = mainFfdPartGroup || defaultComponentsGroup;
      pending = new AbortController();
      let focusTarget = part(
        download ? 'cmp-save-surface' : 'cmp-view-surface',
      );
      const app = part('cmp-model-app');
      app.inert = true;
      setProgressVisible(true);
      progress.value = 0;
      progressText.textContent = '';
      part('cmp-stop').focus();
      setStatus(Drupal.t('Generating surface…'));
      try {
        await generate(
          AbortSignal.any([
            lifetime.signal,
            pending.signal,
            AbortSignal.timeout(600000),
          ]),
        );
        lifetime.signal.throwIfAborted();
        pending.signal.throwIfAborted();
        // Remove the preview centering offset, retaining the part transforms.
        const surface = new THREE.Group();
        const snapshot = selection.clone();
        snapshot.position.set(0, 0, 0);
        const generated = modelMesh.clone();
        generated.position.set(0, 0, 0);
        surface.add(snapshot, generated);
        surface.updateMatrixWorld(true);
        let triangles = 0;
        surface.traverse((node) => {
          if (!node.isMesh) return;
          validateGeometry(node.geometry);
          triangles += node.geometry.getAttribute('position').count / 3;
        });
        const generatedCount =
          generated.geometry.getAttribute('position').count / 3;
        const count = (value) =>
          value.toLocaleString(document.documentElement.lang || undefined);
        part('cmp-mesh-summary').textContent = Drupal.t(
          'Surface triangles: @total total (@selection selected, @generated generated).',
          {
            '@total': count(triangles),
            '@selection': count(triangles - generatedCount),
            '@generated': count(generatedCount),
          },
        );
        if (download) {
          const data = new STLExporter().parse(surface, { binary: true });
          const link = document.createElement('a');
          link.href = URL.createObjectURL(
            new Blob([data], { type: 'model/stl' }),
          );
          link.download = 'model.stl';
          link.click();
          setTimeout(() => URL.revokeObjectURL(link.href), 60000);
          setStatus(Drupal.t('STL download started.'));
        } else {
          modelMesh.position.copy(selection.position);
          scene.add(modelMesh);
          updateCutaway();
          const box = new THREE.Box3().setFromObject(surface);
          controls.target
            .copy(box.getCenter(new THREE.Vector3()))
            .add(selection.position);
          camera.position.copy(controls.target);
          camera.position.z += box.getSize(new THREE.Vector3()).length() * 1.5;
          controls.update();
          focusTarget = viewerElement;
          setStatus(
            Drupal.t(
              'Surface ready. Use the camera controls to inspect the model.',
            ),
          );
        }
      } catch (error) {
        if (lifetime.signal.aborted) return;
        if (pending.signal.aborted) {
          setStatus(
            Drupal.t(
              'Stopped waiting. The service may still finish the previous request.',
            ),
          );
        } else {
          setStatus(
            Drupal.t(
              'The generation service did not return a usable surface. Try again later.',
            ),
            'error',
          );
        }
      } finally {
        app.inert = false;
        pending = null;
        setProgressVisible(false);
        if (!lifetime.signal.aborted) focusTarget.focus();
      }
    }
    function setAutorotation(enabled) {
      // Do not accumulate inertia while spinning. Stop immediately on request.
      controls.enableDamping = !enabled;
      controls.autoRotate = enabled;
      autorotateButton.setAttribute('aria-pressed', String(enabled));
    }

    function setOrbitControls(enabled) {
      isOrbitEnabled = enabled;
      controls.enabled = enabled;
      renderer.domElement.style.touchAction = enabled ? 'none' : 'auto';
      renderer.domElement.style.cursor = enabled ? '' : 'auto';
      part('cmp-gestures-off').hidden = enabled;
      orbitButton.setAttribute('aria-pressed', String(enabled));
    }

    function setTransparency(value) {
      const transparencyValue = part('cmp-transparency-value');
      if (transparencyValue) transparencyValue.textContent = `${value}%`;
      const opacity = 1 - Number(value) / 100;
      setOpacity(defaultBaseMesh, opacity);
    }

    function updateSelectedModelOptions() {
      const selectedBase = part('cmp-selected-base');
      if (selectedBase && baseModelSelect) {
        selectedBase.textContent =
          baseModelSelect.options[baseModelSelect.selectedIndex].textContent;
      }
      options.morphs.forEach((control, index) => {
        const input = part(`cmp-morph-${index}`);
        part(`cmp-selected-morph-${index}`).textContent =
          input.value + control.unit;
      });
    }

    function showGenerationResults(show) {
      if (serviceOptions) serviceOptions.hidden = show;
      if (serviceResults) serviceResults.hidden = !show;
    }

    function getGenerationDimensions() {
      const enteredHeight = Number(part('cmp-height')?.value);
      const enteredWeight = Number(part('cmp-weight')?.value);
      const heightUnit =
        root.querySelector("input[data-unit='height-unit']:checked")?.value ||
        'ft';
      const weightUnit =
        root.querySelector("input[data-unit='weight-unit']:checked")?.value ||
        'lb';
      const height =
        heightUnit === 'ft' ? enteredHeight * 0.3048 : enteredHeight;
      const weight =
        weightUnit === 'lb' ? enteredWeight * 0.45359237 : enteredWeight;
      return { height, weight };
    }

    function initializeUnitRadios() {
      heightUnitRadios.forEach((radio) =>
        radio.addEventListener('change', (event) => {
          if (!event.target.checked) return;
          const heightInput = part('cmp-height');
          const currentHeight = Number(heightInput?.value);
          if (!heightInput?.value || !Number.isFinite(currentHeight)) return;
          heightInput.value = (
            event.target.value === 'm'
              ? currentHeight * 0.3048
              : currentHeight / 0.3048
          ).toFixed(6);
        }),
      );

      weightUnitRadios.forEach((radio) =>
        radio.addEventListener('change', (event) => {
          if (!event.target.checked) return;
          const weightInput = part('cmp-weight');
          const currentWeight = Number(weightInput?.value);
          if (!weightInput?.value || !Number.isFinite(currentWeight)) return;
          weightInput.value = (
            event.target.value === 'kg'
              ? currentWeight * 0.45359237
              : currentWeight / 0.45359237
          ).toFixed(6);
        }),
      );
    }

    function initializeTabs() {
      tabs = [
        part('cmp-tab-model'),
        part('cmp-tab-parts'),
        part('cmp-tab-result'),
      ];
      tabPanels = [
        part('cmp-panel-model'),
        part('cmp-panel-parts'),
        part('cmp-panel-result'),
      ];
      const selectTab = (selectedIndex) => {
        if (selectedIndex !== 1) showPartsPreview(false);
        tabs.forEach((tab, tabIndex) => {
          const selected = selectedIndex === tabIndex;
          tab?.setAttribute('aria-selected', String(selected));
          tab?.setAttribute('tabindex', selected ? '0' : '-1');
          if (tabPanels[tabIndex]) tabPanels[tabIndex].hidden = !selected;
        });
      };
      tabs.forEach((tab, index) => {
        tab?.addEventListener('click', () => selectTab(index));
        tab?.addEventListener('keydown', (event) => {
          if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key))
            return;
          event.preventDefault();
          let nextIndex;
          if (event.key === 'Home') nextIndex = 0;
          else if (event.key === 'End') nextIndex = tabs.length - 1;
          else
            nextIndex =
              (index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) %
              tabs.length;
          selectTab(nextIndex);
          tabs[nextIndex]?.focus();
        });
      });
      selectTab(
        Math.max(
          0,
          tabs.findIndex(
            (tab) => tab?.getAttribute('aria-selected') === 'true',
          ),
        ),
      );
    }

    async function chooseComponents(edit) {
      const detail = resolution.value;
      const app = part('cmp-model-app');
      app.inert = true;
      setStatus(
        detail === 'high'
          ? Drupal.t('Loading high-resolution parts…')
          : Drupal.t('Loading original editor parts…'),
      );
      try {
        const models =
          (edit && drafts.get(detail)) || (await loadPartsModels(detail));
        if (lifetime.signal.aborted) return;
        app.inert = false;
        if (!edit) {
          useDefaultComponents(models);
          confirmComponents();
          showPartsPreview(true);
          part('cmp-continue').focus();
          return;
        }

        showPartsPreview(false);
        if (!drafts.has(detail)) {
          models.forEach((mesh) => {
            originalPositions.set(
              mesh,
              mesh.geometry.attributes.position.array.slice(),
            );
          });
          drafts.set(detail, models);
        }
        app.hidden = true;
        part('cmp-ffd-page').hidden = false;
        initializeFfdViewer();
        resizeFfdViewer();
        if (ffdModels !== models) {
          ffdScene.remove(...ffdModels);
          ffdModels = models;
          ffdScene.add(...models);
          await updateFfdLattice();
        }
        if (lifetime.signal.aborted || part('cmp-ffd-page').hidden) return;
        refreshEditorBase();
        updateEditorView();
        fitFfdCamera();
        requestDraw();
        part('cmp-ffd-back').focus();
        setStatus(Drupal.t('Editor ready. Select points to move.'));
      } catch {
        if (lifetime.signal.aborted) return;
        app.hidden = false;
        part('cmp-ffd-page').hidden = true;
        app.inert = false;
        (options.extra ? resolution : useDefaultPartsButton).focus();
        setStatus(
          Drupal.t(
            'Unable to load the selection. Check access to all parts and try again.',
          ),
          'error',
        );
      } finally {
        app.inert = false;
      }
    }

    function closeFfdComponents() {
      const app = part('cmp-model-app');
      const ffdPage = part('cmp-ffd-page');
      if (ffdPage) ffdPage.hidden = true;
      if (app) app.hidden = false;
      useFfdButton.focus();
    }

    function resizeFfdViewer() {
      if (!ffdRenderer || !ffdCamera) return;
      const viewer = part('cmp-ffd-mrz');
      const bounds = viewer?.getBoundingClientRect();
      const width = Math.max(Math.floor(bounds?.width || 1), 1);
      const height = Math.max(Math.floor(bounds?.height || 750), 1);
      ffdCamera.aspect = width / height;
      ffdCamera.updateProjectionMatrix();
      ffdRenderer.setSize(width, height, false);
      ffdRenderer.domElement.style.display = 'block';
      ffdRenderer.domElement.style.width = '100%';
      ffdRenderer.domElement.style.height = '100%';
    }

    function fitFfdCamera() {
      const box = new THREE.Box3();
      [ffdBaseModel, ...ffdModels].forEach((mesh) => {
        if (mesh?.visible) box.expandByObject(mesh, true);
      });
      if (box.isEmpty()) return;
      const center = box.getCenter(new THREE.Vector3());
      const size = box.getSize(new THREE.Vector3());
      const radius = Math.max(size.length() / 2, 1e-6);
      const distance =
        radius / Math.sin(THREE.MathUtils.degToRad(ffdCamera.fov / 2));
      ffdCamera.position.set(
        center.x + distance / Math.min(1, ffdCamera.aspect),
        center.y,
        center.z,
      );
      ffdCamera.near = radius / 1000;
      ffdCamera.far = radius * 100;
      ffdCamera.updateProjectionMatrix();
      ffdControls.target.copy(center);
      ffdControls.update();
    }

    function attachFfdTransformControls() {
      if (
        !ffdTransformControls ||
        !ffdModels.length ||
        !ffdDeformationData.length
      )
        return;
      const selectedModel = ffdModels[ffdSelectedModel - 1];
      if (!selectedModel) return;
      if (!part('cmp-ffd-transform').checked) return;
      const target = ffdSelectionGroup || ffdLatticeMesh;
      if (!ffdScene || !target?.parent || !ffdScene.getObjectById(target.id))
        return;
      ffdTransformControls.detach();
      ffdTransformControls.attach(target);
    }

    function updateEditorView() {
      const isolated = part('cmp-ffd-isolate').checked;
      const wireframe = part('cmp-ffd-wireframe').checked;
      const base = part('cmp-ffd-base');
      base.disabled = isolated;
      part('cmp-ffd-transparency').disabled = isolated || !base.checked;
      if (ffdBaseModel) ffdBaseModel.visible = !isolated && base.checked;
      ffdModels.forEach((model, index) => {
        model.visible = !isolated || index === ffdSelectedModel - 1;
        model.material.wireframe = wireframe;
      });
    }

    function setFfdTransparency(value) {
      setOpacity(ffdBaseModel, 1 - Number(value) / 100);
    }

    // Restore the actual vertices, including the original undeformed positions.
    // Recalculating from rounded control points can change an exported surface.
    const edits = history();

    function updateHistoryButtons() {
      part('cmp-undo').disabled = !edits.can(-1);
      part('cmp-redo').disabled = !edits.can(1);
    }

    function updatePointLabels() {
      const { options: pointOptions } = part('cmp-points');
      const position = new THREE.Vector3();
      ffdControlPoints.forEach((point, index) => {
        const coordinates = point
          .getWorldPosition(position)
          .toArray()
          .map((value) => value.toFixed(1))
          .join(', ');
        pointOptions[index].text = Drupal.t('Point @number (@coordinates)', {
          '@number': index + 1,
          '@coordinates': coordinates,
        });
      });
    }

    function recordEdit() {
      const model = ffdModels[ffdSelectedModel - 1];
      if (!model || !ffdLatticeMesh || !part('cmp-points').options.length)
        return;
      ffdLatticeMesh.updateMatrix();
      // A click on a handle without a drag must preserve Redo.
      const { current } = edits;
      if (
        current &&
        current.transform.equals(ffdLatticeMesh.matrix) &&
        current.lattice.every(
          (value, i) =>
            value === ffdLatticeGeometry.attributes.position.array[i],
        ) &&
        current.vertices.every(
          (value, i) => value === model.geometry.attributes.position.array[i],
        )
      ) {
        return;
      }
      edits.push({
        transform: ffdLatticeMesh.matrix.clone(),
        lattice: ffdLatticeGeometry.attributes.position.array.slice(),
        vertices: model.geometry.attributes.position.array.slice(),
      });
      updatePointLabels();
      updateHistoryButtons();
    }

    function restoreEdit(step) {
      if (ffdTransformControls.dragging) return;
      const edit = edits.move(step);
      if (!edit) return;
      const selected = [...ffdSelectedControlPoints];
      clearFfdControlPointSelection();
      edit.transform.decompose(
        ffdLatticeMesh.position,
        ffdLatticeMesh.quaternion,
        ffdLatticeMesh.scale,
      );
      const model = ffdModels[ffdSelectedModel - 1];
      [
        [ffdLatticeGeometry, edit.lattice],
        [model.geometry, edit.vertices],
      ].forEach(([geometry, positions]) => {
        geometry.attributes.position.array.set(positions);
        tools.refresh(geometry);
      });
      syncFfdControlPointsFromLattice();
      if (selected.length) setFfdControlPointSelection(selected);
      else attachFfdTransformControls();
      updatePointLabels();
      updateHistoryButtons();
      const button = part(step < 0 ? 'cmp-undo' : 'cmp-redo');
      if (button.disabled) part(step < 0 ? 'cmp-redo' : 'cmp-undo').focus();
      setStatus(
        step < 0
          ? Drupal.t('Part edit undone.')
          : Drupal.t('Part edit restored.'),
      );
    }

    async function updateFfdLattice() {
      edits.clear();
      updateHistoryButtons();
      part('cmp-ffd-accept').disabled = true;
      part('cmp-move').disabled = true;
      ffdLatticeBuildId += 1;
      const buildId = ffdLatticeBuildId;
      setStatus(Drupal.t('Preparing control points…'));
      ffdTransformControls?.detach();
      clearFfdControlPointSelection();
      part('cmp-points').replaceChildren();
      syncSelection();
      [ffdLatticeMesh, ...ffdControlPoints].forEach((item) => {
        if (!item) return;
        ffdScene.remove(item);
        item.geometry.dispose();
        item.material.dispose();
      });
      ffdControlPoints = [];
      ffdLatticeMesh = null;
      ffdLatticeGeometry = null;
      ffdDeformationData = [];
      const selectedModel = ffdModels[ffdSelectedModel - 1];
      if (!selectedModel) return;

      const count = selectedModel.geometry.attributes.position.count / 3;
      part('cmp-editor-resolution').textContent =
        resolution.value === 'high'
          ? Drupal.t('High resolution · @count triangles in this part', {
              '@count': count.toLocaleString(
                document.documentElement.lang || undefined,
              ),
            })
          : Drupal.t('Original parts · @count triangles in this part', {
              '@count': count.toLocaleString(
                document.documentElement.lang || undefined,
              ),
            });
      const box = new THREE.Box3().setFromObject(selectedModel);
      const divisions = Math.max(
        1,
        Number(part('cmp-ffd-divisions')?.value) || 1,
      );
      const size = box.getSize(new THREE.Vector3()).multiplyScalar(1.1);
      // Give a planar component a nonzero grid depth in its own units.
      const minimum = size.length() * 0.05;
      size.max(new THREE.Vector3().setScalar(minimum));
      const center = box.getCenter(new THREE.Vector3());
      const geometry = new THREE.BoxGeometry(
        size.x,
        size.y,
        size.z,
        divisions,
        divisions,
        divisions,
      );
      geometry.translate(center.x, center.y, center.z);
      ffdLatticeGeometry = geometry;
      ffdLatticeMesh = new THREE.Mesh(
        geometry,
        new THREE.MeshBasicMaterial({ color: 0x333333, wireframe: true }),
      );
      ffdScene.add(ffdLatticeMesh);

      const positionAttribute = geometry.getAttribute('position');
      for (let index = 0; index < positionAttribute.count; index += 1) {
        const point = new THREE.Mesh(
          new THREE.SphereGeometry(size.length() * 0.018, 12, 8),
          new THREE.MeshStandardMaterial({ color: 0x777777 }),
        );
        point.position.fromBufferAttribute(positionAttribute, index);
        point.userData.vertexIndex = index;
        point.visible = ffdLatticeMesh.visible;
        ffdControlPoints.push(point);
        ffdScene.add(point);
      }

      const bindings = await tools.prepare(
        selectedModel,
        center,
        size,
        geometry,
        () => buildId !== ffdLatticeBuildId || lifetime.signal.aborted,
      );
      if (buildId !== ffdLatticeBuildId || lifetime.signal.aborted) return;
      ffdDeformationData = bindings;
      attachFfdTransformControls();
      requestDraw();
      part('cmp-points').replaceChildren(
        ...ffdControlPoints.map((point, index) => new Option('', index)),
      );
      part('cmp-ffd-accept').disabled = false;
      syncSelection();
      recordEdit();
      if (part('cmp-ffd-page').hidden) return;
      setStatus(
        Drupal.t('Control points ready. Select one or more points to move.'),
      );
    }

    function updateFfdDeformedGeometry() {
      const mesh = ffdModels[ffdSelectedModel - 1];
      if (mesh && ffdDeformationData.length)
        tools.deform(mesh, ffdDeformationData, ffdControlPoints);
    }

    function syncFfdControlPointsFromLattice() {
      if (!ffdLatticeMesh || !ffdLatticeGeometry) return;
      const position = ffdLatticeGeometry.getAttribute('position');
      ffdControlPoints.forEach((point, index) => {
        const worldPosition = new THREE.Vector3().fromBufferAttribute(
          position,
          index,
        );
        ffdLatticeMesh.localToWorld(worldPosition);
        point.position.copy(
          point.parent
            ? point.parent.worldToLocal(worldPosition)
            : worldPosition,
        );
      });
    }

    function syncFfdLatticeFromControlPoint(point) {
      if (!ffdLatticeMesh || !ffdLatticeGeometry) return;
      const worldPosition = point.getWorldPosition(new THREE.Vector3());
      const localPosition = ffdLatticeMesh.worldToLocal(worldPosition);
      ffdLatticeGeometry
        .getAttribute('position')
        .setXYZ(
          point.userData.vertexIndex,
          localPosition.x,
          localPosition.y,
          localPosition.z,
        );
      ffdLatticeGeometry.getAttribute('position').needsUpdate = true;
      ffdLatticeGeometry.computeVertexNormals();
    }

    function updateFfdControlPointSelectionAppearance() {
      const selected = new Set(ffdSelectedControlPoints);
      ffdControlPoints.forEach((point) => {
        if (point.material?.color) {
          point.material.color.set(selected.has(point) ? 0xffc107 : 0x777777);
        }
      });
    }

    function clearFfdControlPointSelection() {
      if (ffdSelectionGroup) {
        [...ffdSelectionGroup.children].forEach((point) =>
          ffdScene.attach(point),
        );
        ffdScene.remove(ffdSelectionGroup);
        ffdSelectionGroup = null;
      }
      ffdSelectedControlPoints = [];
      updateFfdControlPointSelectionAppearance();
    }

    function setFfdControlPointSelection(points) {
      clearFfdControlPointSelection();
      if (!points.length) {
        ffdTransformControls.detach();
        syncSelection();
        return;
      }

      const center = points
        .reduce(
          (sum, point) => sum.add(point.getWorldPosition(new THREE.Vector3())),
          new THREE.Vector3(),
        )
        .multiplyScalar(1 / points.length);
      ffdSelectionGroup = new THREE.Group();
      ffdSelectionGroup.position.copy(center);
      ffdScene.add(ffdSelectionGroup);
      points.forEach((point) => ffdSelectionGroup.attach(point));
      ffdSelectedControlPoints = points;
      updateFfdControlPointSelectionAppearance();
      attachFfdTransformControls();
      syncSelection();
    }

    function selectFfdControlPoint(event) {
      if (
        !ffdRenderer ||
        !ffdCamera ||
        !ffdControlPoints.length ||
        !ffdDeformationData.length
      )
        return;
      const bounds = ffdRenderer.domElement.getBoundingClientRect();
      const pointer = new THREE.Vector2(
        ((event.clientX - bounds.left) / bounds.width) * 2 - 1,
        -((event.clientY - bounds.top) / bounds.height) * 2 + 1,
      );
      const raycaster = new THREE.Raycaster();
      raycaster.setFromCamera(pointer, ffdCamera);
      const hit = raycaster.intersectObjects(ffdControlPoints, false)[0];
      if (!hit) return;
      if (!hit.object.parent || !ffdScene.getObjectById(hit.object.id)) return;
      const point = hit.object;
      const selection = event.shiftKey ? [...ffdSelectedControlPoints] : [];
      const selectedIndex = selection.indexOf(point);
      if (event.shiftKey && selectedIndex >= 0) {
        selection.splice(selectedIndex, 1);
      } else {
        selection.push(point);
      }
      setFfdControlPointSelection(selection);
    }

    // Clone the current morphed base without the main camera's centering offset.
    function refreshEditorBase() {
      if (!defaultBaseMesh) return;
      if (ffdBaseModel) {
        ffdScene.remove(ffdBaseModel);
        ffdBaseModel.geometry.dispose();
        ffdBaseModel.material.dispose();
      }
      ffdBaseModel = new THREE.Mesh(
        defaultBaseMesh.geometry.clone(),
        new THREE.MeshNormalMaterial({ side: THREE.DoubleSide }),
      );
      ffdScene.add(ffdBaseModel);
      setFfdTransparency(part('cmp-ffd-transparency').value);
    }

    function prepareComponents(coordinates, triangleCount) {
      if (coordinates.length !== triangleCount * 9)
        throw new Error('Incomplete part.');
      const geometry = new THREE.BufferGeometry();
      geometry.setAttribute(
        'position',
        new THREE.BufferAttribute(coordinates, 3),
      );
      validateGeometry(geometry);
      geometry.computeVertexNormals();
      const mesh = new THREE.Mesh(
        geometry,
        new THREE.MeshNormalMaterial({
          side: THREE.DoubleSide,
          transparent: true,
          opacity: 0.5,
        }),
      );
      // Apply the reviewed alignment in the same order as the scene preview.
      mesh.position.fromArray(options.position);
      mesh.rotation.set(...options.rotation.map(THREE.MathUtils.degToRad));
      return mesh;
    }

    function initializeFfdViewer() {
      if (ffdViewerInitialized) return;
      const viewer = part('cmp-ffd-mrz');
      if (!viewer) return;

      ffdScene = new THREE.Scene();
      ffdCamera = new THREE.PerspectiveCamera(50, 1, 0.1, 100000);
      ffdRenderer = new THREE.WebGLRenderer({ antialias: true, alpha: true });
      ffdRenderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
      viewer.replaceChildren(ffdRenderer.domElement);
      ffdControls = new OrbitControls(ffdCamera, ffdRenderer.domElement);
      ffdControls.enableDamping = true;
      ffdTransformControls = new TransformControls(
        ffdCamera,
        ffdRenderer.domElement,
      );
      ffdTransformControls.setMode('translate');
      ffdTransformControls.setSize(0.9);
      ffdTransformControls.addEventListener('dragging-changed', (event) => {
        ffdControls.enabled = !event.value;
        if (!event.value && edits.current) recordEdit();
      });
      ffdTransformControls.addEventListener('objectChange', () => {
        if (ffdSelectedControlPoints.length) {
          ffdSelectedControlPoints.forEach((point) =>
            syncFfdLatticeFromControlPoint(point),
          );
        } else {
          syncFfdControlPointsFromLattice();
        }
        updateFfdDeformedGeometry();
        syncSelection();
      });
      ffdRenderer.domElement.addEventListener(
        'pointerdown',
        selectFfdControlPoint,
      );
      ffdScene.add(ffdTransformControls.getHelper());
      ffdScene.add(new THREE.HemisphereLight(0xffffff, 0x333333, 2));
      const keyLight = new THREE.DirectionalLight(0xffffff, 2);
      keyLight.position.set(100, 100, 100);
      ffdScene.add(keyLight);
      resizeFfdViewer();
      if (typeof ResizeObserver === 'function') {
        observer.observe(viewer);
      }

      ffdViewerInitialized = true;
      ffdControls.addEventListener('change', requestDraw);
      ffdTransformControls.addEventListener('change', requestDraw);
      ffdRenderer.domElement.addEventListener(
        'webglcontextrestored',
        requestDraw,
      );
      requestDraw();
    }

    function initializeFfdPanel() {
      const acceptButton = part('cmp-ffd-accept');
      acceptButton?.addEventListener('click', acceptFfdComponents);
      part('cmp-ffd-model')?.addEventListener('change', (event) => {
        ffdSelectedModel = Number(event.target.selectedIndex) + 1;
        updateEditorView();
        if (part('cmp-ffd-isolate').checked) fitFfdCamera();
        updateFfdLattice();
      });
      part('cmp-ffd-base').addEventListener('change', updateEditorView);
      part('cmp-ffd-wireframe').addEventListener('change', updateEditorView);
      part('cmp-ffd-reset').addEventListener('click', fitFfdCamera);
      part('cmp-ffd-isolate').addEventListener('change', () => {
        updateEditorView();
        fitFfdCamera();
      });
      part('cmp-ffd-transform')?.addEventListener('change', (event) => {
        if (!ffdTransformControls) return;
        ffdTransformControls.visible = event.target.checked;
        if (event.target.checked) attachFfdTransformControls();
        else ffdTransformControls.detach();
      });
      part('cmp-ffd-divisions')?.addEventListener('change', updateFfdLattice);
      part('cmp-ffd-transparency')?.addEventListener('input', (event) => {
        setFfdTransparency(event.target.value);
      });
    }

    function initializeMorphControls() {
      const inputs = options.morphs.map((control, index) => {
        const slider = part(`cmp-morph-${index}`);
        const number = slider
          .closest('.composite-row')
          .querySelector('input[type="number"]');
        return { control, slider, number };
      });
      const blends = inputs.filter(({ control }) => control.blend);
      function updateLimits() {
        if (!blends.length) return;
        const total = blends.reduce(
          (sum, { slider }) => sum + Number(slider.value),
          0,
        );
        const remaining = Math.max(0, 100 - total);
        part('cmp-remaining').textContent = Drupal.t('@count% available', {
          '@count': remaining,
        });
        blends.forEach(({ slider, number }) => {
          const max = String(remaining + Number(slider.value));
          slider.max = max;
          number.max = max;
        });
      }

      inputs.forEach(({ control, slider, number }, index) => {
        const refresh = () => {
          if (control.unit)
            slider.setAttribute('aria-valuetext', slider.value + control.unit);
          updateLimits();
        };
        const apply = (value) => {
          // Use browser step and range constraints for both input methods.
          slider.value = value;
          number.value = slider.value;
          setDefaultMorphValue(index, slider.value);
          refresh();
          updateSelectedModelOptions();
        };
        slider.addEventListener('input', () => apply(slider.value));
        number.addEventListener('input', () => {
          if (number.value && number.validity.valid) apply(number.value);
        });
        number.addEventListener('change', () =>
          apply(number.value || slider.value),
        );
        refresh();
      });
    }

    async function initializeApplication() {
      alertBox = part('cmp-alert');
      progressPanel = part('cmp-progress-panel');
      statusText = part('cmp-status');
      progress = part('cmp-progress');
      progressText = part('cmp-progress-text');
      setStatus(Drupal.t('Loading model…'));
      viewerElement = part('cmp-viewer');
      autorotateButton = part('cmp-autorotate');
      orbitButton = part('cmp-orbit');
      transparencySlider = part('cmp-transparency');
      resetModelButton = part('cmp-reset-model');
      baseModelSelect = part('cmp-base-model');
      heightUnitRadios = root.querySelectorAll(
        "input[data-unit='height-unit']",
      );
      weightUnitRadios = root.querySelectorAll(
        "input[data-unit='weight-unit']",
      );
      useFfdButton = part('cmp-use-ffd');
      useDefaultPartsButton = part('cmp-use-default-parts');
      serviceOptions = part('cmp-result-options');
      serviceResults = part('cmp-result-results');
      const serviceResultsBack = part('cmp-result-results-back');
      const saveSurfaceButton = part('cmp-save-surface');
      const viewSurfaceButton = part('cmp-view-surface');
      const ffdBackButton = part('cmp-ffd-back');

      checkPaths();
      const [three, obj, orbit, transform, stl, exporter] = await Promise.all([
        import(`${options.vendor}three.js`),
        import(`${options.vendor}OBJLoader.js`),
        import(`${options.vendor}OrbitControls.js`),
        import(`${options.vendor}TransformControls.js`),
        routes && import(`${options.vendor}STLLoader.js`),
        routes && import(`${options.vendor}STLExporter.js`),
      ]);
      if (lifetime.signal.aborted) return;
      THREE = three;
      tools = makeGeometry(THREE);
      STLLoader = stl?.STLLoader;
      STLExporter = exporter?.STLExporter;
      OBJLoader = obj.OBJLoader;
      OrbitControls = orbit.OrbitControls;
      TransformControls = transform.TransformControls;
      baseModelSelect.selectedIndex = 0;
      transparencySlider.value = options.transparency;
      resolution.value = options.detail;
      if (routes && serviceResults) {
        part('cmp-stop').addEventListener('click', () => pending?.abort());
        part('cmp-accept').addEventListener('click', () => {
          const dimensions = reviewDimensions();
          if (!dimensions) return;
          const { height, weight } = dimensions;
          part('cmp-measurements').textContent = Drupal.t(
            'Generator inputs (rounded): @height m and @weight kg.',
            {
              '@height': height.toFixed(4),
              '@weight': weight.toFixed(4),
            },
          );
          part('cmp-contents').textContent = Drupal.t(
            'The STL includes the selected parts (@selection) and the generated surface. It excludes the base.',
            {
              '@selection': part('cmp-selected-parts').textContent,
            },
          );
          part('cmp-mesh-summary').textContent = '';
          showGenerationResults(true);
          part('cmp-review').focus();
        });
        serviceResultsBack.addEventListener('click', () => {
          showGenerationResults(false);
          part('cmp-height').focus();
        });
        saveSurfaceButton.addEventListener('click', () => finish(true));
        viewSurfaceButton.addEventListener('click', () => finish(false));
      }
      autorotateButton.addEventListener('click', () =>
        setAutorotation(!controls.autoRotate),
      );
      part('cmp-enable-gestures').addEventListener('click', () => {
        setOrbitControls(true);
        viewerElement.focus({ preventScroll: true });
      });
      orbitButton.addEventListener('click', () =>
        setOrbitControls(!isOrbitEnabled),
      );
      transparencySlider.addEventListener('input', (event) =>
        setTransparency(event.target.value),
      );
      resetModelButton.addEventListener('click', resetGeneratedModel);
      part('cmp-back-model').addEventListener('click', () => {
        part('cmp-tab-model').click();
        baseModelSelect.focus();
      });
      part('cmp-back-parts').addEventListener('click', () => {
        part('cmp-tab-parts').click();
        if (defaultComponentsGroup) {
          resolution.value = defaultComponentsGroup.userData.resolution;
          showPartsPreview(true);
          part('cmp-continue').focus();
        } else if (mainFfdPartGroup) {
          resolution.value = mainFfdPartGroup.userData.resolution;
          useFfdButton.focus();
        } else {
          (options.extra ? resolution : useDefaultPartsButton).focus();
        }
      });
      part('cmp-continue').addEventListener('click', goResult);
      resolution.addEventListener('change', () => showPartsPreview(false));
      useDefaultPartsButton.addEventListener('click', () =>
        chooseComponents(false),
      );
      useFfdButton.addEventListener('click', () => chooseComponents(true));
      ffdBackButton.addEventListener('click', () => {
        closeFfdComponents();
        setStatus(
          Drupal.t(
            'Your draft is available in the editor until you leave this page. The model selection has not changed.',
          ),
        );
      });
      initializeFfdPanel();
      baseModelSelect.addEventListener('change', () => {
        updateSelectedModelOptions();
        loadBaseModel(baseModelSelect.value);
      });
      initializeTabs();
      initializeUnitRadios();
      initializeMorphControls();
      updateSelectedModelOptions();
      initializeViewer();
      part('cmp-axis').addEventListener('change', updateCutaway);
      part('cmp-depth').addEventListener('input', updateCutaway);
      serviceOptions.querySelectorAll('input').forEach((input) => {
        input.addEventListener('input', () => {
          if (modelMesh) {
            clearResult();
            updateCutaway();
          }
        });
      });
      part('cmp-model-app').hidden = false;
      part('cmp-instructions').hidden = false;
      observer.observe(viewerElement);
      const points = part('cmp-points');
      points.addEventListener('change', () => {
        setFfdControlPointSelection(
          Array.from(
            points.selectedOptions,
            (option) => ffdControlPoints[option.value],
          ),
        );
      });
      part('cmp-undo').addEventListener('click', () => restoreEdit(-1));
      part('cmp-redo').addEventListener('click', () => restoreEdit(1));
      part('cmp-move').addEventListener('click', () => {
        if (!ffdSelectionGroup) {
          points.focus();
          setStatus(Drupal.t('Select control points first.'), 'error');
          return;
        }
        const axes = ['x', 'y', 'z'];
        for (let i = 0; i < axes.length; i += 1) {
          const axis = axes[i];
          if (!Number.isFinite(part(`cmp-${axis}`).valueAsNumber)) {
            part(`cmp-${axis}`).focus();
            return;
          }
        }
        if (
          ['x', 'y', 'z'].every(
            (axis) =>
              ffdSelectionGroup.position[axis] ===
              part(`cmp-${axis}`).valueAsNumber,
          )
        ) {
          setStatus(
            Drupal.t('The selected points are already at these coordinates.'),
          );
          return;
        }
        ['x', 'y', 'z'].forEach((axis) => {
          ffdSelectionGroup.position[axis] = part(`cmp-${axis}`).valueAsNumber;
        });
        ffdTransformControls.dispatchEvent({ type: 'objectChange' });
        recordEdit();
        setStatus(Drupal.t('Moved selected points.'));
      });
      root.querySelectorAll('[data-camera]').forEach((button) =>
        button.addEventListener('click', () => {
          const editor = button.closest('[data-part="cmp-ffd-page"]');
          const view = editor ? ffdCamera : camera;
          const cameraControls = editor ? ffdControls : controls;
          if (!cameraControls) return;
          const offset = new THREE.Spherical().setFromVector3(
            view.position.clone().sub(cameraControls.target),
          );
          switch (button.dataset.camera) {
            case 'left':
              offset.theta -= Math.PI / 12;
              break;
            case 'right':
              offset.theta += Math.PI / 12;
              break;
            case 'up':
              offset.phi -= Math.PI / 12;
              break;
            case 'down':
              offset.phi += Math.PI / 12;
              break;
            case 'in':
              offset.radius /= 1.2;
              break;
            case 'out':
              offset.radius *= 1.2;
              break;
            default:
              return;
          }
          offset.makeSafe();
          view.position.setFromSpherical(offset).add(cameraControls.target);
          cameraControls.update();
        }),
      );
      const app = part('cmp-model-app');
      app.inert = true;
      try {
        await loadDefaultModel();
        if (lifetime.signal.aborted) return;
        if (!defaultBaseMesh) throw new Error('Base unavailable.');

        setStatus(
          Drupal.t('Model ready. Drag to rotate or use the camera buttons.'),
        );
        root.dataset.state = 'ready';
        requestDraw();
      } finally {
        app.inert = false;
      }
      if (document.activeElement === document.body)
        part('cmp-tab-model').focus();
    }
    function syncSelection() {
      part('cmp-move').disabled = !ffdSelectionGroup;
      Array.from(part('cmp-points').options).forEach((option) => {
        option.selected = ffdSelectedControlPoints.includes(
          ffdControlPoints[option.value],
        );
      });
      ['x', 'y', 'z'].forEach((axis) => {
        const input = part(`cmp-${axis}`);
        input.disabled = !ffdSelectionGroup;
        input.value = ffdSelectionGroup?.position[axis] ?? '';
      });
    }
    lifetime.signal.addEventListener('abort', () => {
      observer.disconnect();
      ffdLatticeBuildId += 1;
      defaultModelLoadId += 1;
      cancelAnimationFrame(animationFrame);
      // Detached drafts still own GPU resources.
      Array.from(drafts.values()).forEach((models) => {
        if (models !== ffdModels) ffdScene?.add(...models);
      });
      drafts.clear();
      const disposeObject = (node) => {
        node.geometry?.dispose();
        if (node.material)
          [].concat(node.material).forEach((material) => material.dispose());
      };
      if (modelMesh && !modelMesh.parent) disposeObject(modelMesh);
      [scene, ffdScene].forEach((group) => group?.traverse(disposeObject));
      [
        controls,
        ffdControls,
        ffdTransformControls,
        renderer,
        ffdRenderer,
      ].forEach((item) => {
        item?.dispose();
      });
      // Dialog previews can open repeatedly. Release their GPU contexts
      // immediately, even if the browser has not collected the removed DOM.
      renderer?.forceContextLoss();
      ffdRenderer?.forceContextLoss();
      delete root.dataset.state;
      root.replaceChildren(...initial.childNodes);
    });
    initializeApplication().catch(() => {
      if (lifetime.signal.aborted) return;
      root.dataset.state = 'error';
      part('cmp-model-app').hidden = true;
      setStatus(
        Drupal.t(
          'The model could not open. Check your access to the scene and WebGL support, then reload.',
        ),
        'error',
      );
    });
  }
})(Drupal, once);
