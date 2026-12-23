/**
 * @param {object} Drupal Drupal behavior API.
 * @file
 * Enforces local resources even for media imported outside the upload widget.
 */
(function localModels(Drupal) {
  Drupal.models3dBlob = async (url, format, signal) => {
    const response = await fetch(url, {
      signal,
      mode: 'same-origin',
      redirect: 'error',
    });
    const limit = format === 'glb' ? 33554432 : 16777216;
    if (
      !response.ok ||
      Number(response.headers.get('Content-Length')) > limit
    ) {
      throw new Error('Model unavailable');
    }
    const bytes = await response.arrayBuffer();
    signal.throwIfAborted();
    if (!bytes.byteLength || bytes.byteLength > limit)
      throw new Error('Invalid model size');
    let json = bytes;
    if (format === 'glb') {
      const header = new DataView(bytes);
      const length = header.getUint32(12, true);
      if (
        header.getUint32(0, true) !== 0x46546c67 ||
        header.getUint32(4, true) !== 2 ||
        header.getUint32(8, true) !== bytes.byteLength ||
        header.getUint32(16, true) !== 0x4e4f534a ||
        length % 4 ||
        length > 16777216 ||
        length + 20 > bytes.byteLength
      ) {
        throw new Error('Invalid GLB');
      }
      const offset = length + 20;
      if (
        offset !== bytes.byteLength &&
        (header.getUint32(offset + 4, true) !== 0x004e4942 ||
          offset + 8 + header.getUint32(offset, true) !== bytes.byteLength)
      ) {
        throw new Error('Invalid binary chunk');
      }
      json = bytes.slice(20, offset);
    }
    const asset = JSON.parse(
      new TextDecoder('utf-8', { fatal: true }).decode(json),
      (key, value) => {
        if (
          key === 'extensions' ||
          (key === 'uri' &&
            (typeof value !== 'string' ||
              !/^data:(application\/(octet-stream|gltf-buffer)|image\/(png|jpeg));base64,/.test(
                value,
              )))
        ) {
          throw new Error('Only embedded model resources are supported');
        }
        return value;
      },
    );
    if (
      asset.asset?.version !== '2.0' ||
      asset.extensionsUsed?.length ||
      asset.extensionsRequired?.length ||
      !Array.isArray(asset.meshes) ||
      !asset.meshes.length
    )
      throw new Error('Unsupported model');
    const blob = URL.createObjectURL(
      new Blob([bytes], {
        type: format === 'glb' ? 'model/gltf-binary' : 'model/gltf+json',
      }),
    );
    signal.addEventListener('abort', () => URL.revokeObjectURL(blob), {
      once: true,
    });
    return blob;
  };
})(Drupal);
