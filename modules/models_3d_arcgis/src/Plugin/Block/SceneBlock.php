<?php

namespace Drupal\models_3d_arcgis\Plugin\Block;

use Drupal\arcgis\ApprovedItem;
use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockManagerInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\models_3d\Plugin\Block\ModelBlock;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Reuses the host module's approved scene, controls and loading policy.
 */
#[Block(
  id: 'models_3d_scene',
  admin_label: new TranslatableMarkup('3D model in an ArcGIS scene'),
  category: new TranslatableMarkup('Maps'),
)]
final class SceneBlock extends ModelBlock {

  /**
   * Only glTF resources can be used as scene symbols.
   */
  protected const FORMATS = ['glb', 'gltf'];

  /**
   * The site-wide ArcGIS policy.
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * Creates the approved ArcGIS item block.
   */
  protected BlockManagerInterface $blocks;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $plugin = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $plugin->configFactory = $container->get('config.factory');
    $plugin->blocks = $container->get('plugin.manager.block');
    return $plugin;
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags(): array {
    return Cache::mergeTags(parent::getCacheTags(), ['config:arcgis.settings']);
  }

  /**
   * Returns only administrator-approved scenes, never maps or arbitrary IDs.
   */
  private function scenes(): array {
    $scenes = [];
    $policy = $this->configFactory->get('arcgis.settings');
    foreach ($policy->get('catalog') ?? [] as $id => $item) {
      // Older releases predate the shared approval lookup.
      if (class_exists(ApprovedItem::class)) {
        $item = ApprovedItem::lookup($policy, (string) $id);
      }
      elseif (!is_array($item) || array_diff_key($item, ['kind' => TRUE, 'name' => TRUE])) {
        continue;
      }
      if (($item['kind'] ?? NULL) === 'scene' && preg_match('/^[a-f0-9]{32}$/D', (string) $id)
        && is_string($item['name'] ?? NULL) && trim($item['name']) !== '') {
        $scenes[$id] = $item['name'] . ' (' . $id . ')';
      }
    }
    natcasesort($scenes);
    return $scenes;
  }

  /**
   * Returns bounds for a WGS84 point and a bottom-anchored model.
   */
  private function coordinates(): array {
    return [
      'longitude' => [
        $this->t('Longitude'),
        -180,
        180,
        $this->t('Enter WGS84 decimal degrees from -180 to 180. Use negative values west of Greenwich.'),
      ],
      'latitude' => [
        $this->t('Latitude'),
        -90,
        90,
        $this->t('Enter WGS84 decimal degrees from -90 to 90. Use negative values south of the equator.'),
      ],
      'elevation' => [
        $this->t('Base above ground (meters)'),
        0,
        100000,
        $this->t('Use zero to rest the bottom of the model on the terrain.'),
      ],
      'height' => [
        $this->t('Model height (meters)'),
        0.001,
        100000,
        $this->t('Enter the real height. The viewer preserves the proportions of the model.'),
      ],
      'heading' => [
        $this->t('Heading (degrees)'),
        0,
        360,
        $this->t('Enter 0 to 360 degrees clockwise from north. Use 0 for north or 90 for east.'),
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function blockForm($form, FormStateInterface $form_state): array {
    $form = parent::blockForm($form, $form_state);
    unset($form['renderer']);
    $form['model']['#description'] = $this->t('Select published Media with a single self-contained GLB or glTF 2.0 file.');
    $form['alternative']['#required'] = TRUE;
    $form['alternative']['#description'] = $this->t('Describe the model, its surroundings and why its location matters.');
    $form['portal_id'] = [
      '#type' => 'select',
      '#title' => $this->t('Approved web scene'),
      '#options' => $this->scenes(),
      '#empty_option' => $this->t('Choose a scene'),
      '#required' => TRUE,
      '#default_value' => $this->configuration['portal_id'] ?? '',
      '#description' => $this->t('Ask an administrator to approve a public scene under Configuration → Media → ArcGIS. Choose a scene that covers the location.'),
    ];
    foreach ($this->coordinates() as $key => [$title, $min, $max, $description]) {
      $form[$key] = [
        '#type' => 'number',
        '#title' => $title,
        '#description' => $description,
        '#min' => $min,
        '#max' => $max,
        '#step' => 'any',
        '#required' => TRUE,
        '#default_value' => $this->configuration[$key] ?? (in_array($key, ['heading', 'elevation'], TRUE) ? 0 : NULL),
      ];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function blockSubmit($form, FormStateInterface $form_state): void {
    parent::blockSubmit($form, $form_state);
    $this->configuration['portal_id'] = $form_state->getValue('portal_id');
    foreach (array_keys($this->coordinates()) as $key) {
      $this->configuration[$key] = (float) $form_state->getValue($key);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    $build = parent::build();
    if (!isset($build['model'][0]['download'])) {
      return $build;
    }
    // Retain field access metadata and the download without a second viewer.
    $item = &$build['model'][0];
    $format = $item['#attributes']['data-format'];
    unset($item['#attached'], $item['#attributes'], $item['engine'], $item['instructions']);
    $id = $this->configuration['portal_id'] ?? '';
    if (!isset($this->scenes()[$id])) {
      return $build;
    }
    $placement = [];
    foreach ($this->coordinates() as $key => [, $min, $max]) {
      $value = $this->configuration[$key] ?? NULL;
      if (!is_numeric($value) || !is_finite((float) $value) || $value < $min || $value > $max) {
        return $build;
      }
      $placement[$key] = (float) $value;
    }
    $scene = $this->blocks->createInstance('arcgis_item', [
      'portal_id' => $id,
      'alternative' => $this->configuration['alternative'],
      'loading' => $this->configuration['loading'] ?? 'request',
    ]);
    $access = $scene->access($this->account, TRUE);
    CacheableMetadata::createFromRenderArray($build)->addCacheableDependency($access)->applyTo($build);
    if (!$access->isAllowed()) {
      return $build;
    }
    $build['scene'] = $scene->build();
    unset($item['description']);
    $build['location'] = [
      '#plain_text' => $this->t('Latitude @latitude, longitude @longitude. Height @height m, base @elevation m above ground, heading @heading°.', [
        '@latitude' => $placement['latitude'],
        '@longitude' => $placement['longitude'],
        '@height' => $placement['height'],
        '@elevation' => $placement['elevation'],
        '@heading' => $placement['heading'],
      ]),
    ];
    if (isset($build['scene']['#attributes']['data-arcgis-id'])) {
      $build['#type'] = 'container';
      $build['#attributes']['data-model-placement'] = json_encode($placement + ['format' => $format]);
      $build['#attached']['library'][] = 'models_3d_arcgis/scene';
    }
    return $build;
  }

}
