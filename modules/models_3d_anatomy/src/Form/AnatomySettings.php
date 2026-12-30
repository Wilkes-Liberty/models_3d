<?php

declare(strict_types=1);

namespace Drupal\models_3d_anatomy\Form;

use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\models_3d\ModelMedia;
use Drupal\models_3d_anatomy\AnatomyProfile;
use Drupal\models_3d_anatomy\Inventory;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Approves data separately from the editor's ZIP upload.
 */
final class AnatomySettings extends ConfigFormBase {

  /**
   * Entity translations.
   */
  protected EntityRepositoryInterface $repository;

  /**
   * Media storage.
   */
  protected EntityTypeManagerInterface $entities;

  /**
   * Optional service availability.
   */
  protected ModuleHandlerInterface $modules;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->repository = $container->get('entity.repository');
    $form->entities = $container->get('entity_type.manager');
    $form->modules = $container->get('module_handler');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'models_3d_anatomy_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['models_3d_anatomy.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attributes']['enctype'] = 'multipart/form-data';
    $form['intro'] = [
      '#markup' => $this->t('<p>Review the inventory supplied by the model owner. It maps the four face variants and six airway parts to files in an exact ZIP. Approving a profile makes its controls available when an editor adds a matching 3D scene. The original archive stays private.</p>'),
    ];
    $form['profiles'] = ['#tree' => TRUE];
    $profiles = $this->config('models_3d_anatomy.settings')->get('profiles') ?? [];
    $generation = $this->modules->moduleExists('models_3d_generation');
    foreach (is_array($profiles) ? $profiles : [] as $index => $entry) {
      try {
        $data = Inventory::read(is_string($entry['inventory'] ?? NULL) ? $entry['inventory'] : '');
      }
      catch (\InvalidArgumentException) {
        $form['profiles'][$index]['remove'] = [
          '#type' => 'checkbox',
          '#title' => $this->t('Remove invalid profile @number', ['@number' => $index]),
          '#description' => $this->t('This profile is inactive. Remove it and import a valid inventory.'),
        ];
        continue;
      }
      $form['profiles'][$index] = [
        '#type' => 'details',
        '#title' => $this->t('@title · @count parts', ['@title' => $data['title'], '@count' => count($data['files'])]),
        '#open' => TRUE,
        'digest' => [
          '#markup' => $this->t('<p>Approved ZIP digest (SHA-256)</p><code>@digest</code><p>@notes</p>', [
            '@digest' => $data['archive'],
            '@notes' => $data['notes'],
          ]),
        ],
        'supplement' => [
          '#type' => 'entity_autocomplete',
          '#target_type' => 'media',
          '#selection_settings' => ['target_bundles' => ['model_scene']],
          '#title' => $this->t('Additional high-resolution scene'),
          '#description' => $this->t('Optional. Select a published six-part scene from the reviewed inventory. Only visitors who can view both scenes will see the additional resolution.'),
          '#default_value' => ModelMedia::load($this->repository, is_string($entry['supplement'] ?? NULL) ? $entry['supplement'] : ''),
          '#access' => !empty($data['detail']),
        ],
        'generation' => [
          '#type' => 'checkbox',
          '#title' => $this->t('Offer lower airway generation and STL export'),
          '#default_value' => $generation && ($entry['generation'] ?? FALSE) === TRUE,
          '#disabled' => !$generation,
          '#description' => $generation ? $this->t('The service must also be configured and enabled. Only visitors with permission can use it.') : $this->t('Enable 3D Model Generation and configure an approved service to make this available.'),
        ],
        'remove' => [
          '#type' => 'checkbox',
          '#title' => $this->t('Withdraw this approval'),
          '#description' => $this->t('Existing scenes keep their geometry. The guided controls disappear and the original ZIP requires approval again before another import.'),
        ],
      ];
    }
    $form['inventory'] = [
      '#type' => 'file',
      '#title' => $this->t('Reviewed inventory (JSON)'),
      '#description' => $this->t('Choose the data file supplied separately from the ZIP. Maximum 128 KiB. No scripts or service URLs are accepted.'),
      '#attributes' => ['accept' => '.json'],
    ];
    $form['approve'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('I verified the inventory and archive digest with the model owner.'),
      '#description' => $this->t('Required for each new profile. Only approve content cleared for the intended audience. All listed meshes, including hidden ones, are available to scene viewers.'),
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    $profiles = [];
    $stored = $this->config('models_3d_anatomy.settings')->get('profiles');
    foreach (is_array($stored) ? $stored : [] as $index => $entry) {
      $values = $form_state->getValue(['profiles', $index]);
      if (!empty($values['remove'])) {
        continue;
      }
      if (!isset($form['profiles'][$index]['generation'])) {
        $form_state->setErrorByName('profiles', $this->t('Remove the invalid profile before saving.'));
        return;
      }
      if (array_key_exists('supplement', $values)) {
        $entry['supplement'] = '';
        if ($id = $values['supplement']) {
          $media = $this->entities->getStorage('media')->load($id);
          if (!(new AnatomyProfile($entry, $this->currentUser()))->supplement($media)) {
            $form_state->setError($form['profiles'][$index]['supplement'], $this->t('Choose a published scene with the six matching high-resolution parts.'));
            return;
          }
          $entry['supplement'] = $media->uuid();
        }
      }
      $entry['generation'] = $this->modules->moduleExists('models_3d_generation') && !empty($values['generation']);
      $profiles[] = $entry;
    }
    $file = $this->getRequest()->files->all('files')['inventory'] ?? NULL;
    if ($file instanceof UploadedFile) {
      if (!$form_state->getValue('approve') || !$file->isValid() || $file->getSize() > 131072 || strtolower($file->getClientOriginalExtension()) !== 'json') {
        $form_state->setErrorByName('inventory', $this->t('Choose a valid JSON file up to 128 KiB and confirm that you verified its source.'));
        return;
      }
      try {
        $data = Inventory::read($file->getContent());
      }
      catch (\InvalidArgumentException $e) {
        $form_state->setErrorByName('inventory', $this->t('Check the inventory. @reason', ['@reason' => $e->getMessage()]));
        return;
      }
      foreach ($profiles as $existing) {
        if (Inventory::read($existing['inventory'])['archive'] === $data['archive']) {
          $form_state->setErrorByName('inventory', $this->t('This ZIP already has an approved inventory. Withdraw that approval to replace it.'));
          return;
        }
      }
      $profiles[] = [
        'inventory' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        'supplement' => '',
        'generation' => FALSE,
      ];
    }
    elseif ($form_state->getValue('approve')) {
      $form_state->setErrorByName('inventory', $this->t('Choose a reviewed inventory file first.'));
    }
    $form_state->set('approved_profiles', $profiles);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config('models_3d_anatomy.settings')->set('profiles', $form_state->get('approved_profiles'))->save();
    parent::submitForm($form, $form_state);
  }

}
