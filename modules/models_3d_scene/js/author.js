((Drupal, once, $) => {
  Drupal.behaviors.models3dAuthor = {
    attach(context) {
      once('models-3d-form', '.models-3d-author', context).forEach((form) => {
        const search = form.querySelector('[name="scene_models"]');
        if (search) {
          const selected = document.createElement('div');
          selected.setAttribute('aria-live', 'polite');
          search.after(selected);
          const update = () => {
            const names = Drupal.autocomplete.splitValues(search.value);
            selected.replaceChildren();
            names.forEach((name, index) => {
              if (!/\(\d+\)"?$/.test(name)) return;
              const remove = document.createElement('button');
              remove.type = 'button';
              remove.className = 'button button--small';
              const title = name.replace(/\s*\(\d+\)"?$/, '').replace(/^"/, '');
              remove.textContent = `${title} ×`;
              remove.setAttribute(
                'aria-label',
                Drupal.t('Remove @title', { '@title': title }),
              );
              function removeSelection() {
                names.splice(index, 1);
                search.value = names.filter(Boolean).join(', ');
                update();
                search.focus();
              }
              remove.addEventListener('click', removeSelection);
              selected.append(remove);
            });
          };
          $(search).on('autocompleteselect.scene', () => {
            queueMicrotask(() => {
              search.value = `${search.value.replace(/,\s*$/, '')}, `;
              update();
            });
          });
          search.addEventListener('input', update);
          update();
        }
        const status = document.createElement('div');
        status.setAttribute('role', 'status');
        form.append(status);
        form.addEventListener('submit', (event) => {
          if (event.defaultPrevented) return;
          if (form.getAttribute('aria-busy') === 'true') {
            event.preventDefault();
            return;
          }
          form.setAttribute('aria-busy', 'true');
          status.textContent = Drupal.t(
            'Checking the package and scanning each part. Keep this tab open.',
          );
          event.submitter?.after(status);
        });
        window.addEventListener('pageshow', () => {
          form.removeAttribute('aria-busy');
          status.textContent = '';
        });
      });
    },
  };
})(Drupal, once, jQuery);
