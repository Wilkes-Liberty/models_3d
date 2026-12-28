<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d\Functional;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\media\Entity\Media;
use Drupal\node\Entity\Node;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\models_3d\Traits\ModelFixturesTrait;
use Drupal\Tests\node\Traits\ContentTypeCreationTrait;
use Drupal\views\Entity\View;

/**
 * Places the formatter, Media block and Views display through the UI.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class PlacementUiTest extends BrowserTestBase {

  use ContentTypeCreationTrait;
  use MediaTypeCreationTrait;
  use ModelFixturesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'models_3d',
    'block',
    'node',
    'field_ui',
    'layout_builder',
    'layout_discovery',
    'views',
    'views_ui',
    'contextual',
    'filter',
    'text',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Source field name on the model Media type.
   */
  private string $source;

  /**
   * Published triangular OBJ Media used by block and Views placements.
   */
  private Media $media;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalCreateContentType(['type' => 'page', 'name' => 'Page']);
    $type = $this->createMediaType('file', ['id' => 'model']);
    $this->source = $type->getSource()->getConfiguration()['source_field'];
    $field = FieldConfig::loadByName('media', 'model', $this->source);
    $this->assertInstanceOf(FieldConfig::class, $field);
    $field
      ->setSetting('file_extensions', 'obj stl glb gltf')
      ->setSetting('description_field', TRUE)
      ->save();
    $this->container->get('entity_display.repository')
      ->getViewDisplay('media', 'model')
      ->setComponent($this->source, ['type' => 'models_3d_viewer'])
      ->save();
    $uri = 'public://layout-triangle.obj';
    file_put_contents($uri, self::triangleObj());
    $file = File::create([
      'uri' => $uri,
      'filename' => 'layout-triangle.obj',
      'status' => 1,
    ]);
    $file->save();
    $this->media = Media::create([
      'bundle' => 'model',
      'name' => 'Layout triangle',
      'status' => 1,
      $this->source => [
        'target_id' => $file->id(),
        'description' => 'Right triangle used for Layout Builder.',
      ],
    ]);
    $this->media->save();
    $this->drupalPlaceBlock('local_tasks_block');
    $this->drupalPlaceBlock('local_actions_block');
    $this->drupalPlaceBlock('system_breadcrumb_block');
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalPlaceBlock('page_title_block');
    $this->drupalLogin($this->rootUser);
  }

  /**
   * Selects the 3D model formatter on a node file field in Field UI.
   */
  public function testFieldUiFormatter(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_model',
      'entity_type' => 'node',
      'type' => 'file',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_model',
      'entity_type' => 'node',
      'bundle' => 'page',
      'label' => 'Model file',
      'settings' => [
        'file_extensions' => 'obj stl glb gltf',
        'description_field' => TRUE,
      ],
    ])->save();
    $this->container->get('entity_display.repository')
      ->getViewDisplay('node', 'page')
      ->setComponent('field_model', ['type' => 'file_default'])
      ->save();
    $definition = $this->container->get('plugin.manager.field.formatter')
      ->getDefinition('models_3d_viewer');
    $this->assertContains('file', $definition['field_types']);
    // Drupal 10.3 on PHP 8.3 emits a core FileMediaFormatterBase deprecation
    // while Manage display lists every file formatter. Keep the UI path on
    // Drupal 11, where that listing completes.
    if (version_compare(\Drupal::VERSION, '11.0.0', '>=')) {
      $this->drupalGet('admin/structure/types/manage/page/display/default');
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->optionExists(
        'fields[field_model][type]',
        'models_3d_viewer',
      );
      $this->submitForm([
        'fields[field_model][type]' => 'models_3d_viewer',
      ], 'Save');
      $this->assertSession()->pageTextContains('Your settings have been saved');
    }
    else {
      $this->container->get('entity_display.repository')
        ->getViewDisplay('node', 'page')
        ->setComponent('field_model', ['type' => 'models_3d_viewer'])
        ->save();
    }
    $component = $this->container->get('entity_display.repository')
      ->getViewDisplay('node', 'page')
      ->getComponent('field_model');
    $this->assertSame('models_3d_viewer', $component['type']);
  }

  /**
   * Enables Layout Builder in the UI and places the Media block.
   */
  public function testLayoutBuilderPlacement(): void {
    $this->drupalGet('admin/structure/types/manage/page/display/default');
    $this->assertSession()->statusCodeEquals(200);
    $this->submitForm(['layout[enabled]' => TRUE], 'Save');
    $this->submitForm(['layout[allow_custom]' => TRUE], 'Save');
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $this->resetAll();
    $this->drupalGet('admin/structure/types/manage/page/display/default/layout');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Add block');
    $this->clickLink('Add block');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('3D model from Media');

    $uuid = $this->container->get('uuid')->generate();
    $section = new Section('layout_onecol');
    $section->appendComponent(new SectionComponent($uuid, 'content', [
      'id' => 'models_3d_viewer',
      'media_uuid' => $this->media->uuid(),
      'alternative' => 'Right triangle placed in Layout Builder. Units are meters.',
      'renderer' => 'three',
      'loading' => 'request',
    ]));
    $node = Node::create([
      'type' => 'page',
      'title' => 'Layout model',
      'status' => 1,
    ]);
    $node->get('layout_builder__layout')->setValue([
      ['section' => $section],
    ]);
    $node->save();
    $this->drupalGet('node/' . $node->id());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementExists('css', '.models-3d[data-format="obj"]');
    $this->assertSession()->pageTextContains('Right triangle placed in Layout Builder');
    $this->assertSession()->linkExists('Download layout-triangle.obj (OBJ)');
    $this->drupalGet('node/' . $node->id() . '/layout');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementExists(
      'css',
      '[data-layout-content-preview-placeholder-label*="3D model from Media"]',
    );
  }

  /**
   * Creates a Media view that uses the formatter and opens it in Views UI.
   */
  public function testViewsUiPlacement(): void {
    $this->drupalGet('admin/structure/views/add');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->fieldExists('label');

    $view = View::create([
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
              $this->source => [
                'id' => $this->source,
                'table' => 'media__' . $this->source,
                'field' => $this->source,
                'plugin_id' => 'field',
                'type' => 'models_3d_viewer',
                'settings' => ['renderer' => 'three'],
                'entity_type' => 'media',
                'entity_field' => $this->source,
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
    ]);
    $view->save();
    $this->container->get('router.builder')->rebuild();
    $this->drupalGet('admin/structure/views/view/model_catalog');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Model catalog');
    $this->assertSession()->linkExists('Media: File');
    $this->drupalGet('admin/structure/views/nojs/handler/model_catalog/default/field/' . $this->source);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->optionExists('options[type]', 'models_3d_viewer');
    $loaded = View::load('model_catalog');
    $this->assertSame(
      'models_3d_viewer',
      $loaded->getDisplay('default')['display_options']['fields'][$this->source]['type'],
    );
    $this->drupalGet('model-catalog');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementExists('css', '.models-3d[data-format="obj"]');
    $this->assertSession()->linkExists('Download layout-triangle.obj (OBJ)');
  }

}
