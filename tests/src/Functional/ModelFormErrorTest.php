<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d\Functional;

use Drupal\Component\Utility\Html;
use Drupal\field\Entity\FieldConfig;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\models_3d\Traits\ModelFixturesTrait;

/**
 * Checks that refused model uploads name the source field.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class ModelFormErrorTest extends BrowserTestBase {

  use MediaTypeCreationTrait;
  use ModelFixturesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'models_3d',
    'block',
    'inline_form_errors',
    'file',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'starterkit_theme';

  /**
   * Source field machine name on the model Media type.
   */
  private string $source;

  /**
   * Source field label shown to editors.
   */
  private string $label;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $type = $this->createMediaType('file', ['id' => 'model']);
    $this->source = $type->getSource()->getConfiguration()['source_field'];
    $field = FieldConfig::loadByName('media', 'model', $this->source);
    $this->assertInstanceOf(FieldConfig::class, $field);
    $this->label = (string) $field->label();
    $field
      ->setSetting('file_extensions', 'obj stl glb gltf')
      ->setSetting('description_field', TRUE)
      ->save();
    $this->container->get('entity_display.repository')
      ->getFormDisplay('media', 'model')
      ->setComponent($this->source, ['type' => 'models_3d_upload'])
      ->save();
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalPlaceBlock('system_messages_block');
    $this->drupalLogin($this->drupalCreateUser(['create model media']));
  }

  /**
   * Shows a visible title and description on the 3D model upload widget.
   */
  public function testUploadWidgetHelp(): void {
    $this->drupalGet('media/add/model');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains($this->label);
    $this->assertSession()->pageTextContains('Upload a complete STL, a triangular OBJ, or a self-contained GLB or glTF 2.0 model.');
    $this->assertSession()->elementExists('css', 'input[name="files[' . $this->source . '_0]"]');
  }

  /**
   * Names the source field when the Media add form is submitted empty.
   */
  public function testEmptySubmitNamesTheSourceField(): void {
    $this->drupalGet('media/add/model');
    $this->getSession()->getPage()->pressButton('Save');
    $this->assertSession()->pageTextContains($this->label);
    $this->assertSession()->pageTextContains($this->label . ' field is required.');
    $this->assertSession()->pageTextNotContains('This value should not be null');
    $this->assertSession()->elementExists('css', '.messages--error a[href*="' . Html::getClass($this->source) . '"]');
  }

  /**
   * Names the source field when Save refuses an incomplete model.
   */
  public function testInvalidModelNamesTheSourceField(): void {
    $directory = $this->container->get('file_system')->realpath('public://');
    $invalid = $directory . '/form-error-invalid.obj';
    file_put_contents($invalid, "f 1 2 3\n");
    $this->drupalGet('media/add/model');
    $this->getSession()->getPage()->fillField('name[0][value]', 'Broken mesh');
    $this->getSession()->getPage()->attachFileToField('files[' . $this->source . '_0]', $invalid);
    $this->getSession()->getPage()->pressButton('Save');
    $this->assertSession()->pageTextContains($this->label);
    $this->assertSession()->pageTextContains('A face refers to a missing vertex');
    $this->assertSession()->pageTextNotContains('This value should not be null');
    $this->assertSession()->pageTextNotContains('Broken mesh has been created');
    $this->assertSession()->elementExists('css', '.messages--error a[href*="' . Html::getClass($this->source) . '"]');
    $this->assertSame("f 1 2 3\n", file_get_contents($invalid));
  }

}
