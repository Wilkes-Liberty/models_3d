<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\models_3d\Traits\ModelFixturesTrait;

/**
 * Submits the same fixtures through a custom managed file form.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class CustomFormTest extends BrowserTestBase {

  use MediaTypeCreationTrait;
  use ModelFixturesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['models_3d', 'models_3d_form_test', 'block'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Refuses an incomplete OBJ, then accepts ASCII STL from the custom form.
   */
  public function testCustomForm(): void {
    $this->createMediaType('file', ['id' => 'model']);
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalPlaceBlock('system_messages_block');
    $this->drupalLogin($this->drupalCreateUser(['create model media']));
    $directory = $this->container->get('file_system')->realpath('public://');
    $invalid = $directory . '/form-invalid.obj';
    file_put_contents($invalid, "f 1 2 3\n");
    $this->drupalGet('models-3d-form-test/upload');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Upload a complete STL, a triangular OBJ, or a self-contained GLB or glTF 2.0 model.');
    $this->getSession()->getPage()->attachFileToField('files[model]', $invalid);
    $this->getSession()->getPage()->pressButton('Save model');
    $this->assertSession()->pageTextContains('A face refers to a missing vertex');
    $this->assertSession()->pageTextNotContains('Model accepted.');
    $this->assertSame("f 1 2 3\n", file_get_contents($invalid));

    $valid = $directory . '/form-valid.stl';
    file_put_contents($valid, self::asciiStl());
    $this->getSession()->getPage()->attachFileToField('files[model]', $valid);
    $this->getSession()->getPage()->pressButton('Save model');
    $this->assertSession()->pageTextContains('Model accepted.');
    $this->assertSame(self::asciiStl(), file_get_contents($valid));
  }

}
