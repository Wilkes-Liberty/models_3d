/**
 * @file
 * Builds viewer placements from query parameters and attaches the behavior.
 */

/**
 * @param {object} Drupal
 *   Behavior registry for the test page.
 * @param {object} drupalSettings
 *   Paths to the viewer scripts.
 */
(function boot(Drupal, drupalSettings) {
  function start() {
    const params = new URLSearchParams(window.location.search);
    const renderer = params.get('renderer') || 'three';
    const format = params.get('format') || 'obj';
    const loading = params.get('loading') || 'request';
    const lang = params.get('lang') || 'en';
    const missing = params.get('missing') || '';
    const dual = params.get('dual') === '1';
    const binary = params.get('binary') === '1';

    Drupal.locale = lang;
    document.documentElement.lang = lang;

    drupalSettings.models3dPath = '/js/vendor/';
    drupalSettings.models3dDecoders = {
      draco: '/js/vendor/decoders/draco/',
      ktx2: '/js/vendor/decoders/basis/',
    };
    drupalSettings.models3dEngines = {};
    if (missing !== 'babylon') {
      drupalSettings.models3dEngines.babylon = '/js/vendor/babylon.js';
    }
    if (missing !== 'vtk') {
      drupalSettings.models3dEngines.vtk = '/js/vendor/vtk.js';
    }
    if (missing !== 'google') {
      drupalSettings.models3dEngines.google = '/js/vendor/model-viewer.js';
    }

    const extension = ['stl', 'glb', 'gltf'].includes(format) ? format : 'obj';
    const file =
      binary && format === 'stl' ? 'solid.stl' : `triangle.${extension}`;

    function placement(id, engine) {
      const root = document.createElement('div');
      root.id = id;
      root.className = 'models-3d';
      root.setAttribute('role', 'group');
      root.setAttribute('aria-label', 'Triangle');
      root.dataset.format = format;
      root.dataset.loading = loading;
      root.dataset.renderer = engine;
      if (missing === 'preview') {
        root.dataset.preview = 'unavailable';
      }
      const title = document.createElement('strong');
      title.textContent = file;
      const description = document.createElement('div');
      description.textContent =
        'Right triangle in the XY plane. Units are meters. Synthetic fixture.';
      const download = document.createElement('a');
      download.className = 'models-3d__download';
      download.href = `/models/${file}`;
      download.textContent = `Download ${file}`;
      download.setAttribute('download', '');
      root.append(title, description, download);
      if (root.dataset.preview === 'unavailable') {
        const note = document.createElement('p');
        note.textContent = Drupal.t(
          'The 3D preview is unavailable. You can still read the description or download the file.',
        );
        root.append(note);
      }
      document.body.append(root);
      return root;
    }

    placement('primary', renderer);
    if (dual) {
      placement('secondary', renderer);
    }
    Drupal.behaviors.models3d.attach(document);
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start, { once: true });
  } else {
    start();
  }
})(Drupal, drupalSettings);
