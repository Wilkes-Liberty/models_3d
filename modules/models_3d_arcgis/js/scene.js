/**
 * @param {object} Drupal Drupal behavior and translation API.
 * @param {Function} once Drupal initialization guard.
 * @file
 * Adds a local model to an existing ArcGIS scene without loading another SDK.
 */
(function modelScenes(Drupal, once) {
  const placements = new WeakMap();
  function attach(root) {
    const options = JSON.parse(root.dataset.modelPlacement);
    const link = root.querySelector('.models-3d__download');
    const status = document.createElement('p');
    status.setAttribute('role', 'status');
    root.append(status);
    let active;
    let controller;
    const clear = () => {
      controller?.abort();
      active = null;
      status.textContent = '';
    };

    async function ready(event) {
      const scene = event.target;
      if (
        !scene.matches('arcgis-scene') ||
        !scene.view?.ready ||
        scene === active
      )
        return;
      clear();
      active = scene;
      controller = new AbortController();
      const { signal } = controller;
      status.textContent = Drupal.t('Loading the model at its location…');
      try {
        const [Graphic, GraphicsLayer, href] = await Promise.all([
          window.$arcgis.import('@arcgis/core/Graphic.js'),
          window.$arcgis.import('@arcgis/core/layers/GraphicsLayer.js'),
          Drupal.models3dBlob(link.href, options.format, signal),
        ]);
        signal.throwIfAborted();
        const graphic = new Graphic({
          geometry: {
            type: 'point',
            longitude: options.longitude,
            latitude: options.latitude,
            z: options.elevation,
            spatialReference: { wkid: 4326 },
          },
          symbol: {
            type: 'point-3d',
            symbolLayers: [
              {
                type: 'object',
                resource: { href },
                anchor: 'bottom',
                height: options.height,
                heading: options.heading,
              },
            ],
          },
        });
        const layer = new GraphicsLayer({
          title:
            root.querySelector('strong')?.textContent || Drupal.t('3D model'),
          elevationInfo: { mode: 'relative-to-ground', unit: 'meters' },
          graphics: [graphic],
        });
        const { view } = scene;
        view.map.add(layer);
        signal.addEventListener(
          'abort',
          () => {
            if (!view.destroyed) view.map?.remove(layer);
            layer.destroy();
          },
          { once: true },
        );
        await view.whenLayerView(layer);
        signal.throwIfAborted();
        // Graphics use a ground-relative offset. The camera needs an absolute
        // target, otherwise a mountain scene can put the camera underground.
        const ground = await view.map.ground.queryElevation(graphic.geometry, {
          signal,
        });
        signal.throwIfAborted();
        const target = ground.geometry;
        target.z = (target.z || 0) + options.elevation + options.height / 2;
        await view.goTo(
          {
            target,
            scale: Math.max(100, options.height * 40),
            tilt: 45,
          },
          { animate: false },
        );
        if (!signal.aborted)
          status.textContent = Drupal.t(
            'Scene centered on the model location.',
          );
      } catch {
        if (!signal.aborted) {
          clear();
          status.textContent = Drupal.t(
            'The model location could not be shown. The description and download are still available.',
          );
        }
      }
    }
    // The ArcGIS block owns consent, scene lifetime and its existing session.
    root.addEventListener('arcgisViewReadyChange', ready, true);
    const observer = new MutationObserver(() => {
      if (active && !root.contains(active)) clear();
    });
    observer.observe(root, { childList: true, subtree: true });
    placements.set(root, () => {
      observer.disconnect();
      root.removeEventListener('arcgisViewReadyChange', ready, true);
      clear();
      status.remove();
    });
  }
  Drupal.behaviors.models3dScene = {
    attach(context) {
      once('models-3d-scene', '[data-model-placement]', context).forEach(
        attach,
      );
    },
    detach(context, settings, trigger) {
      if (trigger === 'unload') {
        once
          .remove('models-3d-scene', '[data-model-placement]', context)
          .forEach((root) => {
            placements.get(root)?.();
            placements.delete(root);
          });
      }
    },
  };
})(Drupal, once);
