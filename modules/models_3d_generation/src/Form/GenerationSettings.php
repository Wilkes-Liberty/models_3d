<?php

declare(strict_types=1);

namespace Drupal\models_3d_generation\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\models_3d_generation\Provider;

/**
 * Enables visitor requests without making the service URL editable.
 */
final class GenerationSettings extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'models_3d_generation_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['models_3d_generation.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $provider = Provider::configured();
    $config = $this->configFactory()->get('models_3d_generation.settings');
    $enabled = $config->get('enabled') === TRUE;
    $locked = $config->hasOverrides('enabled');
    $form['provider'] = [
      '#type' => 'item',
      '#title' => $this->t('Approved service'),
      '#markup' => $provider
        ? $this->t('Requests will go to @host. This page does not contact the service.', ['@host' => parse_url($provider->endpoint, PHP_URL_HOST)])
        : $this->t('Generation is unavailable. Ask your deployment team to configure an approved HTTPS endpoint and protocol in settings.php.'),
    ];
    $form['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Allow visitors with permission to generate surfaces'),
      '#default_value' => $enabled,
      '#disabled' => $locked || (!$provider && !$enabled),
      '#description' => $this->t('Compatible viewers can send height in meters and weight in kilograms when a visitor requests a surface. Check the service terms, costs and data retention policy before you grant the Use 3D model generation permission.'),
    ];
    if ($locked) {
      $form['override'] = [
        '#type' => 'item',
        '#markup' => $this->t('Your deployment controls this setting. The value shown is read-only.'),
      ];
    }
    $form = parent::buildForm($form, $form_state);
    $form['actions']['submit']['#access'] = !$form['enabled']['#disabled'];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    if ($form_state->getValue('enabled') && !Provider::configured()) {
      $form_state->setErrorByName('enabled', $this->t('Configure an approved service before enabling generation.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if (!$this->configFactory()->get('models_3d_generation.settings')->hasOverrides('enabled')) {
      $this->config('models_3d_generation.settings')
        ->set('enabled', (bool) $form_state->getValue('enabled'))
        ->save();
    }
    parent::submitForm($form, $form_state);
  }

}
