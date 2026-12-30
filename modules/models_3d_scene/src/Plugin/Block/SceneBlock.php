<?php

declare(strict_types=1);

namespace Drupal\models_3d_scene\Plugin\Block;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\media\MediaInterface;
use Drupal\models_3d\ModelMedia;

/**
 * Refers to a reusable scene by UUID.
 */
#[Block(
  id: 'models_3d_scene',
  admin_label: new TranslatableMarkup('3D scene from Media'),
  category: new TranslatableMarkup('Media'),
)]
final class SceneBlock extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs the placement.
   */
  public function __construct(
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
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static($configuration, $plugin_id, $plugin_definition,
      $container->get('entity.repository'), $container->get('entity_type.manager'),
      $container->get('current_user'));
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return ['label_display' => '0'] + parent::defaultConfiguration();
  }

  /**
   * Resolves current Media independently for each page view.
   */
  private function media(): ?MediaInterface {
    return ModelMedia::load($this->repository, $this->configuration['media_uuid'] ?? '');
  }

  /**
   * {@inheritdoc}
   */
  protected function blockAccess(AccountInterface $account) {
    $media = $this->media();
    $access = ModelMedia::inspect($media, $account, ['zip'])['access'];
    return AccessResult::allowedIf($media && $media->bundle() === 'model_scene' && $media->get('name')->access('view', $account))
      ->setCacheMaxAge(0)->andIf($access);
  }

  /**
   * {@inheritdoc}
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
  public function blockForm($form, FormStateInterface $form_state): array {
    $form['scene'] = [
      '#type' => 'entity_autocomplete',
      '#title' => $this->t('3D scene'),
      '#description' => $this->t('Search by name for a published scene. Changes to the scene appear everywhere you use it.'),
      '#target_type' => 'media',
      '#selection_handler' => 'models_3d:media',
      '#selection_settings' => ['target_bundles' => ['model_scene'], 'formats' => ['zip']],
      '#default_value' => $this->blockAccess($this->account)->isAllowed() ? $this->media() : NULL,
      '#required' => TRUE,
    ];
    $url = Url::fromRoute('entity.media.add_form', ['media_type' => 'model_scene']);
    $form['add'] = [
      '#type' => 'link',
      '#title' => $this->t('Create a scene in a new tab'),
      '#url' => $url,
      '#attributes' => ['target' => '_blank', 'rel' => 'noopener'],
      '#access' => $this->account->hasPermission('assemble 3d scenes') && $url->access(),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function blockValidate($form, FormStateInterface $form_state): void {
    $id = $form_state->getValue('scene');
    if (!$id || !($media = $this->manager->getStorage('media')->load($id)) || $media->bundle() !== 'model_scene'
      || !$media->get('name')->access('view', $this->account)
      || !ModelMedia::inspect($media, $this->account, ['zip'])['access']->isAllowed()) {
      $form_state->setError($form['scene'], $this->t('Select a published scene that you can view.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function blockSubmit($form, FormStateInterface $form_state): void {
    $this->configuration['media_uuid'] = $this->manager->getStorage('media')->load($form_state->getValue('scene'))->uuid();
  }

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    $media = $this->media();
    if (!$media || $media->bundle() !== 'model_scene' || !$this->blockAccess($this->account)->isAllowed()) {
      return ['#cache' => ['max-age' => 0]];
    }
    if ($this->inPreview) {
      return ['#markup' => $this->t('@name · View the saved page to explore this scene.', ['@name' => $media->label()])];
    }
    return $this->manager->getViewBuilder('media')->view($media);
  }

}
