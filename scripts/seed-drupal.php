<?php

/**
 * @file
 * Places a Layout Builder node and a Media view on a prepared Drupal site.
 *
 * Invoked by scripts/prepare-drupal.sh through Drush.
 */

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\layout_builder\Entity\LayoutBuilderEntityViewDisplay;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\views\Entity\View;

$obj = "v 0 0 0\nv 1 0 0\nv 0 1 0\nf 1 2 3\n";

$type = MediaType::load('model');
if (!$type) {
  $type = MediaType::create([
    'id' => 'model',
    'label' => 'Model',
    'source' => 'file',
    'new_revision' => FALSE,
    'status' => TRUE,
  ]);
  $source_field = $type->getSource()->createSourceField($type);
  $configuration = $type->getSource()->getConfiguration();
  $configuration['source_field'] = $source_field->getName();
  $type->getSource()->setConfiguration($configuration);
  $type->save();
  $storage = $source_field->getFieldStorageDefinition();
  if (!$storage instanceof FieldStorageConfig) {
    throw new RuntimeException('The model requires configurable file storage.');
  }
  $storage->save();
  $source_field->save();
  $type->set('source_configuration', [
    'source_field' => $source_field->getName(),
  ]);
  $type->save();
}

$source = $type->getSource()->getConfiguration()['source_field'];
$field = FieldConfig::loadByName('media', 'model', $source);
if (!$field instanceof FieldConfig) {
  throw new RuntimeException('The model requires a configurable source field.');
}
$field->setSetting('file_extensions', 'obj stl glb gltf');
$field->setSetting('description_field', TRUE);
$field->save();
\Drupal::service('entity_display.repository')
  ->getViewDisplay('media', 'model')
  ->setComponent($source, ['type' => 'models_3d_viewer'])
  ->save();
\Drupal::service('entity_display.repository')
  ->getFormDisplay('media', 'model')
  ->setComponent($source, ['type' => 'models_3d_upload'])
  ->save();

$directory = \Drupal::service('file_system')->realpath('public://');
file_put_contents($directory . '/layout-triangle.obj', $obj);
$files = \Drupal::entityTypeManager()->getStorage('file')->loadByProperties([
  'filename' => 'layout-triangle.obj',
]);
$file = $files ? reset($files) : NULL;
if (!$file) {
  $file = File::create([
    'uri' => 'public://layout-triangle.obj',
    'filename' => 'layout-triangle.obj',
    'status' => 1,
  ]);
  $file->save();
}

$media_items = \Drupal::entityTypeManager()->getStorage('media')->loadByProperties([
  'bundle' => 'model',
  'name' => 'Layout triangle',
]);
$media = $media_items ? reset($media_items) : NULL;
if (!$media) {
  $media = Media::create([
    'bundle' => 'model',
    'name' => 'Layout triangle',
    'status' => 1,
    $source => [
      'target_id' => $file->id(),
      'description' => 'Right triangle used for Layout Builder.',
    ],
  ]);
  $media->save();
}

if (!NodeType::load('page')) {
  NodeType::create([
    'type' => 'page',
    'name' => 'Page',
  ])->save();
}

$storage = \Drupal::entityTypeManager()->getStorage('entity_view_display');
$display = $storage->load('node.page.default');
if (!$display) {
  $display = LayoutBuilderEntityViewDisplay::create([
    'targetEntityType' => 'node',
    'bundle' => 'page',
    'mode' => 'default',
    'status' => TRUE,
  ]);
}
$display->enableLayoutBuilder()->setOverridable()->save();

$nodes = \Drupal::entityTypeManager()->getStorage('node')->loadByProperties([
  'title' => 'Layout model',
]);
$node = $nodes ? reset($nodes) : NULL;
if (!$node) {
  $uuid = \Drupal::service('uuid')->generate();
  $section = new Section('layout_onecol');
  $section->appendComponent(new SectionComponent($uuid, 'content', [
    'id' => 'models_3d_viewer',
    'media_uuid' => $media->uuid(),
    'alternative' => 'Right triangle placed in Layout Builder. Units are meters.',
    'renderer' => 'three',
    'loading' => 'request',
  ]));
  $node = Node::create([
    'type' => 'page',
    'title' => 'Layout model',
    'status' => 1,
  ]);
  $node->save();
  $node = Node::load($node->id());
  if ($node->hasField('layout_builder__layout')) {
    $node->get('layout_builder__layout')->setValue([
      ['section' => $section],
    ]);
    $node->save();
  }
}

if (!View::load('model_catalog')) {
  View::create([
    'id' => 'model_catalog',
    'label' => 'Model catalog',
    'module' => 'views',
    'base_table' => 'media_field_data',
    'base_field' => 'mid',
    'display' => [
      'default' => [
        'display_plugin' => 'default',
        'id' => 'default',
        'display_options' => [
          'access' => ['type' => 'perm', 'options' => ['perm' => 'view media']],
          'cache' => ['type' => 'tag'],
          'query' => ['type' => 'views_query'],
          'style' => ['type' => 'default'],
          'row' => ['type' => 'fields'],
          'fields' => [
            $source => [
              'id' => $source,
              'table' => 'media__' . $source,
              'field' => $source,
              'plugin_id' => 'field',
              'type' => 'models_3d_viewer',
              'settings' => ['renderer' => 'three'],
              'entity_type' => 'media',
              'entity_field' => $source,
            ],
          ],
          'filters' => [
            'status' => [
              'id' => 'status',
              'table' => 'media_field_data',
              'field' => 'status',
              'plugin_id' => 'boolean',
              'entity_type' => 'media',
              'entity_field' => 'status',
              'value' => '1',
            ],
          ],
        ],
      ],
      'page_1' => [
        'display_plugin' => 'page',
        'id' => 'page_1',
        'display_options' => [
          'path' => 'model-catalog',
        ],
      ],
    ],
  ])->save();
}

\Drupal::service('router.builder')->rebuild();
print 'Seeded Layout Builder node ' . $node->id() . " and model_catalog view.\n";
