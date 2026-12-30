<?php

declare(strict_types=1);

namespace Drupal\models_3d\Plugin\Field\FieldWidget;

use Drupal\Core\Field\Attribute\FieldWidget;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\file\Plugin\Field\FieldWidget\FileWidget;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\ConstraintViolationListInterface;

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
   * Help text for the source file when the field has no description.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   Description shown under the source file input.
   */
  private function sourceDescription(): TranslatableMarkup {
    return $this->t('Upload a complete STL, a triangular OBJ, or a self-contained GLB or glTF 2.0 model.');
  }

  /**
   * {@inheritdoc}
   */
  public function formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state) {
    if ($this->isBlankDescription($element['#description'] ?? NULL)) {
      $element['#description'] = $this->sourceDescription();
    }
    $element = parent::formElement($items, $delta, $element, $form, $form_state);
    $element['#upload_validators']['ModelMesh'] = [];
    $element['#element_validate'][] = [static::class, 'validateModel'];
    $element['#process'][] = [static::class, 'processModel'];
    return $element;
  }

  /**
   * Whether the field provided no editor-facing description.
   *
   * @param mixed $description
   *   The widget description from the field or parent element.
   *
   * @return bool
   *   TRUE when editors would see no help text.
   */
  private function isBlankDescription(mixed $description): bool {
    if ($description === NULL || $description === '') {
      return TRUE;
    }
    if (is_array($description)) {
      return $description === [];
    }
    return trim(strip_tags((string) $description)) === '';
  }

  /**
   * {@inheritdoc}
   *
   * Core File widgets can surface a NotNull message that names no field after
   * an empty or refused upload. Skip those so the named required and mesh
   * messages remain.
   */
  public function flagErrors(FieldItemListInterface $items, ConstraintViolationListInterface $violations, array $form, FormStateInterface $form_state): void {
    $named = new ConstraintViolationList();
    foreach ($violations as $violation) {
      if ($this->isUnnamedNullViolation($violation)) {
        continue;
      }
      $named->add($violation);
    }
    parent::flagErrors($items, $named, $form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function errorElement(array $element, ConstraintViolationInterface $error, array $form, FormStateInterface $form_state): array {
    return $element;
  }

  /**
   * Sets a missing required upload as an error on the source field key.
   *
   * @param array $element
   *   The managed file element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current form state.
   */
  public static function validateModel(array &$element, FormStateInterface $form_state): void {
    $clicked = $form_state->getTriggeringElement();
    $parents = is_array($clicked) && is_array($clicked['#parents'] ?? NULL) ? $clicked['#parents'] : [];
    $button = $parents !== [] ? end($parents) : '';
    if (in_array($button, ['upload_button', 'remove_button'], TRUE)) {
      return;
    }
    $fids = $element['#value']['fids'] ?? [];
    if (!empty($element['#required']) && empty($fids) && !$form_state->getError($element)) {
      $title = $element['#title'] ?? t('File');
      $form_state->setErrorByName(implode('][', $element['#parents']), t('@name field is required.', [
        '@name' => $title,
      ]));
    }
  }

  /**
   * Labels the optional text alternative on an accepted upload.
   *
   * @param array $element
   *   The managed file element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current form state.
   * @param array $form
   *   The complete form.
   *
   * @return array
   *   The processed element.
   */
  public static function processModel(array $element, FormStateInterface $form_state, array $form): array {
    if (isset($element['description'])) {
      $element['description']['#title'] = t('Text alternative');
      $element['description']['#description'] = t('Describe the shape, scale, units and a source a reader can verify.');
    }
    return $element;
  }

  /**
   * Detects the generic NotNull message that does not name a field.
   *
   * @param \Symfony\Component\Validator\ConstraintViolationInterface $violation
   *   A constraint violation from the field item list.
   *
   * @return bool
   *   TRUE when the message is the unnamed empty-value template.
   */
  private function isUnnamedNullViolation(ConstraintViolationInterface $violation): bool {
    return $violation->getMessageTemplate() === 'This value should not be null.';
  }

}
