<?php

namespace Drupal\models_3d\Plugin\Field\FieldFormatter;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\file\FileInterface;
use Drupal\file\Plugin\Field\FieldFormatter\FileFormatterBase;
use Drupal\models_3d\Viewer;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Displays local file references with Drupal's normal file access checks.
 */
#[FieldFormatter(
  id: 'models_3d_viewer',
  label: new TranslatableMarkup('3D model viewer'),
  field_types: ['file'],
)]
final class ModelFormatter extends FileFormatterBase {

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $plugin = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $plugin->urls = $container->get('file_url_generator');
    return $plugin;
  }

  /**
   * Generates base-path aware local links.
   */
  protected FileUrlGeneratorInterface $urls;

  /**
   * {@inheritdoc}
   */
  public static function defaultSettings(): array {
    return ['renderer' => 'site'] + parent::defaultSettings();
  }

  /**
   * {@inheritdoc}
   */
  public function settingsForm(array $form, FormStateInterface $form_state): array {
    return ['renderer' => Viewer::rendererElement($this->getSetting('renderer'))];
  }

  /**
   * {@inheritdoc}
   */
  public function settingsSummary(): array {
    $element = Viewer::rendererElement($this->getSetting('renderer'));
    return [$element['#options'][$element['#default_value']]];
  }

  /**
   * Require download access before exposing the model URL or file name.
   */
  protected function checkAccess(EntityInterface $entity) {
    if (!$entity instanceof FileInterface) {
      return AccessResult::forbidden();
    }
    return parent::checkAccess($entity)
      ->andIf($entity->access('download', NULL, TRUE))
      ->andIf($entity->get('filename')->access('view', NULL, TRUE))
      ->andIf($entity->get('uri')->access('view', NULL, TRUE));
  }

  /**
   * {@inheritdoc}
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $elements = [];
    /** @var \Drupal\file\FileInterface $file */
    foreach ($this->getEntitiesToView($items, $langcode) as $delta => $file) {
      $format = strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION));
      $url = $this->urls->generate($file->getFileUri());
      if (!$url->isExternal() && in_array($format, ['stl', 'obj', 'glb', 'gltf'], TRUE)) {
        $elements[$delta] = Viewer::build($url, $format, $file->getFilename(), (string) $items[$delta]->get('description')->getValue(), loading: 'site', renderer: $this->getSetting('renderer'));
      }
    }
    return $elements;
  }

}
