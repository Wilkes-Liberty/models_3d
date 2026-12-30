/**
 * @file
 * Bounds model transfers for standalone viewers and scene placements.
 */
/**
 * @param {object} Drupal
 *   Drupal behavior and model navigation API.
 */
((Drupal) => {
  Drupal.models3d = Drupal.models3d || {};
  Drupal.models3d.readBytes = async (url, limit, signal) => {
    const response = await fetch(url, {
      signal,
      mode: 'same-origin',
      redirect: 'error',
    });
    if (
      !response.ok ||
      !response.body ||
      Number(response.headers.get('Content-Length')) > limit
    ) {
      await response.body?.cancel();
      throw new Error('Model unavailable');
    }

    // A server can omit the length or report only the compressed size.
    let size = 0;
    const bounded = new TransformStream({
      transform(chunk, controller) {
        size += chunk.byteLength;
        if (size > limit) throw new Error('Model exceeds size limit');
        controller.enqueue(chunk);
      },
    });
    const bytes = await new Response(
      response.body.pipeThrough(bounded, { signal }),
    ).arrayBuffer();
    signal.throwIfAborted();
    if (!bytes.byteLength) throw new Error('Empty model');
    return bytes;
  };

  const clamp = (value, min, max) => Math.min(max, Math.max(min, value));
  // All camera operations share one view, including touch, buttons and presets.
  Drupal.models3d.navigate = function navigate(canvas, move, pick, signal) {
    const pointers = new Map();
    let start;
    let dragged = false;
    const on = (event, fn) => canvas.addEventListener(event, fn, { signal });
    const pair = () => {
      const [a, b] = pointers.values();
      return {
        x: (a.clientX + b.clientX) / 2,
        y: (a.clientY + b.clientY) / 2,
        distance: Math.hypot(a.clientX - b.clientX, a.clientY - b.clientY),
      };
    };
    on('pointerdown', (e) => {
      if (pointers.size >= 2) return;
      canvas.focus({ preventScroll: true });
      canvas.setPointerCapture(e.pointerId);
      pointers.set(e.pointerId, e);
      start = e;
      dragged = pointers.size > 1;
    });
    on('pointermove', (e) => {
      const previous = pointers.get(e.pointerId);
      if (!previous) return;
      const size = Math.max(
        1,
        Math.min(canvas.clientWidth, canvas.clientHeight),
      );
      if (pointers.size === 2) {
        const before = pair();
        pointers.set(e.pointerId, e);
        const after = pair();
        move({
          pan: [
            (2 * (after.x - before.x)) / size,
            (2 * (after.y - before.y)) / size,
          ],
          zoom: after.distance / Math.max(1, before.distance),
        });
        return;
      }
      if (
        !dragged &&
        Math.hypot(e.clientX - start.clientX, e.clientY - start.clientY) < 4
      )
        return;
      dragged = true;
      const dx = (e.clientX - previous.clientX) / size;
      const dy = (e.clientY - previous.clientY) / size;
      pointers.set(e.pointerId, e);
      // Of the three standard mouse buttons, either middle or right pans.
      const panButton = e.buttons % 8 >= 2;
      move(
        e.shiftKey || panButton
          ? { pan: [dx * 2, dy * 2] }
          : { x: dy * 4, y: dx * 4 },
      );
    });
    on('pointerup', (e) => {
      if (pointers.delete(e.pointerId) && !dragged && e.button === 0) pick(e);
    });
    ['lostpointercapture', 'pointercancel'].forEach((name) =>
      on(name, (e) => pointers.delete(e.pointerId)),
    );
    on('contextmenu', (e) => e.preventDefault());
    on('wheel', (e) => {
      // Preserve browser zoom and normal page scrolling until engaged.
      if (document.activeElement !== canvas || e.ctrlKey || e.metaKey) return;
      e.preventDefault();
      move({
        zoom: Math.exp(
          clamp(-e.deltaY * (e.deltaMode ? 0.06 : 0.002), -0.5, 0.5),
        ),
      });
    });
    on('keydown', (e) => {
      if (e.ctrlKey || e.altKey || e.metaKey) return;
      const actions = {
        ArrowLeft: e.shiftKey ? { pan: [-0.15, 0] } : { y: -0.2 },
        ArrowRight: e.shiftKey ? { pan: [0.15, 0] } : { y: 0.2 },
        ArrowUp: e.shiftKey ? { pan: [0, -0.15] } : { x: -0.2 },
        ArrowDown: e.shiftKey ? { pan: [0, 0.15] } : { x: 0.2 },
        '+': { zoom: 1.2 },
        '=': { zoom: 1.2 },
        '-': { zoom: 1 / 1.2 },
        Home: { reset: true },
      };
      if (Object.hasOwn(actions, e.key)) {
        e.preventDefault();
        move(actions[e.key]);
      }
    });
  };
})(Drupal);
