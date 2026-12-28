<?php

namespace Drupal\models_3d\Plugin\Block;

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
use Drupal\models_3d\ModelMedia;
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
  protected const FORMATS = ModelMedia::FORMATS;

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
    return ModelMedia::load($this->repository, $this->configuration['media_uuid'] ?? '');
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
   * {@inheritdoc}
   */
  protected function blockAccess(AccountInterface $account) {
    return ModelMedia::inspect($this->media(), $account, static::FORMATS)['access'];
  }

  /**
   * {@inheritdoc}
   */
  public function blockForm($form, FormStateInterface $form_state): array {
    $media = $this->media();
    $selectable = $media && $media->get('name')->access('view', $this->account)
      && ModelMedia::inspect($media, $this->account, static::FORMATS)['access']->isAllowed();
    $form['model'] = [
      '#type' => 'entity_autocomplete',
      '#target_type' => 'media',
      '#title' => $this->t('3D model'),
      '#description' => $this->t('Choose published media with a single STL, OBJ, GLB or glTF file as its source.'),
      '#default_value' => $selectable ? $media : NULL,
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
    if (!ModelMedia::inspect($media, $this->account, static::FORMATS)['access']->isAllowed()) {
      $form_state->setErrorByName(implode('][', $form['model']['#parents'] ?? ['model']), $this->t('Choose published media with an accessible model of a supported type.'));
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
    $model = ModelMedia::inspect($media, $this->account, static::FORMATS);
    $build = [];
    CacheableMetadata::createFromObject($model['access'])->applyTo($build);
    if (!$media || !isset($model['field'])) {
      return $build;
    }
    if ($this->inPreview) {
      $label = $media->get('name')->access('view', $this->account, TRUE);
      CacheableMetadata::createFromRenderArray($build)->addCacheableDependency($label)->applyTo($build);
      return $build + ['preview' => ['#plain_text' => $label->isAllowed() ? $media->label() : $this->t('3D model')]];
    }
    $build['model'] = $model['field']->view([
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
