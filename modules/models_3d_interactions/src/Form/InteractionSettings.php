<?php

declare(strict_types=1);

namespace Drupal\models_3d_interactions\Form;

use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\models_3d\ModelMedia;
use Drupal\models_3d_interactions\InteractionProfile;
use Drupal\models_3d_interactions\Inventory;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Approves data separately from the editor's ZIP upload.
 */
final class InteractionSettings extends ConfigFormBase {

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
    return 'models_3d_interactions_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['models_3d_interactions.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attributes']['enctype'] = 'multipart/form-data';
    $form['intro'] = [
      '#markup' => $this->t('<p>You can create tours and reshape parts without an inventory. To offer interchangeable variants, shape controls and a grid editor, approve the model owner’s inventory here. An editor can then import the matching ZIP as a 3D scene. The original archive stays private.</p>'),
    ];
    $form['profiles'] = ['#tree' => TRUE];
    $profiles = $this->config('models_3d_interactions.settings')->get('profiles') ?? [];
    // The approval list is positional. A withdrawal in another tab can
    // otherwise assign these settings to a different archive.
    $form['profile_revision'] = [
      '#type' => 'hidden',
      '#default_value' => hash('sha256', serialize($profiles)),
    ];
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
      $uuid = is_string($entry['supplement'] ?? NULL) ? $entry['supplement'] : '';
      $linked = ModelMedia::load($this->repository, $uuid);
      if ($linked && (!$linked->get('name')->access('view', $this->currentUser())
        || !(new InteractionProfile($entry, $this->currentUser()))->supplement($linked))) {
        $linked = NULL;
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
        'summary' => [
          '#theme' => 'item_list',
          '#items' => [
            $this->t('Variants: @names', ['@names' => implode(', ', array_column($data['variants'], 'label'))]),
            $this->t('Editable parts: @names', ['@names' => implode(', ', array_map(static fn(array $part) => $data['files'][$part[0]]['label'], $data['parts']))]),
            $data['morphs'] ? $this->t('Shape controls: @names', ['@names' => implode(', ', array_column($data['morphs'], 'label'))]) : $this->t('The variants have fixed shapes.'),
          ],
        ],
        'supplement' => [
          '#type' => 'entity_autocomplete',
          '#target_type' => 'media',
          '#selection_settings' => ['target_bundles' => ['model_scene']],
          '#title' => $this->t('Additional high-resolution scene'),
          '#description' => $this->t('Select a published scene containing the matching high-resolution parts. Only visitors with access to both scenes can use them.'),
          '#default_value' => $linked,
          '#access' => !empty($data['detail']),
        ],
        'unlink' => [
          '#type' => 'checkbox',
          '#title' => $this->t('Remove the link to the unavailable scene'),
          '#description' => $this->t('The linked scene is unavailable or no longer matches this inventory. Leave this unchecked to keep the link, or choose another scene above to replace it.'),
          '#access' => !empty($data['detail']) && $uuid !== '' && !$linked,
        ],
        'generation' => [
          '#type' => 'checkbox',
          '#title' => $this->t('Offer surface generation and STL export'),
          '#default_value' => $generation && ($entry['generation'] ?? FALSE) === TRUE,
          '#disabled' => !$generation,
          '#description' => $generation ? $this->t('The service must also be configured and enabled. Only visitors with permission can use it.') : $this->t('Enable 3D Model Generation and configure an approved service to make this available.'),
        ],
        'remove' => [
          '#type' => 'checkbox',
          '#title' => $this->t('Withdraw this approval'),
          '#description' => $this->t('Existing scenes keep their geometry. The profile controls disappear. The ZIP no longer qualifies for the reviewed archive import.'),
        ],
      ];
    }
    $form['inventory'] = [
      '#type' => 'file',
      '#title' => $this->t('Reviewed inventory (JSON)'),
      '#description' => $this->t('Choose the version 2 JSON file supplied separately from the ZIP. It lists each file, its checksum and the controls for this model. The file must be at most 128 KiB. Scripts and service URLs are not allowed.'),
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
    $stored = $this->config('models_3d_interactions.settings')->get('profiles') ?? [];
    $revision = $form_state->getValue('profile_revision');
    if ((!$form_state->isProgrammed() || $revision !== NULL) && $revision !== hash('sha256', serialize($stored))) {
      $form_state->setErrorByName('profiles', $this->t('The profile list changed. Reload the page and review the latest approvals before saving.'));
      return;
    }
    foreach (is_array($stored) ? $stored : [] as $index => $entry) {
      $values = $form_state->getValue(['profiles', $index], []);
      if (!empty($values['remove'])) {
        continue;
      }
      if (!isset($form['profiles'][$index]['generation'])) {
        $form_state->setErrorByName('profiles', $this->t('Remove the invalid profile before saving.'));
        return;
      }
      if ($form['profiles'][$index]['supplement']['#access'] && array_key_exists('supplement', $values)) {
        if ($id = $values['supplement']) {
          $media = $this->entities->getStorage('media')->load($id);
          if (!(new InteractionProfile($entry, $this->currentUser()))->supplement($media)) {
            $form_state->setError($form['profiles'][$index]['supplement'], $this->t('Choose a published scene with all the matching high-resolution parts.'));
            return;
          }
          $entry['supplement'] = $media->uuid();
        }
        elseif (!$form['profiles'][$index]['unlink']['#access'] || !empty($values['unlink'])) {
          $entry['supplement'] = '';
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
      // Keep an empty set of captions as an object. Preserve Unicode so the
      // saved inventory has the same size constraints as the uploaded file.
      $data['text'] = (object) $data['text'];
      $inventory = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
      if (strlen($inventory) > 131072) {
        $form_state->setErrorByName('inventory', $this->t('Shorten the inventory to 128 KiB after formatting.'));
        return;
      }
      $profiles[] = [
        'inventory' => $inventory,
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
    $this->config('models_3d_interactions.settings')->set('profiles', $form_state->get('approved_profiles'))->save();
    parent::submitForm($form, $form_state);
  }

}
