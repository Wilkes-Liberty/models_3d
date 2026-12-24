<?php

namespace Drupal\models_3d\Plugin\Block;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\media\MediaInterface;
use Drupal\file\FileInterface;
use Drupal\models_3d\Viewer;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Places one published Media item using its existing file source field.
 */
#[Block(
  id: 'models_3d_viewer',
  admin_label: new TranslatableMarkup('3D model from Media'),
  category: new TranslatableMarkup('Media'),
)]
class ModelBlock extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * Formats this placement can display.
   */
  protected const FORMATS = ['stl', 'obj', 'glb', 'gltf'];

  /**
   * Constructs the model block.
   */
  final public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected EntityRepositoryInterface $repository,
    protected EntityTypeManagerInterface $manager,
    protected AccountInterface $account,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static($configuration, $plugin_id, $plugin_definition,
      $container->get('entity.repository'), $container->get('entity_type.manager'),
      $container->get('current_user'));
  }

  /**
   * Resolves the current translation without storing site-local numeric IDs.
   */
  private function media(): ?MediaInterface {
    $uuid = $this->configuration['media_uuid'] ?? '';
    $media = $uuid ? $this->repository->loadEntityByUuid('media', $uuid) : NULL;
    return $media ? $this->repository->getTranslationFromContext($media) : NULL;
  }

  /**
   * Exposes the selected Media item to Layout Builder and usage trackers.
   */
  public function calculateDependencies(): array {
    $dependencies = parent::calculateDependencies();
    if ($media = $this->media()) {
      $dependencies['content'][] = $media->getConfigDependencyName();
    }
    return $dependencies;
  }

  /**
   * Checks both the published item and its file field before exposing a URL.
   */
  private function allowed(?MediaInterface $media, AccountInterface $account) {
    if (!$media) {
      return AccessResult::forbidden()->addCacheTags(['media_list']);
    }
    $result = AccessResult::allowedIf($media->isPublished())
      ->addCacheableDependency($media)
      ->addCacheContexts(['languages:language_content'])
      ->andIf($media->access('view', $account, TRUE));
    $name = $media->getSource()->getConfiguration()['source_field'] ?? '';
    if (!$result->isAllowed() || !$name || !$media->hasField($name)) {
      return AccessResult::forbidden()->addCacheableDependency($result);
    }
    $field = $media->get($name);
    $result = $result->andIf($field->access('view', $account, TRUE));
    if (!$result->isAllowed() || $field->getFieldDefinition()->getType() !== 'file' || count($field) !== 1) {
      return AccessResult::forbidden()->addCacheableDependency($result);
    }
    $file = $field->first()->get('entity')->getValue();
    if (!$file instanceof FileInterface) {
      return AccessResult::forbidden()->addCacheableDependency($result);
    }
    $format = strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION));
    return $result->andIf(AccessResult::allowedIf(in_array($format, static::FORMATS, TRUE)))
      ->addCacheableDependency($file);
  }

  /**
   * {@inheritdoc}
   */
  protected function blockAccess(AccountInterface $account) {
    return $this->allowed($this->media(), $account);
  }

  /**
   * {@inheritdoc}
   */
  public function blockForm($form, FormStateInterface $form_state): array {
    $media = $this->media();
    $form['model'] = [
      '#type' => 'entity_autocomplete',
      '#target_type' => 'media',
      '#title' => $this->t('3D model'),
      '#description' => $this->t('Choose published media with a single STL, OBJ, GLB or glTF file as its source.'),
      '#default_value' => $this->allowed($media, $this->account)->isAllowed() ? $media : NULL,
      '#required' => TRUE,
    ];
    $form['alternative'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Text alternative'),
      '#description' => $this->t('Describe the shape, scale and details someone should learn from this model.'),
      '#default_value' => $this->configuration['alternative'] ?? '',
      '#required' => TRUE,
    ];
    $form['renderer'] = Viewer::rendererElement($this->configuration['renderer'] ?? 'three');
    $form['loading'] = [
      '#type' => 'select',
      '#title' => $this->t('Load the model'),
      '#options' => ['request' => $this->t('When requested'), 'immediate' => $this->t('When the page opens')],
      '#default_value' => $this->configuration['loading'] ?? 'request',
      '#description' => $this->t('Choose When requested for large files. When the page opens starts the download immediately, even if the visitor never uses the model.'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function blockValidate($form, FormStateInterface $form_state): void {
    $id = $form_state->getValue('model');
    $media = $id ? $this->manager->getStorage('media')->load($id) : NULL;
    if (!$this->allowed($media, $this->account)->isAllowed()) {
      $form_state->setError($form['model'], $this->t('Choose published media with an accessible model of a supported type.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function blockSubmit($form, FormStateInterface $form_state): void {
    $media = $this->manager->getStorage('media')->load($form_state->getValue('model'));
    $this->configuration['media_uuid'] = $media->uuid();
    $this->configuration['alternative'] = trim($form_state->getValue('alternative'));
    $this->configuration['renderer'] = $form_state->getValue('renderer') ?? 'three';
    $this->configuration['loading'] = $form_state->getValue('loading');
  }

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    $media = $this->media();
    $access = $this->allowed($media, $this->account);
    $build = [];
    CacheableMetadata::createFromObject($access)->applyTo($build);
    if (!$media || !$access->isAllowed()) {
      return $build;
    }
    if ($this->inPreview) {
      return $build + ['preview' => ['#plain_text' => $media->label()]];
    }
    $field = $media->get($media->getSource()->getConfiguration()['source_field']);
    $build['model'] = $field->view([
      'type' => 'models_3d_viewer',
      'label' => 'hidden',
      'settings' => ['renderer' => $this->configuration['renderer'] ?? 'three'],
    ]);
    if (isset($build['model'][0]['description'])) {
      $item = &$build['model'][0];
      $item['description']['text']['#plain_text'] = $this->configuration['alternative'] ?? '';
      $item['#attributes']['data-loading'] = $this->configuration['loading'] ?? 'request';
    }
    return $build;
  }

}
