/**
 * @file
 * Bounds model transfers for standalone viewers and scene placements.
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
})(Drupal);
