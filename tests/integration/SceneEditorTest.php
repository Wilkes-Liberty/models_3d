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
   * Verifies the editor against the installed Upload Guard integration.
   */
  public function testApprovedZipForm(): void {
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalPlaceBlock('system_messages_block');
    $this->drupalLogin($this->drupalCreateUser([
      'create model_scene media', 'view media', 'access content',
      'assemble 3d scenes', 'view published 3d scenes',
    ]));
    $path = $this->container->get('file_system')->realpath('public://') . '/panel.zip';
    $zip = new \ZipArchive();
    $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::EXCL));
    $zip->addFromString('panel.obj', "v 0 0 0\nv 1 0 0\nv 0 1 0\nf 1 2 3\n");
    $this->assertTrue($zip->close());
    $approval = [
      'sha256' => hash_file('sha256', $path),
      'verdict' => 'clean',
      'scanned_at' => time() - 30,
      'expires_at' => time() + 3600,
      'evidence' => 'Test fixture',
      'reviewer' => 'Test reviewer',
    ];
    $settings = [
      'scan_scope' => 'integrations',
      'maximum_bytes' => 1048576,
      'package_policies' => [
        'models_3d_scene' => ['mode' => 'approved', 'approvals' => [$approval]],
      ],
    ];
    $storage = realpath(sys_get_temp_dir()) . '/scene-' . bin2hex(random_bytes(12));
    $this->assertTrue(mkdir($storage, 0700));
    try {
      $this->writeSettings([
        'settings' => [
          'upload_guard' => (object) ['value' => $settings, 'required' => TRUE],
          'models_3d_scene_path' => (object) ['value' => $storage, 'required' => TRUE],
        ],
      ]);
      $this->drupalGet('media/add/model_scene');
      $this->assertSession()->fieldNotExists('scene_models');
      if (!\Drupal::hasService('upload_guard.packages')) {
        $this->assertSession()->pageTextContains('Scene imports are unavailable');
        return;
      }
      $this->assertSession()->pageTextContains('This site accepts only approved ZIPs');
      $page = $this->getSession()->getPage();
      $page->fillField('name[0][value]', 'Panel');
      $page->attachFileToField('files[scene_zip]', $path);
      $page->pressButton('Preview parts');
      $this->assertSession()->pageTextContains('Drupal keeps the entire original ZIP');
      $page->fillField('scene_description', 'A triangular panel.');
      $page->pressButton('Save');
      $this->assertCount(1, $this->container->get('entity_type.manager')->getStorage('media')->loadMultiple());
      $packages = glob($storage . '/*.zip');
      $this->assertNotEmpty($packages);
      foreach ($packages as $package) {
        $this->assertFileEquals($path, $package);
      }
    }
    finally {
      $this->container->get('file_system')->deleteRecursive($storage);
    }
  }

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
