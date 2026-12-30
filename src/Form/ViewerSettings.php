<?php

declare(strict_types=1);

namespace Drupal\models_3d\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\models_3d\Viewer;

/**
 * Selects defaults for single models without rewriting saved placements.
 */
final class ViewerSettings extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'models_3d_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['models_3d.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->configFactory()->get('models_3d.settings');
    $form['scope'] = [
      '#markup' => '<p>' . $this->t('These defaults apply to single models. Choose Site default in a block or under Manage display to follow these settings. Explicit choices and multipart scenes stay unchanged.') . '</p>',
    ];
    $form['loading'] = [
      '#type' => 'radios',
      '#title' => $this->t('Load the model'),
      '#options' => [
        'request' => $this->t('When requested'),
        'immediate' => $this->t('When the page opens'),
      ],
      '#description' => $this->t('Choose When requested to save bandwidth, especially on pages with large files or several models.'),
      '#default_value' => Viewer::defaultLoading(),
    ];
    $renderer = $config->get('renderer') ?? 'three';
    $form['renderer'] = Viewer::rendererElement($renderer, FALSE);
    $form['renderer']['#title'] = $this->t('Default library for STL and OBJ files');
    if (!isset($form['renderer']['#options'][$renderer])) {
      $form['renderer']['#options'][$renderer] = $this->t('@name (unavailable)', ['@name' => $renderer]);
      $form['renderer']['#default_value'] = $renderer;
      $form['renderer']['#description'] = $this->t('The selected library is unavailable. The viewer tries Three.js until the library returns or you choose a replacement.');
    }
    $rows = [];
    foreach ([
      'Three.js' => Viewer::hasThreeFiles(),
      'Babylon.js' => models_3d_babylon_path(),
      'VTK.js' => models_3d_asset('vtk.js'),
      'Google model-viewer' => models_3d_asset('model-viewer.js'),
    ] as $name => $ready) {
      $rows[] = [$name, $ready ? $this->t('Files present') : $this->t('Files missing')];
    }
    $form['libraries'] = [
      '#type' => 'table',
      '#header' => [$this->t('Library'), $this->t('Local files')],
      '#rows' => $rows,
      '#caption' => $this->t('Ask your deployment team to install missing libraries. GLB and glTF use Google model-viewer.'),
    ];
    $form = parent::buildForm($form, $form_state);
    foreach (['loading', 'renderer'] as $key) {
      if ($config->hasOverrides($key)) {
        $form[$key]['#disabled'] = TRUE;
        $form[$key]['#description'] = $this->t('Your deployment controls this setting. The value shown is read-only.');
      }
    }
    $form['actions']['submit']['#access'] = !$config->hasOverrides('loading') || !$config->hasOverrides('renderer');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $active = $this->configFactory()->get('models_3d.settings');
    $config = $this->config('models_3d.settings');
    foreach (['loading', 'renderer'] as $key) {
      if (!$active->hasOverrides($key)) {
        $config->set($key, $form_state->getValue($key));
      }
    }
    $config->save();
    parent::submitForm($form, $form_state);
  }

}
