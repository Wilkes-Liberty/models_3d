/**
 * @file
 * Visitor tools for scene profiles. State belongs to one placement.
 */
/**
 * @param {object} Drupal
 *   Drupal scene tools and translations.
 */
((Drupal) => {
  const { makeGeometry, history, setOpacity } = Drupal.models3d.interactions;
  Drupal.models3d.sceneTools = Drupal.models3d.sceneTools || new Map();
  Drupal.models3d.sceneTools.set('interactions', (api) => {
    const {
      T,
      manifest,
      tab,
      panel,
      stage,
      camera,
      objects,
      signal,
      status,
      el,
      button,
      select,
      field,
      details,
      showView,
      showNote,
    } = api;
    // Leave the scene beside the settings where space allows. In a narrow
    // column, keep the model close to the controls that change its shape.
    const tools = makeGeometry(T);
    stage.closest('.msc-shell').classList.add('msc-interactive');
    const toggle = button(
      stage.parentNode,
      Drupal.t('View controls'),
      () => {
        const expanded = toggle.getAttribute('aria-expanded') === 'true';
        toggle.setAttribute('aria-expanded', String(!expanded));
      },
      'toggle',
    );
    toggle.setAttribute('aria-expanded', 'false');
    stage.after(toggle);
    const steps = [];
    if (manifest.controls.views) {
      manifest.views.forEach((view) =>
        steps.push({ text: view.label, show: () => showView(view) }),
      );
    }
    if (manifest.controls.notes) {
      manifest.notes.forEach((note) =>
        steps.push({ text: note.label, show: () => showNote(note) }),
      );
    }
    let step = 0;
    if (steps.length)
      tab('guide', Drupal.t('Guided tour'), () => {
        const counter = el(panel, 'strong', '');
        const text = el(panel, 'p', 'note');
        const row = el(panel, 'div', 'row');
        let previous;
        let next;
        function go(index) {
          step = index;
          counter.textContent = Drupal.t('Step @current of @total', {
            '@current': index + 1,
            '@total': steps.length,
          });
          text.textContent = steps[index].text;
          steps[index].show();
          previous.disabled = index === 0;
          next.disabled = index === steps.length - 1;
          if (document.activeElement === document.body && steps.length > 1)
            (next.disabled ? previous : next).focus({ preventScroll: true });
        }
        previous = button(row, Drupal.t('Previous step'), () => go(step - 1));
        next = button(
          row,
          Drupal.t('Next step'),
          () => go(step + 1),
          'primary',
        );
        button(row, Drupal.t('Start over'), () => go(0));
        go(step);
      });

    // Each snapshot holds eight displacements and a transform. No history
    // entry duplicates a mesh, and no edits go back to the Media entity.
    const sessions = new Map();
    const axes = ['x', 'y', 'z'];
    const blank = () => ({
      offsets: Array.from({ length: 8 }, () => [0, 0, 0]),
      turn: [0, 0, 0],
      shift: [0, 0, 0],
      scale: 100,
      opacity: 100,
    });
    const listings = () =>
      manifest.parts.filter((p) => p.visible && p.opacity > 0);
    let project;
    let cleanup;
    function leave() {
      cleanup?.();
      cleanup = undefined;
      project = undefined;
    }
    signal.addEventListener('abort', leave, { once: true });

    function reshape() {
      const parts = listings();
      if (!parts.length) {
        el(
          panel,
          'p',
          'hint',
          Drupal.t('Show a part in the Parts panel to start editing.'),
        );
        return;
      }
      if (parts.length > 1) {
        const options = Object.fromEntries(
          parts.map((p) => [
            p.file,
            p.group
              ? Drupal.t('@group / @part', {
                  '@group': p.group,
                  '@part': p.label,
                })
              : p.label,
          ]),
        );
        select(
          panel,
          Drupal.t('Part to reshape'),
          options,
          parts.find((p) => p.file === api.selection())?.file || parts[0].file,
          (file) => {
            leave();
            api.selectPart(file);
            panel.replaceChildren();
            reshape();
            panel.querySelector('select').focus();
          },
        );
      }
      const part = parts.find((p) => p.file === api.selection()) || parts[0];
      const { file } = part;
      const object = objects.get(file);
      if (!sessions.has(file)) {
        const editor = tools.boxEditor(object);
        if (!editor) {
          el(
            panel,
            'p',
            'hint',
            Drupal.t('Select a part with a surface to reshape it.'),
          );
          return;
        }
        const edits = history();
        edits.push(JSON.stringify(blank()));
        sessions.set(file, {
          editor,
          edits,
          point: 0,
          initial: structuredClone(part),
        });
      }
      const session = sessions.get(file);
      const { editor, edits, initial } = session;
      let draft = JSON.parse(edits.current);
      el(panel, 'strong', '', part.label);
      el(
        panel,
        'p',
        'hint',
        Drupal.t(
          'Drag the numbered handle or use the sliders. Changes stay in this view until you reload the page.',
        ),
      );
      const fields = [];
      let undo;
      let redo;
      let reset;
      const handle = el(stage, 'span', 'handle');
      // The handle duplicates the select and range inputs for direct dragging.
      handle.setAttribute('aria-hidden', 'true');
      const offsets = () =>
        draft.offsets.map((row) =>
          new T.Vector3(...row).multiplyScalar(editor.unit / 100),
        );
      function refresh() {
        undo.disabled = !edits.can(-1);
        redo.disabled = !edits.can(1);
        reset.disabled = edits.current === JSON.stringify(blank());
        fields.forEach((reflect) => reflect());
        handle.textContent = String(session.point + 1);
      }
      function apply(shape = true) {
        part.position = initial.position.map(
          (v, j) => v + (draft.shift[j] * initial.scale * editor.unit) / 100,
        );
        part.rotation = initial.rotation.map((v, j) => v + draft.turn[j]);
        part.scale = (initial.scale * draft.scale) / 100;
        part.opacity = (initial.opacity * draft.opacity) / 100;
        if (shape) api.refreshBounds(file, editor.apply(offsets()));
        else api.update();
        object.traverse((node) => {
          if (node.isMesh) setOpacity(node, part.opacity);
        });
      }
      function save() {
        const snapshot = JSON.stringify(draft);
        if (snapshot !== edits.current) edits.push(snapshot);
        refresh();
      }
      function restore(direction) {
        const entry = edits.move(direction);
        if (entry === undefined) return;
        draft = JSON.parse(entry);
        apply();
        refresh();
        if (direction < 0 && undo.disabled) redo.focus();
        if (direction > 0 && redo.disabled) undo.focus();
        status.textContent =
          direction < 0 ? Drupal.t('Edit undone.') : Drupal.t('Edit restored.');
      }
      const actions = el(panel, 'div', 'row');
      undo = button(actions, Drupal.t('Undo edit'), () => restore(-1));
      redo = button(actions, Drupal.t('Redo edit'), () => restore(1));
      reset = button(actions, Drupal.t('Reset part'), () => {
        draft = blank();
        apply();
        save();
        status.textContent = Drupal.t(
          'Part restored to its original shape and position.',
        );
      });
      const points = [
        Drupal.t('1 · Lower left, back'),
        Drupal.t('2 · Lower right, back'),
        Drupal.t('3 · Upper left, back'),
        Drupal.t('4 · Upper right, back'),
        Drupal.t('5 · Lower left, front'),
        Drupal.t('6 · Lower right, front'),
        Drupal.t('7 · Upper left, front'),
        Drupal.t('8 · Upper right, front'),
      ];
      select(
        panel,
        Drupal.t('Control point'),
        points,
        String(session.point),
        (value) => {
          session.point = Number(value);
          refresh();
          api.queue();
        },
      );

      function slider(
        parent,
        title,
        read,
        write,
        min,
        max,
        units,
        shape = false,
      ) {
        const input = field(parent, title, 'range', read(), {
          min,
          max,
          step: 1,
        });
        input.parentNode.classList.add('msc-slider');
        const output = el(input.parentNode, 'span', 'value');
        output.setAttribute('aria-hidden', 'true');
        input.setAttribute('aria-label', title);
        function reflect() {
          input.value = read();
          output.textContent = String(read()) + units;
          input.setAttribute('aria-valuetext', output.textContent);
        }
        input.addEventListener('input', () => {
          write(input.valueAsNumber);
          reflect();
          apply(shape);
        });
        input.addEventListener('change', save);
        fields.push(reflect);
      }
      axes.forEach((axis, j) =>
        slider(
          panel,
          Drupal.t('Move @axis', { '@axis': axis.toUpperCase() }),
          () => draft.offsets[session.point][j],
          (v) => {
            draft.offsets[session.point][j] = v;
          },
          -100,
          100,
          '%',
          true,
        ),
      );
      const all = details(panel, Drupal.t('Whole part settings'));
      // Auto-framing cancels translation and uniform scaling of a lone part.
      if (parts.length > 1)
        axes.forEach((axis, j) =>
          slider(
            all,
            Drupal.t('Shift @axis', { '@axis': axis.toUpperCase() }),
            () => draft.shift[j],
            (v) => {
              draft.shift[j] = v;
            },
            -100,
            100,
            '%',
          ),
        );
      axes.forEach((axis, j) =>
        slider(
          all,
          Drupal.t('Turn @axis', { '@axis': axis.toUpperCase() }),
          () => draft.turn[j],
          (v) => {
            draft.turn[j] = v;
          },
          -180,
          180,
          '°',
        ),
      );
      if (parts.length > 1)
        slider(
          all,
          Drupal.t('Size'),
          () => draft.scale,
          (v) => {
            draft.scale = v;
          },
          10,
          250,
          '%',
        );
      slider(
        all,
        Drupal.t('Opacity'),
        () => draft.opacity,
        (v) => {
          draft.opacity = v;
        },
        5,
        100,
        '%',
      );
      el(
        all,
        'p',
        'hint',
        Drupal.t(
          'Distances use the longest side of the part. The camera fits the visible scene automatically.',
        ),
      );
      function world() {
        return object.localToWorld(
          editor.corners[session.point].clone().add(offsets()[session.point]),
        );
      }
      project = () => {
        const location = world().project(camera);
        handle.hidden = Math.abs(location.x) > 1 || Math.abs(location.y) > 1;
        handle.style.left = `${String((location.x + 1) * 50)}%`;
        handle.style.top = `${String((1 - location.y) * 50)}%`;
      };
      let drag;
      handle.addEventListener('pointerdown', (event) => {
        if (drag || event.button !== 0) return;
        handle.setPointerCapture(event.pointerId);
        const area = stage.getBoundingClientRect();
        const anchor = world().project(camera);
        const inverse = object.matrixWorld.clone().invert();
        // Freeze both transforms so camera fitting during a drag cannot
        // accumulate motion when the pointer stops.
        const view = camera.clone();
        view.updateMatrixWorld();
        const { point } = session;
        drag = {
          id: event.pointerId,
          move(e) {
            const p = anchor.clone();
            p.x += (2 * (e.clientX - event.clientX)) / area.width;
            p.y -= (2 * (e.clientY - event.clientY)) / area.height;
            p.unproject(view).applyMatrix4(inverse).sub(editor.corners[point]);
            draft.offsets[point] = p
              .multiplyScalar(100 / editor.unit)
              .toArray()
              .map((n) => Math.max(-100, Math.min(100, Math.round(n))));
            apply();
            refresh();
          },
        };
      });
      handle.addEventListener('pointermove', (event) => {
        if (drag?.id === event.pointerId) drag.move(event);
      });
      handle.addEventListener('lostpointercapture', () => {
        drag = undefined;
        save();
      });
      cleanup = () => {
        save();
        handle.remove();
      };
      refresh();
      api.queue();
    }

    if (manifest.controls.parts || listings().length > 0)
      tab('reshape', Drupal.t('Reshape'), reshape);
    return { leave, draw: () => project?.() };
  });
})(Drupal);
