/**
 * @file
 * Drupal.t and settings for the standalone viewer harness.
 */

/**
 * @param {Window} global
 *   Browser window for the test page.
 */
(function drupalApi(global) {
  const french = {
    'The 3D preview is unavailable. You can still read the description or download the file.':
      'L’aperçu 3D est indisponible. Vous pouvez encore lire la description ou télécharger le fichier.',
    'View in 3D': 'Voir en 3D',
    'Loading canceled.': 'Chargement annulé.',
    'Cancel loading': 'Annuler le chargement',
    'Loading model…': 'Chargement du modèle…',
    'Rotate left': 'Rotation à gauche',
    'Rotate right': 'Rotation à droite',
    'Tilt up': 'Incliner vers le haut',
    'Tilt down': 'Incliner vers le bas',
    'Maximum zoom, @percent%.': 'Zoom maximum, @percent %.',
    'Minimum zoom, @percent%.': 'Zoom minimum, @percent %.',
    'Zoom @percent%.': 'Zoom @percent %.',
    'Zoom in': 'Zoom avant',
    'Zoom out': 'Zoom arrière',
    'Left pan limit reached.': 'Limite de panoramique gauche atteinte.',
    'Right pan limit reached.': 'Limite de panoramique droite atteinte.',
    'Panned left.': 'Panoramique à gauche.',
    'Panned right.': 'Panoramique à droite.',
    'Pan left': 'Panoramique gauche',
    'Pan right': 'Panoramique droite',
    'View reset. Zoom 100%.': 'Vue réinitialisée. Zoom 100 %.',
    'Reset view': 'Réinitialiser la vue',
    'Model ready. Reduced motion is on. Use the buttons to change the view in steps.':
      'Modèle prêt. Les mouvements réduits sont activés. Utilisez les boutons pour modifier la vue par paliers.',
    'Model ready. Drag to rotate, hold Shift and drag to pan, or use the buttons.':
      'Modèle prêt. Faites glisser pour pivoter, maintenez Maj pour déplacer la vue ou utilisez les boutons.',
  };

  const Drupal = {
    locale: 'en',
    behaviors: {},
    t(string, args) {
      let out =
        Drupal.locale === 'fr' && french[string] ? french[string] : string;
      if (args) {
        Object.keys(args).forEach((key) => {
          out = out.split(key).join(String(args[key]));
        });
      }
      return out;
    },
  };

  global.Drupal = Drupal;
  global.drupalSettings = global.drupalSettings || {};
})(window);
