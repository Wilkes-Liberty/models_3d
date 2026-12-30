<?php

declare(strict_types=1);

namespace Drupal\models_3d\Plugin\EntityReferenceSelection;

use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\Attribute\EntityReferenceSelection;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\media\Plugin\EntityReferenceSelection\MediaSelection;
use Drupal\models_3d\ModelMedia;

/**
 * Finds published models that the editor can name, view and download.
 */
#[EntityReferenceSelection(
  id: 'models_3d:media',
  label: new TranslatableMarkup('Published 3D models'),
  group: 'models_3d',
  weight: 0,
  entity_types: ['media'],
)]
final class ModelSelection extends MediaSelection {

  /**
   * {@inheritdoc}
   */
  protected function buildEntityQuery($match = NULL, $match_operator = 'CONTAINS') {
    $query = parent::buildEntityQuery($match, $match_operator);
    $query->condition('status', 1);
    // Keep ordinary documents and images out of the search results before
    // applying the suggestion limit. Include existing File source bundles.
    $fields = [];
    $types = $this->entityTypeManager->getStorage('media_type')->loadMultiple();
    foreach ($types as $type) {
      $field = $type->getSource()->getSourceFieldDefinition($type);
      if ($field && $field->getType() === 'file') {
        $fields[$field->getName()] = TRUE;
      }
    }
    if (!$fields || !$this->formats()) {
      return $query->condition('mid', 0);
    }
    $conditions = $query->orConditionGroup();
    foreach (array_keys($fields) as $field) {
      foreach ($this->formats() as $extension) {
        $conditions->condition($field . '.entity:file.filename', '.' . $extension, 'ENDS_WITH');
      }
    }
    return $query->condition($conditions)->sort('mid');
  }

  /**
   * Limits suggestions to formats allowed for this placement.
   */
  private function formats(): array {
    if (($this->configuration['target_bundles'] ?? []) === ['model_scene']
      && ($this->configuration['formats'] ?? []) === ['zip']) {
      return ['zip'];
    }
    return array_intersect(ModelMedia::FORMATS, $this->configuration['formats'] ?? ModelMedia::FORMATS);
  }

  /**
   * Checks field and download access in the current content language.
   */
  private function accessible(array $ids): array {
    $models = [];
    foreach ($this->entityTypeManager->getStorage('media')->loadMultiple($ids) as $id => $media) {
      $media = $this->entityRepository->getTranslationFromContext($media);
      if (!$media->get('name')->access('view', $this->currentUser)) {
        continue;
      }
      $model = ModelMedia::inspect($media, $this->currentUser, $this->formats());
      if (!empty($this->configuration['public_models']) && (!isset($model['file'])
        || !str_starts_with($model['file']->getFileUri(), 'public://'))) {
        continue;
      }
      if (isset($model['format'])) {
        $models[$id] = [$media, $model['format']];
      }
    }
    return $models;
  }

  /**
   * Applies the suggestion limit after checking file and field access.
   */
  private function matches(?string $match, string $operator, int $limit = 0): \Generator {
    $query = $this->buildEntityQuery($match, $operator);
    $batch = $limit > 0 ? min(50, $limit) : 50;
    $offset = 0;
    $shown = 0;
    do {
      $ids = $query->range($offset, $batch)->execute();
      foreach ($this->accessible($ids) as $id => $model) {
        yield $id => $model;
        if ($limit > 0 && ++$shown >= $limit) {
          return;
        }
      }
      $offset += $batch;
    } while (count($ids) === $batch);
  }

  /**
   * {@inheritdoc}
   */
  public function countReferenceableEntities($match = NULL, $match_operator = 'CONTAINS') {
    return iterator_count($this->matches($match, $match_operator));
  }

  /**
   * {@inheritdoc}
   */
  public function getReferenceableEntities($match = NULL, $match_operator = 'CONTAINS', $limit = 0) {
    $options = [];
    foreach ($this->matches($match, $match_operator, $limit) as $id => [$media, $format]) {
      $options[$media->bundle()][$id] = Html::escape($media->label() ?? '') . ' · ' . strtoupper($format);
    }
    return $options;
  }

  /**
   * {@inheritdoc}
   */
  public function validateReferenceableEntities(array $ids) {
    return array_keys($this->accessible(parent::validateReferenceableEntities($ids)));
  }

}
