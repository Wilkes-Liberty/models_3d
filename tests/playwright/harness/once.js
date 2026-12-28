/**
 * @file
 * Minimal Drupal once() stand-in for the viewer harness.
 */

/**
 * @param {Window} global
 *   Browser window for the test page.
 */
(function onceApi(global) {
  const seen = new WeakMap();

  function once(id, elements) {
    const list = Array.from(elements);
    return list.filter((element) => {
      let ids = seen.get(element);
      if (!ids) {
        ids = new Set();
        seen.set(element, ids);
      }
      if (ids.has(id)) {
        return false;
      }
      ids.add(id);
      return true;
    });
  }

  once.remove = function remove(id, elements) {
    const list = Array.from(elements);
    list.forEach((element) => {
      seen.get(element)?.delete(id);
    });
    return list;
  };

  global.once = once;
})(window);
