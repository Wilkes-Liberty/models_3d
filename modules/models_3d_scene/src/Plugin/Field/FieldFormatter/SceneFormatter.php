<?php

declare(strict_types=1);

namespace Drupal\models_3d_scene\Plugin\Field\FieldFormatter;

use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\media\MediaInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\models_3d\ModelMedia;
use Drupal\models_3d_scene\Delivery;
use Drupal\models_3d_scene\Packages;

/**
 * Displays the published scene on Media reference fields and embeds.
 */
#[FieldFormatter(
  id: 'models_3d_scene',
  label: new TranslatableMarkup('Interactive 3D scene'),
  field_types: ['file'],
)]
final class SceneFormatter extends FormatterBase {

  /**
   * The current viewer.
   */
  protected AccountInterface $account;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->account = $container->get('current_user');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function view(FieldItemListInterface $items, $langcode = NULL) {
    $result = parent::view($items, $langcode);
    $result['#cache']['max-age'] = 0;
    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $media = $items->getEntity();
    $build = [];
    if ($items->getName() === Packages::FIELD && $media instanceof MediaInterface
      && $media->isDefaultRevision() && ModelMedia::inspect($media, $this->account, ['zip'])['access']->isAllowed()
      && ($record = Packages::record($media))) {
      /** @var \Drupal\Core\Field\FieldItemInterface $item */
      $item = $items->first();
      $build[0]['description'] = ['#plain_text' => $item->get('description')->getValue()];
      $build[0]['viewer'] = Delivery::viewer($media, $record);
    }
    return $build;
  }

}
