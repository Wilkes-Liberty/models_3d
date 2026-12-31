<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d_scene\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\models_3d_scene\Delivery;
use Drupal\models_3d_scene\Packages;
use Drupal\models_3d_scene\StreamWrapper\SceneStream;
use Drupal\user\Entity\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Exercises real local storage with a synthetic archive and scanner.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\Group('models_3d')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class SceneStorageTest extends KernelTestBase {

  private const OBJ = "v 0 0 0\nv 1 0 0\nv 0 1 0\nf 1 2 3\n";

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'file', 'image', 'filter', 'media',
    'models_3d', 'models_3d_scene',
  ];

  /**
   * Local directory outside the virtual Drupal filesystem.
   */
  private string $storage;

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    $this->storage = realpath(sys_get_temp_dir()) . '/scenes-' . bin2hex(random_bytes(12));
    mkdir($this->storage, 0700);
    mkdir($this->storage . '/private', 0700);
    mkdir($this->storage . '/dedicated', 0700);
    $this->setSetting('file_private_path', $this->storage . '/private');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'user', 'field', 'file', 'media', 'models_3d_scene']);
    $this->container->get('router.builder')->rebuild();
    $user = User::create(['uid' => 1, 'name' => 'Editor', 'status' => 1]);
    $user->save();
    $this->container->get('current_user')->setAccount($user);
    $zip = new \ZipArchive();
    $this->assertTrue($zip->open($this->storage . '/input.zip', \ZipArchive::CREATE | \ZipArchive::EXCL));
    $this->assertTrue($zip->addFromString('shape.obj', self::OBJ));
    $this->assertTrue($zip->close());
    $this->container->set('upload_guard.policy', new class() {

      /**
       * Number of verified snapshots.
       */
      public int $calls = 0;

      /**
       * Reject the next inspection when requested.
       */
      public bool $reject = FALSE;

      /**
       * Accept only readable snapshots during these tests.
       */
      public function inspect(FileInterface $file): ?string {
        $this->calls++;
        return !$this->reject && is_file($file->getFileUri()) ? NULL : 'Rejected';
      }

    });
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (isset($this->storage)) {
      $this->container->get('file_system')->deleteRecursive($this->storage);
    }
    parent::tearDown();
  }

  /**
   * Only an installed provider can add tools to an eligible scene.
   */
  public function testOptionalInteractions(): void {
    $media = Media::create(['bundle' => 'model_scene', 'name' => 'Sculpture', 'status' => 1]);
    $record = Packages::preview($this->storage . '/input.zip', [], $media);
    $this->assertSame('standard', $record['manifest']['profile']);
    $media->set('mid', 1);
    $record['manifest']['profile'] = 'interactions';
    $library = 'models_3d_interactions/tools';
    $fallback = Delivery::viewer($media, $record)['scene'];
    $this->assertNotContains($library, $fallback['#attached']['library']);
    $options = json_decode($fallback['#attributes']['data-scene'], TRUE);
    $this->assertSame('standard', $options['manifest']['profile']);
    $this->enableModules(['models_3d_interactions']);
    $this->assertFalse($this->container->get('module_handler')->moduleExists('models_3d_anatomy'));
    $scene = Delivery::viewer($media, $record)['scene'];
    $this->assertContains($library, $scene['#attached']['library']);
    $active = json_decode($scene['#attributes']['data-scene'], TRUE);
    $this->assertSame('interactions', $active['manifest']['profile']);
    $this->assertSame($options['urls'], $active['urls']);
    $record['manifest']['profile'] = 'standard';
    $standard = Delivery::viewer($media, $record)['scene'];
    $this->assertNotContains($library, $standard['#attached']['library']);
    $preview = Delivery::viewer($media, $record, str_repeat('a', 48))['scene'];
    $this->assertContains($library, $preview['#attached']['library']);
  }

  /**
   * The mount applies to new files and preserves the old access path.
   */
  public function testStorage(): void {
    $media = Media::create(['bundle' => 'model_scene', 'name' => 'Shape', 'status' => 1]);
    $legacy = Packages::preview($this->storage . '/input.zip', [], $media);
    $old = File::load($legacy['fid']);
    $this->assertStringStartsWith(Packages::DIRECTORY . '/', $old->getFileUri());
    $this->assertSame(-1, models_3d_scene_file_download($old->getFileUri()));
    $this->assertNull(models_3d_scene_file_download('private://ordinary.zip'));
    $this->setSetting('models_3d_scene_path', $this->storage . '/dedicated');
    $this->assertSame(Packages::local($old), Packages::verify($legacy));
    $this->assertArrayNotHasKey('models_3d_scene_path', models_3d_scene_runtime_requirements());
    $wrappers = $this->container->get('stream_wrapper_manager');
    $this->assertArrayNotHasKey('models3d', $wrappers->getWrappers(StreamWrapperInterface::VISIBLE));
    $this->assertSame(SceneStream::class, $wrappers->getClass('models3d'));
    $record = Packages::preview($this->storage . '/input.zip', [], $media);
    $temp = File::load($record['fid']);
    $this->assertStringStartsWith(SceneStream::PREFIX, $temp->getFileUri());
    $this->assertTrue($temp->isTemporary());
    $temp_path = Packages::verify($record);
    $this->assertSame($this->storage . '/dedicated', dirname($temp_path));
    $this->assertSame(file_get_contents($this->storage . '/input.zip'), file_get_contents($temp->getFileUri()));
    $this->assertStringEndsWith('/system/files/models-3d-scenes/unavailable', $temp->createFileUrl());
    $this->assertStringEndsWith('/system/files/models-3d-scenes/unavailable', $this->container->get('file_url_generator')->generate($temp->getFileUri())->toString());
    $this->assertSame(-1, models_3d_scene_file_download('private://models-3d-scenes/unavailable'));
    $this->assertSame(-1, models_3d_scene_file_download($temp->getFileUri()));
    $file = Packages::commit($media, $record, $record['manifest'], 'One triangle.');
    $this->assertSame(6, $this->container->get('upload_guard.policy')->calls);
    $path = Packages::local($file);
    $this->assertNotSame($temp_path, $path);
    $media->set(Packages::FIELD, ['target_id' => $file->id(), 'description' => 'One triangle.']);
    $this->assertCount(0, $media->validate());
    $media->save();
    $saved = Packages::record($media);
    $this->assertTrue(File::load($file->id())->isPermanent());
    $this->assertSame($path, Packages::verify($saved));
    $delivery = Delivery::create($this->container);
    $response = $delivery->published($media, Delivery::version($saved), '0');
    $this->assertSame(self::OBJ, $response->getContent());
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    $switcher = $this->container->get('account_switcher');
    $switcher->switchTo(new AnonymousUserSession());
    try {
      $delivery->published($media, Delivery::version($saved), '0');
      $this->fail('An unauthorized visitor retrieved the shape.');
    }
    catch (NotFoundHttpException) {
      $this->assertFalse($media->access('view'));
    }
    finally {
      $switcher->switchBack();
    }
    $media->setUnpublished()->save();
    try {
      $delivery->published($media, Delivery::version($saved), '0');
      $this->fail('The unpublished assembly was delivered.');
    }
    catch (NotFoundHttpException) {
      $this->assertSame(-1, models_3d_scene_file_download($file->getFileUri()));
    }
    $media->delete();
    $this->assertSame([], $this->container->get('file.usage')->listUsage($file));
    $validator = $this->container->get('models_3d_scene.uninstall_validator');
    $this->assertNotEmpty($validator->validate('models_3d_scene'));
    $temp->delete();
    $file->delete();
    $this->assertSame([], $validator->validate('models_3d_scene'));
    $this->assertFileDoesNotExist($temp_path);
    $this->assertFileDoesNotExist($path);
    $this->assertNull($this->container->get('keyvalue')->get('models_3d_scene')->get($file->uuid()));
    $this->assertFileExists(Packages::local($old));
  }

  /**
   * Invalid settings never fall back to ordinary private files.
   */
  public function testInvalidSettings(): void {
    $media = Media::create(['bundle' => 'model_scene']);
    $bad = [
      NULL, '', FALSE, [], '.', '/', DRUPAL_ROOT, DRUPAL_ROOT . '/core',
      $this->storage . '/private', $this->storage . '/missing',
      $this->storage . '/input.zip', $this->storage . '/private/../dedicated',
    ];
    foreach ($bad as $path) {
      $this->setSetting('models_3d_scene_path', $path);
      $this->assertNull(SceneStream::directory());
      $this->assertArrayHasKey('models_3d_scene_path', models_3d_scene_runtime_requirements());
      try {
        Packages::preview($this->storage . '/input.zip', [], $media);
        $this->fail('The invalid directory was accepted.');
      }
      catch (\RuntimeException $error) {
        $this->assertStringContainsString('dedicated 3D scene storage', $error->getMessage());
      }
    }
    $this->assertDirectoryDoesNotExist($this->storage . '/private/models-3d-scenes');
    $this->assertSame(0, $this->container->get('upload_guard.policy')->calls);
  }

  /**
   * The wrapper accepts only immutable package names and scanner approvals.
   */
  public function testBoundary(): void {
    $this->setSetting('file_private_path', 'remote://private');
    $this->setSetting('models_3d_scene_path', $this->storage . '/dedicated');
    $media = Media::create(['bundle' => 'model_scene']);
    $record = Packages::preview($this->storage . '/input.zip', [], $media);
    $file = File::load($record['fid']);
    $path = Packages::local($file);
    $fs = $this->container->get('file_system');
    foreach (['input.zip', '../input.zip', './' . basename($path), basename($path) . '/other'] as $target) {
      $this->assertFalse($fs->realpath(SceneStream::PREFIX . $target));
    }
    $this->assertTrue(unlink($path));
    $this->assertTrue(symlink($this->storage . '/input.zip', $path));
    $this->assertFalse($fs->realpath($file->getFileUri()));
    $this->assertTrue(unlink($path));
    $this->container->get('upload_guard.policy')->reject = TRUE;
    try {
      Packages::preview($this->storage . '/input.zip', [], $media);
      $this->fail('The scanner rejected the file.');
    }
    catch (\RuntimeException $error) {
      $this->assertStringContainsString('did not pass inspection', $error->getMessage());
    }
    $this->assertSame(['.', '..'], scandir($this->storage . '/dedicated'));
  }

}
