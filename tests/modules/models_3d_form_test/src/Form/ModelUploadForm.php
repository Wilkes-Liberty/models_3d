<?php

declare(strict_types=1);

namespace Drupal\models_3d_form_test\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Uploads a model through a custom form using the shared constraint.
 */
final class ModelUploadForm extends FormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'models_3d_form_test_upload';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['model'] = [
      '#type' => 'managed_file',
      '#title' => $this->t('Model'),
      '#description' => $this->t('Upload a complete STL, a triangular OBJ, or a self-contained GLB or glTF 2.0 model.'),
      '#upload_location' => 'public://models-3d-form-test',
      '#upload_validators' => [
        'FileExtension' => ['extensions' => 'obj stl glb gltf'],
        'ModelMesh' => [],
      ],
      '#required' => TRUE,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save model'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->messenger()->addStatus($this->t('Model accepted.'));
  }

}
