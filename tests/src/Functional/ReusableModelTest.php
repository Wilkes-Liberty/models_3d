<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d\Functional;

use Drupal\Core\Config\PreExistingConfigException;
use Drupal\Core\Entity\EntityReferenceSelection\SelectionInterface;
use Drupal\Core\Form\FormState;
use Drupal\media\Entity\MediaType;
use Drupal\media_library\Form\FileUploadForm;
use Drupal\media_library\MediaLibraryState;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\models_3d\Traits\ModelFixturesTrait;

/**
 * Checks that editors can manage a single model across placements.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class ReusableModelTest extends BrowserTestBase {

  use MediaTypeCreationTrait;
  use ModelFixturesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['models_3d', 'block', 'media_library'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Uploads once, reuses twice, updates, withdraws and retains the Media.
   */
  public function testReuse(): void {
    $this->assertNull(MediaType::load('model'));
    $this->container->get('module_installer')->install(['models_3d_library']);
    $this->rebuildContainer();
    $this->resetAll();
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalPlaceBlock('system_messages_block');
    $this->drupalLogin($this->drupalCreateUser(['create model media', 'view media', 'access content']));
    $this->drupalGet('media/add/model');
    $this->assertSession()->statusCodeEquals(200);
    $page = $this->getSession()->getPage();
    $directory = $this->container->get('file_system')->realpath('public://');
    $path = $directory . '/sample.obj';
    file_put_contents($path, self::triangleObj());
    $page->attachFileToField('files[field_model_file_0]', $path);
    $page->pressButton('Upload');
    $page->fillField('name[0][value]', 'Roof section');
    $page->fillField('Text alternative', 'A flat triangle with a right angle.');
    $page->pressButton('Save');
    $storage = $this->container->get('entity_type.manager')->getStorage('media');
    $items = $storage->loadByProperties(['bundle' => 'model']);
    $this->assertCount(1, $items);
    $model = reset($items);
    $this->assertTrue($model->isPublished());
    $selection = $this->container->get('plugin.manager.entity_reference_selection')
      ->getInstance(['target_type' => 'media', 'handler' => 'models_3d:media']);
    $this->assertInstanceOf(SelectionInterface::class, $selection);
    $this->assertArrayHasKey($model->id(), $selection->getReferenceableEntities('Roof')['model']);
    foreach (['', 'The sloped edge faces north.'] as $alternative) {
      $this->drupalPlaceBlock('models_3d_viewer', [
        'media_uuid' => $model->uuid(),
        'alternative' => $alternative,
      ]);
    }
    $this->drupalGet('user');
    $this->assertSession()->elementsCount('css', '.models-3d', 2);
    $this->assertSession()->pageTextContains('A flat triangle with a right angle.');
    $this->assertSession()->pageTextContains('The sloped edge faces north.');
    $revision = $model->getRevisionId();
    $model->get('field_model_file')->first()->set('description', 'The two short edges are equal.');
    $model->setNewRevision();
    $model->save();
    $this->assertNotEquals($revision, $model->getRevisionId());
    $this->drupalGet('user');
    $this->assertSession()->pageTextContains('The two short edges are equal.');
    $this->assertSession()->pageTextContains('The sloped edge faces north.');
    $model->setUnpublished()->save();
    $this->drupalGet('user');
    $this->assertSession()->elementNotExists('css', '.models-3d');
    $this->assertSame([], $selection->getReferenceableEntities('Roof'));
    $this->container->get('module_installer')->uninstall(['models_3d_library']);
    $this->assertNotNull(MediaType::load('model'));
    $this->assertSame($model->uuid(), $storage->loadUnchanged($model->id())->uuid());
  }

  /**
   * Keeps a site's own model type and source field when setup conflicts.
   */
  public function testExistingModelType(): void {
    $type = $this->createMediaType('file', ['id' => 'model']);
    $before = $type->toArray();
    $this->expectException(PreExistingConfigException::class);
    try {
      $this->container->get('module_installer')->install(['models_3d_library']);
    }
    finally {
      $this->assertSame($before, MediaType::load('model')->toArray());
      $this->assertFalse($this->container->get('module_handler')->moduleExists('models_3d_library'));
    }
  }

  /**
   * Checks the picker, which uploads files outside the normal field widget.
   */
  public function testLibraryUpload(): void {
    $this->container->get('module_installer')->install(['models_3d_library']);
    $this->rebuildContainer();
    $this->container->get('module_handler')->loadAll();
    $state = new FormState();
    $state->set('media_library_state', MediaLibraryState::create('media_library.opener.field_widget', ['model'], 'model', 1));
    $form = $this->container->get('form_builder')->buildForm(FileUploadForm::class, $state);
    $this->assertArrayHasKey('ModelMesh', $form['container']['upload']['#upload_validators']);
    $this->createMediaType('file', ['id' => 'document']);
    $state = new FormState();
    $state->set('media_library_state', MediaLibraryState::create('media_library.opener.field_widget', ['document'], 'document', 1));
    $form = $this->container->get('form_builder')->buildForm(FileUploadForm::class, $state);
    $this->assertArrayNotHasKey('ModelMesh', $form['container']['upload']['#upload_validators']);
  }

}
