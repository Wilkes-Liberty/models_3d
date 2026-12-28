<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d\Functional;

use Drupal\Core\Config\FileStorage;
use Drupal\Core\Config\StorageInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ConfigTestTrait;

/**
 * Exports configuration twice, imports it, then uninstalls the module.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class SiteLifecycleTest extends BrowserTestBase {

  use ConfigTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'models_3d',
    'block',
    'config',
    'node',
    'filter',
    'text',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Writes the active configuration to a directory and returns its storage.
   */
  private function snapshot(string $name): StorageInterface {
    $directory = $this->publicFilesDirectory . '/' . $name;
    mkdir($directory, 0777, TRUE);
    $target = new FileStorage($directory);
    self::replaceStorageContents($this->container->get('config.storage'), $target);
    return $target;
  }

  /**
   * Copies a snapshot into the site's configuration synchronization directory.
   */
  private function copyToSync(StorageInterface $snapshot): void {
    $this->copyConfig($snapshot, $this->container->get('config.storage.sync'));
  }

  /**
   * Completes a configuration import from the synchronization directory.
   */
  private function importAll(): void {
    $this->drupalGet('admin/config/development/configuration');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->buttonExists('Import all');
    $this->assertSession()->pageTextContains('system.site');
    // Each submission uses the active site's own container and importer.
    $this->submitForm([], 'Import all');
    $this->assertSession()->pageTextContains('The configuration was imported successfully.');
    $this->rebuildContainer();
  }

  /**
   * Verifies a double export/import, uninstall and reinstall.
   */
  public function testExportImportUninstall(): void {
    $this->drupalLogin($this->rootUser);
    $original_name = $this->config('system.site')->get('name');
    $first = $this->snapshot('export-one');
    $this->config('system.site')->set('name', 'Changed once')->save();
    $this->assertSame('Changed once', $this->config('system.site')->get('name'));
    $this->copyToSync($first);
    $this->importAll();
    $this->assertSame($original_name, $this->config('system.site')->get('name'));

    $this->config('system.site')->set('name', 'Changed twice')->save();
    $this->assertSame('Changed twice', $this->config('system.site')->get('name'));
    $this->copyToSync($first);
    $this->importAll();
    $this->assertSame($original_name, $this->config('system.site')->get('name'));

    $second = $this->snapshot('export-two');
    $this->assertSame($first->listAll(), $second->listAll());
    foreach ($first->listAll() as $name) {
      $this->assertSame($first->read($name), $second->read($name), $name);
    }

    $this->drupalGet('admin/modules/uninstall');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->fieldExists('uninstall[models_3d]');
    $this->submitForm(['uninstall[models_3d]' => TRUE], 'Uninstall');
    $this->submitForm([], 'Uninstall');
    $this->rebuildContainer();
    $this->assertFalse($this->container->get('module_handler')->moduleExists('models_3d'));
    $this->assertTrue($this->container->get('module_installer')->install(['models_3d']));
    $this->assertTrue($this->container->get('module_handler')->moduleExists('models_3d'));
  }

}
