<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d\Functional;

use Drupal\Tests\BrowserTestBase;

/**
 * Verifies private scene authoring without enabling the catalog or a scanner.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class SceneEditorTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['models_3d_scene', 'block'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * A generic Media grant cannot import, and an offline scan cannot publish.
   */
  public function testPermissionAndScanner(): void {
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalPlaceBlock('system_messages_block');
    $grants = ['create model_scene media', 'view media', 'access content'];
    $this->drupalLogin($this->drupalCreateUser($grants));
    $this->drupalGet('media/add/model_scene');
    $this->assertSession()->buttonNotExists('Preview parts');
    $this->drupalLogin($this->drupalCreateUser([...$grants, 'assemble 3d scenes', 'view published 3d scenes']));
    $this->drupalGet('media/add/model_scene');
    $this->assertSession()->buttonExists('Preview parts');
    $this->assertSession()->buttonNotExists('Save');
    $path = $this->container->get('file_system')->realpath('public://') . '/roof.zip';
    $zip = new \ZipArchive();
    $zip->open($path, \ZipArchive::CREATE);
    $zip->addFromString('roof.obj', "v 0 0 0\nv 1 0 0\nv 0 1 0\nf 1 2 3\n");
    $zip->close();
    $page = $this->getSession()->getPage();
    $page->attachFileToField('files[scene_zip]', $path);
    $page->pressButton('Preview parts');
    $this->assertSession()->pageTextContains('Could not preview the parts');
    $this->assertSession()->buttonNotExists('Save');
    $this->assertCount(0, $this->container->get('entity_type.manager')->getStorage('media')->loadMultiple());
    $this->assertFalse($this->container->get('module_handler')->moduleExists('visualizations'));
  }

}
