<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d\Functional;

use Drupal\Tests\BrowserTestBase;

/**
 * Verifies the administrator workflow without optional modules.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class ViewerSettingsTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['models_3d', 'block'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests access, discovery, persistence and deployment overrides.
   */
  public function testSettings(): void {
    $this->drupalPlaceBlock('system_main_block');
    $path = 'admin/config/media/models-3d';
    $this->drupalGet($path);
    $assert = $this->assertSession();
    $assert->statusCodeEquals(403);
    $this->drupalLogin($this->drupalCreateUser(['administer 3d model settings', 'access administration pages']));
    $this->drupalGet('admin/config/media');
    $assert->linkByHrefExists('/' . $path);
    $this->drupalGet($path);
    $assert->statusCodeEquals(200);
    $assert->checkboxChecked('edit-loading-request');
    $assert->pageTextContains('Google model-viewer');
    $this->submitForm(['loading' => 'immediate'], 'Save configuration');
    $assert->checkboxChecked('edit-loading-immediate');
    $this->assertSame('immediate', $this->config('models_3d.settings')->get('loading'));
    $settings['config']['models_3d.settings']['loading'] = (object) [
      'value' => 'request',
      'required' => TRUE,
    ];
    $this->writeSettings($settings);
    $this->drupalGet($path);
    $assert->checkboxChecked('edit-loading-request');
    $assert->elementExists('css', '#edit-loading-request[disabled]');
    $this->submitForm([], 'Save configuration');
    $this->assertSame('immediate', $this->config('models_3d.settings')->get('loading'));
  }

}
