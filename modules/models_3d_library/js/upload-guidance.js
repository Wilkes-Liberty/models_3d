/**
 * @file
 * Offers local hints without uploading files or resolving linked resources.
 *
 * @param {object} Drupal
 *   Drupal behaviors and translation services.
 * @param {Function} once
 *   Filters widgets that have already been initialized.
 */

((Drupal, once) => {
  const selector = '[data-model-guidance]';
  const description = '[name$="[description]"]';
  const limit = 256 * 1024;

  // Sample only the start of an OBJ or a small, complete glTF JSON chunk.
  // Drupal validates the complete upload independently.
  async function advice(file, scene) {
    const ext = file.name.split('.').pop().toLowerCase();
    if (ext === 'obj') {
      const text = await file.slice(0, limit).text();
      if (/^[ \t]*(?:mtllib|usemtl)\b/im.test(text)) {
        return Drupal.t(
          'This OBJ names a material. Export a copy without material references, or embed the materials and textures in a GLB to keep the appearance.',
        );
      }
      if (scene && (text.match(/^[ \t]*o[ \t]+\S/gim) || []).length > 1) {
        return Drupal.t(
          'This OBJ names multiple objects. For one model, export only vertices and triangular faces. To inspect the objects separately, export each as a separate OBJ and add the parts to a 3D scene.',
        );
      }
      if (/^[ \t]*(?:o|g|vn|vt|s)\s/im.test(text)) {
        return Drupal.t(
          'Export a copy with just vertices and triangular faces, or choose a self-contained GLB to preserve more detail.',
        );
      }
    }
    if (ext !== 'gltf' && ext !== 'glb') {
      return '';
    }
    let chunk = file;
    if (ext === 'glb') {
      const header = new DataView(await file.slice(0, 20).arrayBuffer());
      if (
        header.byteLength < 20 ||
        header.getUint32(0) !== 0x676c5446 ||
        header.getUint32(16) !== 0x4a534f4e
      ) {
        return '';
      }
      chunk = file.slice(20, 20 + header.getUint32(12, true));
    }
    if (chunk.size <= limit) {
      const data = JSON.parse(await chunk.text());
      const linked = (entry) =>
        typeof entry?.uri === 'string' && !entry.uri.startsWith('data:');
      if (
        [data?.buffers, data?.images].some(
          (list) => Array.isArray(list) && list.some(linked),
        )
      ) {
        return Drupal.t(
          'This model refers to a separate buffer or image. Embed all buffers and textures when exporting a single GLB or glTF file.',
        );
      }
    }
    return '';
  }

  const selections = new WeakMap();

  function update(root) {
    const field = root.querySelector(description);
    const state = selections.get(root);
    if (field && state) {
      state.accepted = true;
    } else if (state?.accepted) {
      selections.delete(root);
    }
    const reminder =
      field && !field.value.trim()
        ? Drupal.t(
            'Add a text alternative so readers can understand the model without opening the viewer.',
          )
        : '';
    root.querySelector('[data-model-hint]').textContent = [
      selections.get(root)?.message,
      reminder,
    ]
      .filter(Boolean)
      .join(' ');
  }

  Drupal.behaviors.modelGuidance = {
    attach(context) {
      once('model-guidance', selector, context).forEach((root) => {
        update(root);
        root.addEventListener('input', (event) => {
          if (event.target === root.querySelector(description)) {
            update(root);
          }
        });
        root.addEventListener(
          'change',
          async (event) => {
            if (event.target.type !== 'file') {
              return;
            }
            const state = {};
            selections.set(root, state);
            update(root);
            const [file] = event.target.files;
            if (file) {
              state.message = await advice(
                file,
                root.dataset.modelGuidance === 'scene',
              ).catch(() => '');
              if (selections.get(root) === state) {
                update(root);
              }
            }
          },
          true,
        );
      });
      // Drupal replaces the file input with a text alternative after upload.
      const root = context.closest?.(selector);
      if (root) {
        update(root);
      }
    },
  };
})(Drupal, once);
