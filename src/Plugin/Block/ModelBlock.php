<?php

namespace Drupal\models_3d\Plugin\Block;

use Drupal\Component\Utility\Html;
use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\file\Validation\FileValidatorInterface;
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
   * Validates files that may predate the model upload widget.
   */
  protected FileValidatorInterface $fileValidator;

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
    $plugin = new static($configuration, $plugin_id, $plugin_definition,
      $container->get('entity.repository'), $container->get('entity_type.manager'),
      $container->get('current_user'));
    $plugin->fileValidator = $container->get('file.validator');
    return $plugin;
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    // The viewer already identifies the selected model.
    return ['label_display' => '0'] + parent::defaultConfiguration();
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
      '#selection_handler' => 'models_3d:media',
      '#selection_settings' => ['formats' => static::FORMATS, 'sort' => ['field' => 'name', 'direction' => 'ASC']],
      '#title' => $this->t('3D model'),
      '#description' => $this->t('Search by name for a published model. Each page uses the same Media item. Replacing the file updates every placement.'),
      '#default_value' => $selectable ? $media : NULL,
      '#required' => TRUE,
    ];
    // Offer a separate tab so the author keeps the unsaved layout.
    $type = $this->manager->getStorage('media_type')->load('model');
    if ($type && ($type->getSource()->getConfiguration()['source_field'] ?? '') === 'field_model_file') {
      $url = Url::fromRoute('entity.media.add_form', ['media_type' => 'model']);
      $form['add_model'] = [
        '#type' => 'link',
        '#title' => $this->t('Add a 3D model (opens in a new tab)'),
        '#url' => $url,
        '#attributes' => ['target' => '_blank', 'rel' => 'noopener'],
        '#access' => $url->access($this->account, TRUE),
      ];
    }
    $form['alternative'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Text alternative'),
      '#description' => $this->t('Leave blank to use the text alternative saved with the model. Enter a description here only if this page needs a different explanation.'),
      '#default_value' => $this->configuration['alternative'] ?? '',
    ];
    $form['renderer'] = Viewer::rendererElement($this->configuration['renderer'] ?? 'site');
    $form['loading'] = [
      '#type' => 'select',
      '#title' => $this->t('Load the model'),
      '#options' => [
        'site' => $this->t('Site default'),
        'request' => $this->t('When requested'),
        'immediate' => $this->t('When the page opens'),
      ],
      '#default_value' => $this->configuration['loading'] ?? 'site',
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
    $media = $media ? $this->repository->getTranslationFromContext($media) : NULL;
    $model = ModelMedia::inspect($media, $this->account, static::FORMATS);
    if (!$media || !$media->get('name')->access('view', $this->account) || !isset($model['field'])) {
      $form_state->setErrorByName(implode('][', $form['model']['#parents'] ?? ['model']), $this->t('Choose published media with an accessible model of a supported type.'));
      return;
    }
    // A compatible Media item may have been uploaded through another widget.
    // Inspect it on placement, never during search or a visitor's page view.
    $file = $model['file'];
    $key = implode('][', $form['model']['#parents'] ?? ['model']);
    if (!is_readable($file->getFileUri())) {
      $form_state->setErrorByName($key, $this->t('The model file is unavailable. Choose another model or ask its owner to restore the file.'));
      return;
    }
    $violations = $this->fileValidator->validate($file, ['ModelMesh' => []]);
    if (count($violations)) {
      $form_state->setErrorByName($key, $violations[0]->getMessage());
      return;
    }
    /** @var \Drupal\Core\Field\FieldItemInterface $item */
    $item = $model['field']->first();
    $description = $item->get('description')->getValue();
    if (trim((string) $form_state->getValue('alternative')) === '' && trim((string) $description) === '') {
      $form_state->setErrorByName(implode('][', $form['alternative']['#parents'] ?? ['alternative']), $this->t('This model has no text alternative. Describe its shape, scale and important features for this page.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function blockSubmit($form, FormStateInterface $form_state): void {
    $media = $this->manager->getStorage('media')->load($form_state->getValue('model'));
    $this->configuration['media_uuid'] = $media->uuid();
    $this->configuration['alternative'] = trim($form_state->getValue('alternative'));
    $this->configuration['renderer'] = $form_state->getValue('renderer') ?? 'site';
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
    $label = $media->get('name')->access('view', $this->account, TRUE);
    CacheableMetadata::createFromRenderArray($build)->addCacheableDependency($label)->applyTo($build);
    if ($this->inPreview) {
      return $build + ['preview' => ['#plain_text' => $label->isAllowed() ? $media->label() : $this->t('3D model')]];
    }
    $build['model'] = $model['field']->view([
      'type' => 'models_3d_viewer',
      'label' => 'hidden',
      'settings' => ['renderer' => $this->configuration['renderer'] ?? 'site'],
    ]);
    if (isset($build['model'][0]['description'])) {
      $item = &$build['model'][0];
      if ($label->isAllowed() && $media->label() !== '') {
        $item['title']['#value'] = Html::escape($media->label());
        $item['#attributes']['aria-label'] = $media->label();
      }
      $alternative = trim($this->configuration['alternative'] ?? '');
      if ($alternative !== '') {
        $item['description']['text']['#plain_text'] = $alternative;
      }
      if (in_array($this->configuration['loading'] ?? 'site', ['request', 'immediate'], TRUE)) {
        $item['#attributes']['data-loading'] = $this->configuration['loading'];
      }
    }
    return $build;
  }

}
