<?php

namespace Drupal\models_3d\Plugin\Field\FieldWidget;

use Drupal\Core\Field\Attribute\FieldWidget;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\file\Plugin\Field\FieldWidget\FileWidget;

/**
 * Adds mesh inspection to opted-in file widgets only.
 */
#[FieldWidget(
  id: 'models_3d_upload',
  label: new TranslatableMarkup('3D model upload'),
  field_types: ['file'],
)]
final class ModelUpload extends FileWidget {

  /**
   * {@inheritdoc}
   */
  public function formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state) {
    $element = parent::formElement($items, $delta, $element, $form, $form_state);
    $element['#upload_validators']['ModelMesh'] = [];
    return $element;
  }

}
