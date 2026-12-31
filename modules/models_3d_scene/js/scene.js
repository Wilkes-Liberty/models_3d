/**
 * @file
 * Edit and explore model assemblies with the same local rendering engine.
 */
/**
 * @param {object} Drupal
 *   Drupal behavior and translation API.
 * @param {Function} once
 *   Drupal behavior initialization guard.
 */
((Drupal, once) => {
  const sessions = new WeakMap();
  const clamp = (value, min, max) => Math.min(max, Math.max(min, value));
  const rounded = (value) => Number(value.toFixed(6));

  function el(parent, tag, style, text) {
    const node = document.createElement(tag);
    if (style) node.className = `msc-${style}`;
    if (text !== undefined) node.textContent = text;
    parent.append(node);
    return node;
  }

  function button(parent, label, action, style = 'button') {
    const control = el(parent, 'button', style, label);
    control.type = 'button';
    control.addEventListener('click', action);
    return control;
  }

  function field(parent, title, type, value, attributes = {}) {
    const label = el(parent, 'label', type === 'checkbox' ? 'check' : 'field');
    const input = el(label, 'input');
    input.type = type;
    if (type === 'checkbox') input.checked = value;
    else input.value = value;
    Object.assign(input, attributes);
    const text = el(label, 'span', '', title);
    if (type !== 'checkbox') label.prepend(text);
    return input;
  }

  function select(parent, title, entries, value, onChange) {
    const label = el(parent, 'label', 'field');
    el(label, 'span', '', title);
    const list = el(label, 'select');
    Object.entries(entries).forEach(([key, text]) => {
      el(list, 'option', '', text).value = key;
    });
    list.value = value;
    list.addEventListener('change', () => onChange(list.value));
    return list;
  }

  function details(parent, label, open = false) {
    const panel = el(parent, 'details');
    panel.open = open;
    el(panel, 'summary', '', label);
    return el(panel, 'div', 'inset');
  }

  async function build(root, config, session, status) {
    const { signal } = session;
    const { edit, urls, vendor, profiles } = config;
    let { manifest } = config;
    const hidden = root
      .closest('form')
      ?.querySelector('[name="scene_manifest"]');
    if (edit && !hidden) throw new Error('Missing scene field');
    if (
      !vendor.startsWith('/') ||
      new URL(vendor, window.location.href).origin !== window.location.origin
    )
      throw new Error('Invalid library path');
    const [T, obj, stl] = await Promise.all([
      import(`${vendor}three.js`),
      import(`${vendor}OBJLoader.js`),
      import(`${vendor}STLLoader.js`),
    ]);
    signal.throwIfAborted();
    const shell = el(root, 'div', 'shell');
    signal.addEventListener('abort', () => shell.remove(), { once: true });
    const hero = el(shell, 'div', 'hero');
    const preview = edit ? el(hero, 'div', 'preview') : null;
    const stage = el(hero, 'div', 'stage');
    const canvas = el(stage, 'canvas');
    canvas.tabIndex = 0;
    canvas.setAttribute(
      'aria-label',
      Drupal.t(
        '3D scene. Arrow keys rotate, Shift and arrows pan, plus and minus zoom, Home resets.',
      ),
    );
    const renderer = new T.WebGLRenderer({
      canvas,
      alpha: true,
      antialias: true,
    });
    renderer.setPixelRatio(Math.min(2, window.devicePixelRatio || 1));
    const scene = new T.Scene();
    const camera = new T.OrthographicCamera(-1, 1, 1, -1, 0.01, 100);
    const pivot = new T.Group();
    const assembly = new T.Group();
    scene.add(pivot);
    pivot.add(assembly);
    const keyLight = new T.DirectionalLight(0xfff9ed, 2.1);
    keyLight.position.set(3, 5, 6);
    const rim = new T.DirectionalLight(0xc2e5ff, 1.45);
    rim.position.set(-4, 1, -3);
    scene.add(new T.HemisphereLight(0xffffff, 0xa1b3c4, 1.65), keyLight, rim);
    const objects = new Map();
    const localBounds = new Map();
    const surface = new Map();
    let frame;
    let tools;
    signal.addEventListener(
      'abort',
      () => {
        cancelAnimationFrame(frame);
        assembly.traverse((node) => node.geometry?.dispose());
        surface.forEach((material) => material.dispose());
        renderer.dispose();
      },
      { once: true },
    );
    const { parts } = manifest;
    const defaults = new Set(
      parts.filter((part) => part.visible).map((part) => part.file),
    );
    function partName(part) {
      return part.group ? `${part.group} / ${part.label}` : part.label;
    }
    let cursor = 0;
    let done = 0;
    let total = 0;
    // Keep at most three component downloads in progress at a time.
    async function next() {
      if (cursor >= parts.length) return;
      const { file } = parts[cursor];
      cursor += 1;
      if (!Object.hasOwn(urls, file)) throw new Error('Missing component');
      const data = await Drupal.models3d.readBytes(
        urls[file],
        100663296,
        signal,
      );
      signal.throwIfAborted();
      total += data.byteLength;
      if (total > 100663296) throw new Error('Oversized scene');
      const material = new T.MeshStandardMaterial({
        side: T.DoubleSide,
        roughness: 0.63,
        metalness: 0.05,
      });
      surface.set(file, material);
      const mesh = /\.obj$/i.test(file)
        ? new obj.OBJLoader().parse(new TextDecoder().decode(data))
        : new T.Mesh(new stl.STLLoader().parse(data), material);
      mesh.traverse((child) => {
        if (!child.isMesh) return;
        if (child.material !== material) {
          [child.material].flat().forEach((previous) => previous.dispose());
          child.material = material;
        }
        if (!child.geometry.attributes.normal)
          child.geometry.computeVertexNormals();
        child.userData.part = file;
      });
      localBounds.set(file, new T.Box3().setFromObject(mesh));
      assembly.add(mesh);
      objects.set(file, mesh);
      done += 1;
      status.textContent = Drupal.t('Loading parts… @done of @count', {
        '@done': done,
        '@count': parts.length,
      });
      return next();
    }
    await Promise.all(Array.from({ length: 3 }, next));
    signal.throwIfAborted();
    const home = () => ({ x: 0, y: 0, zoom: 1, pan: [0, 0] });
    let view = home();
    let selected =
      manifest.parts.find((part) => part.visible)?.file ||
      manifest.parts[0].file;
    let highlight = false;
    const find = (file) => manifest.parts.find((part) => part.file === file);
    const summary = el(stage, 'span', 'counter');
    const marker = el(stage, 'span', 'marker');
    marker.hidden = true;
    let activeNote;
    const empty = el(
      stage,
      'div',
      'empty',
      Drupal.t('No parts are visible. Check visibility and opacity.'),
    );
    if (edit) {
      empty.setAttribute('role', 'alert');
      empty.tabIndex = -1;
      hidden.form.addEventListener(
        'submit',
        (event) => {
          if (empty.hidden) return;
          event.preventDefault();
          empty.focus();
        },
        { capture: true, signal },
      );
    }
    const bar = el(hero, 'div', 'tools');
    const percent = el(bar, 'span', 'percent');
    const plane = new T.Plane(new T.Vector3(1, 0, 0), 0);
    let cutAxis = '';
    let cutDepth = 0;

    function draw() {
      frame = undefined;
      if (signal.aborted) return;
      const { clientWidth: w, clientHeight: h } = stage;
      if (!w || !h) return;
      const unit = Math.min(w, h) / 1.1;
      if (
        canvas.clientWidth !== w ||
        canvas.clientHeight !== h ||
        canvas.width !== Math.floor(w * renderer.getPixelRatio()) ||
        canvas.height !== Math.floor(h * renderer.getPixelRatio())
      )
        renderer.setSize(w, h, false);
      camera.left = -w / unit;
      camera.right = w / unit;
      camera.top = h / unit;
      camera.bottom = -h / unit;
      camera.zoom = view.zoom;
      pivot.rotation.set(view.x, view.y, 0);
      pivot.position.set(view.pan[0], -view.pan[1], 0);
      pivot.updateMatrixWorld(true);
      const box = new T.Box3();
      objects.forEach((mesh) => {
        if (mesh.visible) box.expandByObject(mesh);
      });
      const radius = box.isEmpty()
        ? 2
        : Math.max(Math.abs(box.min.z), Math.abs(box.max.z)) + 2;
      camera.position.z = radius;
      camera.far = 2 * radius;
      camera.updateProjectionMatrix();
      if (cutAxis && !box.isEmpty()) {
        plane.normal.set(0, 0, 0)[cutAxis] = 1;
        plane.constant = -(
          box.min[cutAxis] +
          (box.max[cutAxis] - box.min[cutAxis]) * ((cutDepth + 100) / 200)
        );
        renderer.clippingPlanes = [plane];
      } else renderer.clippingPlanes = [];
      percent.textContent = `${Math.round(view.zoom * 100)}%`;
      renderer.render(scene, camera);
      tools?.draw?.();
      marker.hidden = true;
      if (activeNote && objects.get(activeNote.part)?.visible) {
        const center = new T.Box3()
          .setFromObject(objects.get(activeNote.part))
          .getCenter(new T.Vector3())
          .project(camera);
        if (Math.abs(center.x) <= 1 && Math.abs(center.y) <= 1) {
          marker.hidden = false;
          marker.style.left = `${(center.x + 1) * 50}%`;
          marker.style.top = `${(1 - center.y) * 50}%`;
          marker.textContent = String(manifest.notes.indexOf(activeNote) + 1);
        }
      }
    }

    function queue() {
      if (!frame && !signal.aborted) frame = requestAnimationFrame(draw);
    }
    const observer = new ResizeObserver(queue);
    observer.observe(stage);
    signal.addEventListener('abort', () => observer.disconnect(), {
      once: true,
    });
    const initial = edit ? JSON.parse(JSON.stringify(manifest)) : null;
    let comparing = false;
    let compare;
    function update() {
      // Frame the visible assembly in model units before applying the camera.
      // Derive this frame from the manifest on every edit and on reopen so
      // saved views and Home share one origin without moving individual parts.
      const bounds = new T.Box3();
      let count = 0;
      const display = comparing ? initial : manifest;
      display.parts.forEach((part) => {
        const mesh = objects.get(part.file);
        const material = surface.get(part.file);
        mesh.visible = part.visible && part.opacity > 0;
        mesh.position.fromArray(part.position);
        mesh.rotation.set(...part.rotation.map(T.MathUtils.degToRad));
        mesh.scale.setScalar(part.scale);
        if (mesh.visible) {
          count += 1;
          mesh.updateMatrix();
          bounds.union(
            localBounds.get(part.file).clone().applyMatrix4(mesh.matrix),
          );
        }
        material.color.set(part.color);
        material.opacity = part.opacity;
        material.transparent = part.opacity < 1;
        material.depthWrite = !material.transparent;
        material.emissive.setHex(
          !comparing && highlight && selected === part.file ? 0x12494b : 0,
        );
      });
      if (count) {
        const sphere = bounds.getBoundingSphere(new T.Sphere());
        if (!Number.isFinite(sphere.radius) || sphere.radius <= 0)
          throw new Error('Invalid bounds');
        assembly.scale.setScalar(1 / sphere.radius);
        assembly.position
          .copy(sphere.center)
          .multiplyScalar(-1 / sphere.radius);
      }
      empty.hidden = count > 0;
      summary.textContent = Drupal.t('@shown of @all visible', {
        '@shown': count,
        '@all': parts.length,
      });
      queue();
    }

    if (preview) {
      el(preview, 'strong', '', Drupal.t('Live preview'));
      compare = button(preview, Drupal.t('Compare original settings'), () => {
        comparing = !comparing;
        compare.setAttribute('aria-pressed', String(comparing));
        compare.textContent = comparing
          ? Drupal.t('Return to my edits')
          : Drupal.t('Compare original settings');
        status.textContent = comparing
          ? Drupal.t(
              'Showing the opening part settings at the current angle. Editing a part returns to the live preview.',
            )
          : Drupal.t('Showing your current settings.');
        update();
      });
      compare.setAttribute('aria-pressed', 'false');
    }
    function move({ x = 0, y = 0, pan = [0, 0], zoom = 1, reset = false }) {
      if (reset) {
        view = home();
        activeNote = undefined;
        highlight = false;
        update();
      } else {
        view.x = (view.x + x) % (2 * Math.PI);
        view.y = (view.y + y) % (2 * Math.PI);
        view.pan = view.pan.map((v, i) => clamp(v + pan[i] / view.zoom, -5, 5));
        view.zoom = clamp(view.zoom * zoom, 0.25, 8);
      }
      queue();
    }
    const cameraAction = (parent, label, action) =>
      button(parent, label, () => {
        move(action);
        status.textContent = Drupal.t(
          'Zoom @zoom%. Horizontal rotation @h°. Vertical rotation @v°.',
          {
            '@zoom': Math.round(100 * view.zoom),
            '@h': Math.round(T.MathUtils.radToDeg(view.y)),
            '@v': Math.round(T.MathUtils.radToDeg(view.x)),
          },
        );
      });
    const out = cameraAction(bar, Drupal.t('Zoom out'), { zoom: 1 / 1.2 });
    bar.insertBefore(out, percent);
    cameraAction(bar, Drupal.t('Zoom in'), { zoom: 1.2 });
    cameraAction(bar, Drupal.t('Reset view'), { reset: true });
    button(bar, Drupal.t('Fit visible'), () => {
      // Apply pending camera changes before measuring the projected extent.
      pivot.rotation.set(view.x, view.y, 0);
      pivot.position.set(view.pan[0], -view.pan[1], 0);
      pivot.updateMatrixWorld(true);
      const bounds = new T.Box3();
      manifest.parts.forEach((part) => {
        if (part.visible && part.opacity > 0)
          bounds.expandByObject(objects.get(part.file));
      });
      if (bounds.isEmpty()) return;
      const center = bounds.getCenter(new T.Vector3());
      const extent = bounds.getSize(new T.Vector3());
      view.pan = [
        clamp(view.pan[0] - center.x, -5, 5),
        clamp(view.pan[1] + center.y, -5, 5),
      ];
      view.zoom = clamp(2 / Math.max(extent.x, extent.y), 0.25, 8);
      queue();
    });
    if (shell.requestFullscreen && document.fullscreenEnabled) {
      const expand = button(bar, Drupal.t('Expand'), async () => {
        try {
          if (document.fullscreenElement === shell)
            await document.exitFullscreen();
          else await shell.requestFullscreen();
        } catch {
          status.textContent = Drupal.t('Full screen is unavailable.');
        }
      });
      document.addEventListener(
        'fullscreenchange',
        () => {
          expand.textContent =
            document.fullscreenElement === shell
              ? Drupal.t('Exit full screen')
              : Drupal.t('Expand');
        },
        { signal },
      );
    }
    el(
      hero,
      'p',
      'hint',
      Drupal.t(
        'Drag to rotate. Shift-drag to pan. Click the model, then scroll to zoom. On touchscreens, pinch to zoom and drag with two fingers to pan.',
      ),
    );
    const gestures = details(hero, Drupal.t('Camera controls'));
    el(
      gestures,
      'p',
      'hint',
      Drupal.t(
        'Focus the model and use the arrow keys to rotate. Hold Shift to pan. Use + and − to zoom or Home to reset.',
      ),
    );
    const directions = el(gestures, 'div', 'tools');
    cameraAction(directions, Drupal.t('Rotate left'), { y: -0.25 });
    cameraAction(directions, Drupal.t('Rotate right'), { y: 0.25 });
    cameraAction(directions, Drupal.t('Tilt up'), { x: -0.25 });
    cameraAction(directions, Drupal.t('Tilt down'), { x: 0.25 });
    cameraAction(directions, Drupal.t('Pan left'), { pan: [-0.15, 0] });
    cameraAction(directions, Drupal.t('Pan right'), { pan: [0.15, 0] });
    cameraAction(directions, Drupal.t('Pan up'), { pan: [0, -0.15] });
    cameraAction(directions, Drupal.t('Pan down'), { pan: [0, 0.15] });
    if (edit || manifest.controls.cutaway) {
      const cut = details(hero, Drupal.t('Cross section'));
      let depth;
      const axis = select(
        cut,
        Drupal.t('Slice direction'),
        {
          '': Drupal.t('Off'),
          x: Drupal.t('Left to right'),
          y: Drupal.t('Bottom to top'),
          z: Drupal.t('Back to front'),
        },
        '',
        (value) => {
          cutAxis = value;
          depth.disabled = !value;
          queue();
        },
      );
      depth = field(cut, Drupal.t('Slice position'), 'range', 0, {
        min: -100,
        max: 100,
        disabled: true,
      });
      depth.addEventListener('input', () => {
        cutDepth = depth.valueAsNumber;
        queue();
      });
      button(cut, Drupal.t('Clear slice'), () => {
        axis.value = '';
        depth.value = '0';
        cutAxis = '';
        cutDepth = 0;
        depth.disabled = true;
        queue();
      });
    }

    // Keep undo snapshots separate from camera motion. Only explicitly saved
    // camera views belong in the portable manifest.
    const undo = [];
    const redo = [];
    let committed = JSON.stringify(manifest);
    let undoButton;
    let redoButton;
    let updateProfile;
    let reviewSummary;
    const description = edit
      ? root.closest('form')?.querySelector('[name="scene_description"]')
      : null;
    const needsText = () => description && !description.value.trim();
    const canGuide = () =>
      manifest.profile === 'standard' &&
      profiles.interactions &&
      Drupal.models3d.sceneTools?.has('interactions') &&
      (manifest.views.length || manifest.notes.length);
    const source = config.review || {};
    const incomplete = source.empty || source.materials || source.textures;
    function sync(final = true) {
      if (edit) {
        const current = JSON.stringify(manifest);
        if (comparing && current !== hidden.value) {
          comparing = false;
          compare.setAttribute('aria-pressed', 'false');
          compare.textContent = Drupal.t('Compare original settings');
          status.textContent = Drupal.t('Showing your current settings.');
        }
        updateProfile?.();
        reviewSummary?.();
        hidden.value = current;
        root.dataset.scene = JSON.stringify({ ...config, manifest });
        if (final && committed !== current) {
          undo.push(committed);
          if (undo.length > 30) undo.shift();
          redo.length = 0;
          committed = current;
          hidden.dispatchEvent(new Event('change', { bubbles: true }));
        }
        undoButton.disabled = !undo.length;
        redoButton.disabled = !redo.length;
      }
      update();
    }
    const aside = el(shell, 'div', 'side');
    const heading = el(aside, 'div', 'header');
    el(
      heading,
      'strong',
      '',
      edit ? Drupal.t('Edit scene') : Drupal.t('Explore'),
    );
    const nav = el(aside, 'div', 'nav');
    const panel = el(aside, 'div', 'panel');
    const tabs = new Map();
    let currentTab;
    let query = '';
    function renderSidebar() {
      if (!tabs.size) return;
      tabs.forEach(({ choice }, key) =>
        choice.setAttribute('aria-pressed', String(key === currentTab)),
      );
      tools?.leave?.();
      panel.replaceChildren();
      tabs.get(currentTab).paint();
      panel.scrollTop = 0;
    }
    function history(from, to) {
      if (!from.length) return;
      to.push(committed);
      committed = from.pop();
      manifest = JSON.parse(committed);
      activeNote = undefined;
      sync();
      renderSidebar();
    }

    if (edit) {
      undoButton = button(heading, Drupal.t('Undo'), () => history(undo, redo));
      redoButton = button(heading, Drupal.t('Redo'), () => history(redo, undo));
      // Enter in a part name or search field must not submit the parent form.
      aside.addEventListener('keydown', (e) => {
        if (
          e.key === 'Enter' &&
          e.target.matches(
            'input[type="text"],input[type="number"],input[type="search"]',
          )
        ) {
          e.preventDefault();
          e.target.blur();
        }
      });
    }
    function tab(key, label, paint) {
      const choice = button(nav, label, () => {
        currentTab = key;
        renderSidebar();
      });
      tabs.set(key, { choice, paint });
      if (!currentTab) currentTab = key;
    }
    function choose(file) {
      selected = file;
      highlight = true;
      activeNote = undefined;
      currentTab = edit ? 'style' : 'parts';
      status.textContent = Drupal.t('Selected @name.', {
        '@name': find(file).label,
      });
      query = '';
      update();
      renderSidebar();
      panel
        .querySelector('[aria-current="true"]')
        ?.scrollIntoView({ block: 'nearest' });
    }
    Drupal.models3d.navigate(
      canvas,
      move,
      (event) => {
        if (!edit && !manifest.controls.parts) return;
        const rect = canvas.getBoundingClientRect();
        const ray = new T.Raycaster();
        ray.setFromCamera(
          new T.Vector2(
            (2 * (event.clientX - rect.left)) / rect.width - 1,
            1 - (2 * (event.clientY - rect.top)) / rect.height,
          ),
          camera,
        );
        const hit = ray
          .intersectObjects(assembly.children, true)
          .find(({ object, point }) => {
            const part = find(object.userData.part);
            return (
              part?.visible &&
              part.opacity > 0 &&
              (!cutAxis || plane.distanceToPoint(point) >= 0)
            );
          });
        if (hit) choose(hit.object.userData.part);
      },
      signal,
    );

    function partsPanel() {
      const filter = field(panel, Drupal.t('Find a part'), 'search', query, {
        placeholder: Drupal.t('Name, group or file'),
      });
      const action = el(panel, 'div', 'tools');
      if (edit)
        el(
          panel,
          'p',
          'hint',
          Drupal.t(
            'Checked parts are visible when the scene opens. Select a name to edit its appearance.',
          ),
        );
      const list = el(panel, 'div', 'list');
      function paint(changedParts, show) {
        if (changedParts) {
          changedParts.forEach((part) => {
            part.visible = show;
          });
          sync();
        }
        const previous = panel.scrollTop;
        const active = Array.from(list.querySelectorAll('input')).indexOf(
          document.activeElement,
        );
        list.replaceChildren();
        const groups = new Map();
        const needle = query.toLocaleLowerCase().trim();
        manifest.parts.forEach((part) => {
          if (
            ![part.label, part.group, part.file].some((value) =>
              value.toLocaleLowerCase().includes(needle),
            )
          )
            return;
          const name = part.group || Drupal.t('Parts');
          if (!groups.has(name)) groups.set(name, []);
          groups.get(name).push(part);
        });
        if (!groups.size)
          el(
            list,
            'p',
            'hint',
            Drupal.t('No matching parts. Try a different name.'),
          );
        groups.forEach((members, group) => {
          const groupBar = el(list, 'div', 'group');
          const check = field(
            groupBar,
            group,
            'checkbox',
            members.every((part) => part.visible),
          );
          check.indeterminate =
            !check.checked && members.some((part) => part.visible);
          check.addEventListener('change', () => paint(members, check.checked));
          el(groupBar, 'span', '', String(members.length));
          members.forEach((part) => {
            const row = el(list, 'div', 'row');
            const visible = el(row, 'input');
            visible.type = 'checkbox';
            visible.checked = part.visible;
            visible.setAttribute(
              'aria-label',
              Drupal.t('Show @part', { '@part': partName(part) }),
            );
            visible.addEventListener('change', () =>
              paint([part], visible.checked),
            );
            const swatch = el(row, 'span', 'swatch');
            swatch.style.backgroundColor = part.color;
            const pick = button(
              row,
              part.label,
              () => {
                choose(part.file);
                if (edit)
                  panel.querySelector('input')?.focus({ preventScroll: true });
                else
                  panel
                    .querySelector('[aria-current="true"]')
                    ?.focus({ preventScroll: true });
              },
              'name',
            );
            pick.title = part.file;
            if (part.file === selected)
              pick.setAttribute('aria-current', 'true');
          });
        });
        panel.scrollTop = previous;
        if (active !== -1)
          list
            .querySelectorAll('input')
            [active]?.focus({ preventScroll: true });
      }
      button(action, Drupal.t('Show all'), () => paint(manifest.parts, true));
      button(action, Drupal.t('Hide all'), () => paint(manifest.parts, false));
      button(action, Drupal.t('Restore visibility'), () => {
        manifest.parts.forEach((part) => {
          part.visible = defaults.has(part.file);
        });
        sync();
        paint();
      });
      button(action, Drupal.t('Show selected only'), () => {
        manifest.parts.forEach((part) => {
          part.visible = part.file === selected;
        });
        sync();
        paint();
      });
      filter.addEventListener('input', () => {
        query = filter.value;
        paint();
      });
      paint();
    }

    function stylePanel() {
      const part = find(selected);
      select(
        panel,
        Drupal.t('Selected part'),
        Object.fromEntries(manifest.parts.map((p) => [p.file, partName(p)])),
        selected,
        (file) => {
          choose(file);
          panel.querySelector('select').focus({ preventScroll: true });
        },
      );
      el(panel, 'p', 'file', part.file);
      const name = field(panel, Drupal.t('Display name'), 'text', part.label, {
        maxLength: 80,
      });
      name.addEventListener('change', () => {
        part.label = name.value.trim() || part.label;
        name.value = part.label;
        panel.querySelector('select').selectedOptions[0].textContent =
          partName(part);
        sync();
      });
      const group = field(panel, Drupal.t('Group'), 'text', part.group, {
        maxLength: 80,
        placeholder: Drupal.t('Parts'),
      });
      group.addEventListener('change', () => {
        part.group = group.value.trim();
        panel.querySelector('select').selectedOptions[0].textContent =
          partName(part);
        sync();
      });
      const groups = [
        ...new Set(manifest.parts.map((p) => p.group).filter(Boolean)),
      ];
      if (groups.length) {
        const choices = el(panel, 'datalist');
        choices.id = `msc-groups-${crypto.getRandomValues(new Uint32Array(1))[0]}`;
        group.setAttribute('list', choices.id);
        groups.forEach((groupName) => {
          el(choices, 'option').value = groupName;
        });
      }
      const visible = field(
        panel,
        Drupal.t('Visible on load'),
        'checkbox',
        part.visible,
      );
      visible.addEventListener('change', () => {
        part.visible = visible.checked;
        sync();
      });
      const appearance = el(panel, 'div', 'appearance');
      const color = field(appearance, Drupal.t('Color'), 'color', part.color);
      const opacity = field(
        appearance,
        Drupal.t('Opacity'),
        'range',
        Math.round(part.opacity * 100),
        { min: 0, max: 100 },
      );
      const amount = el(appearance, 'span', '', `${opacity.value}%`);
      [opacity, color].forEach((input) => {
        input.addEventListener('input', () => {
          highlight = false;
          part.color = color.value;
          part.opacity = opacity.valueAsNumber / 100;
          amount.textContent = `${opacity.value}%`;
          sync(false);
        });
        input.addEventListener('change', () => sync());
      });
      const transforms = details(
        panel,
        Drupal.t('Position, rotation and size'),
        true,
      );
      function number(parent, label, value, min, max, step, write) {
        const input = field(parent, label, 'number', value, {
          min,
          max,
          step: 'any',
        });
        const change = (final) => {
          if (input.value && input.validity.valid) {
            value = input.valueAsNumber;
            write(value);
          }
          if (final) input.value = value;
          sync(final);
        };
        input.addEventListener('input', () => change(false));
        input.addEventListener('change', () => change(true));
        input.addEventListener('blur', () => change(true));
        input.addEventListener('keydown', (event) => {
          if (!['ArrowUp', 'ArrowDown'].includes(event.key)) return;
          event.preventDefault();
          input.value = clamp(
            rounded(value + (event.key === 'ArrowUp' ? step : -step)),
            min,
            max,
          );
          change(true);
        });
      }
      function vector(label, key, max) {
        el(transforms, 'strong', '', label);
        const fields = el(transforms, 'div', 'vector');
        fields.setAttribute('role', 'group');
        fields.setAttribute('aria-label', label);
        ['X', 'Y', 'Z'].forEach((axis, i) =>
          number(fields, axis, part[key][i], -max, max, 1, (value) => {
            part[key][i] = value;
          }),
        );
      }
      vector(Drupal.t('Position in model units'), 'position', 1000000);
      vector(Drupal.t('Rotation in degrees'), 'rotation', 360);
      number(
        transforms,
        Drupal.t('Scale factor'),
        part.scale,
        0.001,
        1000,
        0.1,
        (value) => {
          part.scale = value;
        },
      );
      button(transforms, Drupal.t('Reset transforms'), () => {
        part.position = [0, 0, 0];
        part.rotation = [0, 0, 0];
        part.scale = 1;
        sync();
        renderSidebar();
      });
    }

    function showView(item) {
      view = { ...item, pan: [...item.pan] };
      activeNote = undefined;
      highlight = false;
      update();
      status.textContent = Drupal.t('Showing @view.', { '@view': item.label });
    }

    function showNote(item) {
      selected = item.part;
      highlight = true;
      activeNote = item;
      const part = find(item.part);
      if (!edit && manifest.controls.parts) part.visible = true;
      status.textContent = part.visible
        ? item.label
        : Drupal.t('Show this part to see its marker.');
      update();
    }

    function extrasPanel() {
      if (edit || (manifest.controls.views && manifest.views.length)) {
        const views = details(panel, Drupal.t('Saved views'), true);
        manifest.views.forEach((item, index) => {
          const row = el(views, 'div', 'item');
          button(row, item.label, () => showView(item));
          if (edit)
            button(row, Drupal.t('Remove'), () => {
              manifest.views.splice(index, 1);
              sync();
              renderSidebar();
            }).setAttribute(
              'aria-label',
              Drupal.t('Remove view @view', { '@view': item.label }),
            );
        });
        if (edit && manifest.views.length < 12) {
          const label = field(views, Drupal.t('View name'), 'text', '', {
            maxLength: 80,
          });
          button(views, Drupal.t('Save current view'), () => {
            if (!label.value.trim()) {
              label.focus();
              return;
            }
            manifest.views.push({
              label: label.value.trim(),
              x: rounded(view.x),
              y: rounded(view.y),
              zoom: rounded(view.zoom),
              pan: view.pan.map(rounded),
            });
            sync();
            renderSidebar();
          });
        }
      }
      if (edit || (manifest.controls.notes && manifest.notes.length)) {
        const notes = details(panel, Drupal.t('Annotations'), true);
        manifest.notes.forEach((item, index) => {
          const row = el(notes, 'div', 'item');
          const part = find(item.part);
          button(row, `${index + 1}. ${part.label}`, () => showNote(item));
          if (edit)
            button(row, Drupal.t('Remove'), () => {
              manifest.notes.splice(index, 1);
              activeNote = undefined;
              sync();
              renderSidebar();
            }).setAttribute(
              'aria-label',
              Drupal.t('Remove annotation @number', { '@number': index + 1 }),
            );
          el(notes, 'p', 'note', item.label);
        });
        if (edit && manifest.notes.length < 24) {
          const target = select(
            notes,
            Drupal.t('Attach to'),
            Object.fromEntries(
              manifest.parts.map((p) => [p.file, partName(p)]),
            ),
            selected,
            () => {},
          );
          const label = field(notes, Drupal.t('Annotation'), 'text', '', {
            maxLength: 240,
          });
          button(notes, Drupal.t('Add annotation'), () => {
            if (!label.value.trim()) {
              label.focus();
              return;
            }
            activeNote = { part: target.value, label: label.value.trim() };
            manifest.notes.push(activeNote);
            selected = target.value;
            sync();
            renderSidebar();
          });
        }
      }
    }

    function suggestionsPanel() {
      if (incomplete) {
        el(panel, 'strong', '', Drupal.t('Check your source files'));
        if (source.empty)
          el(
            panel,
            'p',
            'hint',
            Drupal.t('Empty files: @count', { '@count': source.empty }),
          );
        if (source.materials)
          el(
            panel,
            'p',
            'hint',
            Drupal.t('Missing material references: @count', {
              '@count': source.materials,
            }),
          );
        if (source.textures)
          el(
            panel,
            'p',
            'hint',
            Drupal.t('Missing texture references: @count', {
              '@count': source.textures,
            }),
          );
        el(
          panel,
          'p',
          'hint',
          Drupal.t(
            'The preview uses part colors. Check the missing paths with the creator. Keep the original ZIP. If you add files to a copy, a previously approved archive needs a new inventory and approval before you preview it again.',
          ),
        );
        const inventory = root.closest('form')?.querySelector('.msc-inventory');
        if (inventory)
          button(panel, Drupal.t('Review file paths'), () => {
            inventory.open = true;
            inventory.querySelector('summary')?.focus();
            inventory.scrollIntoView({ block: 'start' });
          });
      }
      if (needsText())
        button(panel, Drupal.t('Add text alternative'), () => {
          description.focus();
          description.scrollIntoView({ block: 'center' });
        });
      el(panel, 'strong', '', Drupal.t('Optional improvements'));
      el(
        panel,
        'p',
        'hint',
        Drupal.t(
          'Choose what to add. You can undo each change before saving. Your original files stay intact.',
        ),
      );
      const add = (text, action) => {
        const choice = button(panel, text, () => {
          action();
          sync();
          renderSidebar();
          status.textContent = Drupal.t(
            'Scene updated. Use Undo to reverse the change.',
          );
          undoButton.focus();
        });
        return choice;
      };
      if (manifest.views.length && !manifest.controls.views)
        add(Drupal.t('Show saved views'), () => {
          manifest.controls.views = true;
        });
      if (manifest.notes.length && !manifest.controls.notes)
        add(Drupal.t('Show annotations'), () => {
          manifest.controls.notes = true;
        });
      if (canGuide()) {
        el(
          panel,
          'p',
          'hint',
          Drupal.t(
            'Let visitors step through your saved views and notes and explore individual parts.',
          ),
        );
        add(Drupal.t('Use guided exploration'), () => {
          manifest.profile = 'interactions';
        });
      }
      if (!manifest.views.length) {
        el(
          panel,
          'p',
          'hint',
          Drupal.t(
            'Give visitors three starting angles without changing the opening view. Check the angles in Views & notes.',
          ),
        );
        const angles = [
          { ...home(), label: Drupal.t('Front') },
          { ...home(), label: Drupal.t('Side'), y: rounded(Math.PI / 2) },
          { ...home(), label: Drupal.t('Top'), x: rounded(Math.PI / 2) },
        ];
        const controls = el(panel, 'div', 'tools');
        const previous = { ...view, pan: [...view.pan] };
        const show = (angle) => {
          view = { ...angle, pan: [...angle.pan] };
          queue();
        };
        angles.forEach((angle) => {
          button(
            controls,
            Drupal.t('Try @angle', { '@angle': angle.label }),
            () => {
              show(angle);
              status.textContent = Drupal.t(
                'Previewing @angle. Your saved views are unchanged.',
                {
                  '@angle': angle.label,
                },
              );
            },
          );
        });
        button(controls, Drupal.t('Restore angle'), () => {
          show(previous);
          status.textContent = Drupal.t('Restored the previous angle.');
        });
        add(Drupal.t('Add front, side and top views'), () => {
          manifest.views.push(...angles);
        });
      }
      if (!manifest.notes.length) {
        el(
          panel,
          'p',
          'hint',
          Drupal.t(
            'Explain a detail that visitors might miss. Choose a part and write a short annotation.',
          ),
        );
        button(panel, Drupal.t('Write an annotation'), () => {
          currentTab = 'extras';
          renderSidebar();
          panel.querySelector('details:last-child input[type=text]')?.focus();
        });
      }
      const names = new Set();
      const duplicates = manifest.parts.filter((part) => {
        const name = partName(part).toLowerCase();
        if (names.has(name)) return true;
        names.add(name);
        return false;
      });
      if (duplicates.length) {
        el(
          panel,
          'p',
          'hint',
          Drupal.t(
            'These parts share a name within a group. Choose a file to give it a distinct display name.',
          ),
        );
        duplicates.forEach((part) => {
          button(panel, part.file, () => {
            selected = part.file;
            currentTab = 'style';
            renderSidebar();
            panel.querySelector('input[type=text]')?.focus();
          });
        });
      }
      if (!manifest.controls.views || !manifest.controls.notes) {
        el(
          panel,
          'p',
          'hint',
          Drupal.t(
            'Some visitor controls are off. Check Viewer before sharing your views and annotations.',
          ),
        );
      }
      if (
        manifest.views.length &&
        manifest.notes.length &&
        manifest.controls.views &&
        manifest.controls.notes &&
        !duplicates.length
      ) {
        el(
          panel,
          'p',
          'hint',
          Drupal.t(
            'Your scene has saved views, annotations and distinct part names. Check the text alternative for details visitors need without the model.',
          ),
        );
      }
    }

    // Preview a disposable visitor session. The parent form and its undo
    // history stay untouched, even if the preview is closed during loading.
    function previewTools() {
      const dialog = el(root, 'dialog', 'dialog');
      dialog.setAttribute('aria-label', Drupal.t('Visitor preview'));
      const controller = new AbortController();
      const close = () => {
        controller.abort();
        dialog.remove();
      };
      signal.addEventListener('abort', close, {
        once: true,
        signal: controller.signal,
      });
      dialog.addEventListener('close', close, { once: true });
      button(dialog, Drupal.t('Close preview'), () => dialog.close());
      const message = el(dialog, 'p', 'status', Drupal.t('Loading scene…'));
      message.setAttribute('role', 'status');
      dialog.showModal();
      build(
        dialog,
        { ...config, edit: false, manifest: structuredClone(manifest) },
        controller,
        message,
      ).catch(() => {
        if (controller.signal.aborted) return;
        message.textContent = Drupal.t(
          'Preview unavailable. Close the preview and check the model files.',
        );
        controller.abort();
      });
    }

    if (edit) {
      const templates = new Map(
        Array.from(root.querySelectorAll('template[data-profile]'), (node) => [
          node.dataset.profile,
          node,
        ]),
      );
      if (templates.size) {
        const choice = el(preview, 'div', 'choice');
        const name = el(choice, 'strong');
        button(
          choice,
          Drupal.t('Try interactive model'),
          () => {
            const content = templates.get(manifest.profile);
            if (!content) return;
            const dialog = el(document.body, 'dialog', 'model-preview');
            dialog.setAttribute(
              'aria-label',
              Drupal.t('Interactive model preview'),
            );
            const close = button(dialog, Drupal.t('Close preview'), () =>
              dialog.close(),
            );
            const container = el(dialog, 'div');
            container.append(content.content.cloneNode(true));
            const dispose = () => {
              signal.removeEventListener('abort', dispose);
              if (!dialog.isConnected) return;
              Drupal.detachBehaviors(container);
              dialog.remove();
            };
            signal.addEventListener('abort', dispose, { once: true });
            dialog.addEventListener('close', dispose, { once: true });
            dialog.showModal();
            Drupal.attachBehaviors(container);
            container.querySelector('[data-part="launch"]')?.click();
            close.focus({ preventScroll: true });
          },
          'primary',
        );
        el(
          choice,
          'span',
          'hint',
          Drupal.t(
            'Try the controls without changing the scene. Online generation is off in this preview.',
          ),
        );
        updateProfile = () => {
          choice.hidden = !templates.has(manifest.profile);
          name.textContent = Drupal.t('@name is ready.', {
            '@name': profiles[manifest.profile],
          });
        };
      }
    }

    function settingsPanel() {
      let hint;
      let previewButton;
      function explain() {
        hint.textContent =
          config.descriptions?.[manifest.profile] ||
          (profiles[manifest.profile] &&
          root.querySelector('template[data-profile]') &&
          !['standard', 'interactions'].includes(manifest.profile)
            ? Drupal.t(
                'Choose Try interactive model above the preview to check the visitor controls. Changes to the standard scene do not alter the approved model.',
              )
            : '') ||
          Drupal.t(
            'The editor shows the assembled geometry. Additional interactions appear on the saved page.',
          );
        previewButton.hidden = !Drupal.models3d.sceneTools?.has(
          manifest.profile,
        );
      }
      select(
        panel,
        Drupal.t('Interaction profile'),
        profiles,
        manifest.profile,
        (profile) => {
          manifest.profile = profile;
          sync();
          explain();
        },
      );
      hint = el(panel, 'p', 'hint');
      previewButton = button(
        panel,
        Drupal.t('Try visitor tools'),
        previewTools,
      );
      explain();
      el(panel, 'strong', '', Drupal.t('Visitor controls'));
      const labels = {
        parts: Drupal.t('Show and hide parts'),
        cutaway: Drupal.t('Cross section'),
        views: Drupal.t('Saved views'),
        notes: Drupal.t('Annotations'),
      };
      Object.entries(labels).forEach(([key, label]) => {
        const check = field(panel, label, 'checkbox', manifest.controls[key]);
        check.addEventListener('change', () => {
          manifest.controls[key] = check.checked;
          sync();
        });
      });
      el(
        panel,
        'p',
        'hint',
        Drupal.t(
          'Hidden parts still travel with the scene. Remove any files that visitors should not receive.',
        ),
      );
    }
    if (edit || manifest.controls.parts)
      tab('parts', Drupal.t('Parts'), partsPanel);
    if (edit) tab('style', Drupal.t('Edit part'), stylePanel);
    if (
      edit ||
      (manifest.controls.views && manifest.views.length) ||
      (manifest.controls.notes && manifest.notes.length)
    )
      tab('extras', Drupal.t('Views & notes'), extrasPanel);
    if (edit) {
      tab('suggestions', Drupal.t('Suggestions'), suggestionsPanel);
      const checks = el(preview, 'div', 'checks');
      const message = el(checks, 'span', 'hint');
      message.setAttribute('aria-live', 'polite');
      button(checks, Drupal.t('Review scene'), () => {
        currentTab = 'suggestions';
        renderSidebar();
        panel.setAttribute('tabindex', '-1');
        panel.focus();
      });
      reviewSummary = () => {
        const items = [];
        if (incomplete) items.push(Drupal.t('Check missing or empty files.'));
        if (needsText()) items.push(Drupal.t('Add a text alternative.'));
        if (
          !manifest.views.length ||
          !manifest.notes.length ||
          canGuide() ||
          !manifest.controls.views ||
          !manifest.controls.notes
        )
          items.push(Drupal.t('Optional improvements are available.'));
        const text =
          items.join(' ') || Drupal.t('Review your scene before saving.');
        if (message.textContent !== text) message.textContent = text;
      };
      reviewSummary();
      description?.addEventListener(
        'input',
        () => {
          reviewSummary();
          if (currentTab === 'suggestions') renderSidebar();
        },
        { signal },
      );
    }
    if (edit) tab('settings', Drupal.t('Viewer'), settingsPanel);
    const factory = !edit && Drupal.models3d.sceneTools?.get(manifest.profile);
    if (factory) {
      tools = factory({
        T,
        panel,
        stage,
        camera,
        status,
        signal,
        manifest,
        objects,
        tab,
        button,
        el,
        select,
        field,
        details,
        queue,
        update,
        showView,
        showNote,
        selection: () => selected,
        selectPart(file) {
          selected = file;
          activeNote = undefined;
          highlight = true;
          update();
        },
        refreshBounds(file, bounds) {
          localBounds.set(file, bounds);
          update();
        },
      });
    }
    if (!tabs.size) {
      aside.remove();
      shell.classList.add('msc-single');
    }
    renderSidebar();
    sync();
    cancelAnimationFrame(frame);
    draw();
    status.textContent = edit
      ? Drupal.t(
          'Scene ready. Select a part in the preview or list to edit it.',
        )
      : Drupal.t('Scene ready.');
    root.dataset.sceneState = 'ready';
    root.dispatchEvent(new CustomEvent('models3d:ready', { bubbles: true }));
    return canvas;
  }

  function attach(root) {
    const status = el(root, 'p', 'status');
    status.setAttribute('role', 'status');
    const session = new AbortController();
    sessions.set(root, session);
    const launch = button(
      root,
      Drupal.t('View in 3D'),
      async () => {
        const focused = document.activeElement === launch;
        launch.disabled = true;
        status.textContent = Drupal.t('Loading scene…');
        root.dataset.sceneState = 'loading';
        const attempt = new AbortController();
        session.signal.addEventListener('abort', () => attempt.abort(), {
          once: true,
          signal: attempt.signal,
        });
        try {
          const canvas = await build(
            root,
            JSON.parse(root.dataset.scene),
            attempt,
            status,
          );
          if (attempt.signal.aborted) return;
          launch.hidden = true;
          if (focused) canvas.focus({ preventScroll: true });
        } catch {
          if (attempt.signal.aborted) return;
          attempt.abort();
          root.dataset.sceneState = 'error';
          launch.disabled = false;
          launch.textContent = Drupal.t('Retry preview');
          status.textContent = Drupal.t(
            'The scene could not load. Check access to the model files and WebGL support, then try again.',
          );
        }
      },
      'primary',
    );
    session.signal.addEventListener(
      'abort',
      () => {
        status.remove();
        launch.remove();
      },
      { once: true },
    );
    try {
      if (JSON.parse(root.dataset.scene).edit) launch.click();
    } catch {
      launch.disabled = true;
      status.textContent = Drupal.t('The scene settings are unavailable.');
    }
  }

  function targets(context) {
    const selector = '.models-3d-scene[data-scene]';
    const children = context.querySelectorAll(selector);
    return context.matches?.(selector) ? [context, ...children] : [...children];
  }
  Drupal.behaviors.models3dScene = {
    attach(context) {
      once('models-3d-scene', targets(context)).forEach(attach);
    },
    detach(context, settings, trigger) {
      if (trigger === 'unload')
        once.remove('models-3d-scene', targets(context)).forEach((root) => {
          sessions.get(root)?.abort();
          sessions.delete(root);
        });
    },
  };
})(Drupal, once);
