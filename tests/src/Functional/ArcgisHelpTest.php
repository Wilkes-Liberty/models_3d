<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d\Functional;

use Drupal\Tests\BrowserTestBase;

/**
 * Serves Help for the optional ArcGIS submodule.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class ArcgisHelpTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['models_3d', 'block', 'help'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Serves /admin/help/models_3d_arcgis when the submodule is enabled.
   */
  public function testModuleHelpPage(): void {
    if (!$this->container->get('extension.list.module')->exists('arcgis')) {
      $this->markTestSkipped('ArcGIS is optional and is not available on this site.');
    }
    $this->container->get('module_installer')->install(['models_3d_arcgis']);
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalLogin($this->drupalCreateUser(['access help pages']));
    $this->drupalGet('admin/help/models_3d_arcgis');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('places a published GLB or glTF model in an administrator-approved ArcGIS web scene');
    $this->assertSession()->pageTextContains('Maps');
    $this->assertSession()->pageTextContains('3D model in an ArcGIS scene');
    $this->assertSession()->pageTextContains('Layout Builder');
    $this->assertSession()->pageTextContains('Configuration');
    $this->assertSession()->linkExists('3D Models');
    $this->assertSession()->elementExists('css', 'a[href*="/admin/help/models_3d"]');
  }

}
