<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d_anatomy\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\MediaInterface;
use Drupal\models_3d_anatomy\Form\AnatomySettings;
use Drupal\models_3d_scene\Delivery;
use Drupal\models_3d_scene\Manifest;
use Drupal\models_3d_scene\Packages;
use Drupal\Tests\models_3d_anatomy\Fixtures\ReviewedInventory;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Tests profile approval, withdrawal and protected scene rendering.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\Group('models_3d')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class AnatomySettingsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'file', 'filter', 'media', 'image',
    'models_3d', 'models_3d_scene', 'models_3d_anatomy',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('media');
    $this->installConfig(['system', 'user', 'models_3d_anatomy']);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Authorization and explicit confirmation are distinct approval steps.
   */
  public function testApproval(): void {
    $route = Url::fromRoute('models_3d_anatomy.settings');
    $this->assertFalse($route->access());
    $account = $this->createMock(AccountInterface::class);
    $account->method('hasPermission')->willReturnCallback(static fn ($name) => $name === 'administer 3d anatomy profiles');
    $this->assertTrue($route->access($account));
    $this->assertSame(['standard'], array_keys(Packages::profiles()));
    $builder = $this->container->get('form_builder');
    $entry = ReviewedInventory::entry(ReviewedInventory::data());
    $path = tempnam(sys_get_temp_dir(), 'inventory');
    $this->assertIsString($path);
    $request = $this->container->get('request_stack')->getCurrentRequest();
    try {
      file_put_contents($path, $entry['inventory']);
      $upload = new UploadedFile($path, 'profile.json', 'application/json', NULL, TRUE);
      $request->files->set('files', ['inventory' => $upload]);
      $state = new FormState();
      $builder->submitForm(AnatomySettings::class, $state);
      $this->assertArrayHasKey('inventory', $state->getErrors());
      $this->assertSame(['standard'], array_keys(Packages::profiles()));
      $state = (new FormState())->setValues(['approve' => TRUE]);
      $builder->submitForm(AnatomySettings::class, $state);
      $this->assertSame([], $state->getErrors());
      $this->assertCount(2, Packages::profiles());
      $form = $builder->getForm(AnatomySettings::class);
      $this->assertTrue($form['profiles'][0]['generation']['#disabled']);
      $state = (new FormState())->setValues(['approve' => TRUE, 'profiles' => [['remove' => FALSE]]]);
      $builder->submitForm(AnatomySettings::class, $state);
      $this->assertArrayHasKey('inventory', $state->getErrors());
      $this->assertCount(2, Packages::profiles());
    }
    finally {
      $request->files->remove('files');
      unlink($path);
    }
    $state = (new FormState())->setValues(['profiles' => [['remove' => TRUE]]]);
    $builder->submitForm(AnatomySettings::class, $state);
    $this->assertSame([], $state->getErrors());
    $this->assertSame(['standard'], array_keys(Packages::profiles()));
  }

  /**
   * A malformed stored profile is inactive and can be removed by the form.
   */
  public function testInvalidConfiguration(): void {
    $invalid = ReviewedInventory::entry(['version' => 99]);
    $this->config('models_3d_anatomy.settings')->set('profiles', [$invalid])->save();
    $this->assertSame(['standard'], array_keys(Packages::profiles()));
    $builder = $this->container->get('form_builder');
    $form = $builder->getForm(AnatomySettings::class);
    $this->assertArrayHasKey('remove', $form['profiles'][0]);
    $state = (new FormState())->setValues(['profiles' => [['remove' => TRUE]]]);
    $builder->submitForm(AnatomySettings::class, $state);
    $this->assertSame([], $state->getErrors());
    $this->assertSame([], $this->config('models_3d_anatomy.settings')->get('profiles'));
  }

  /**
   * A scene uses only local, access-checked parts and can fall back on removal.
   */
  public function testDelivery(): void {
    $data = ReviewedInventory::data();
    $entry = ReviewedInventory::entry($data);
    $entry['generation'] = TRUE;
    // A missing supplement may be imported later with the same UUID.
    $entry['supplement'] = '57cb6cd1-082c-4849-8aa7-3ff2ede96435';
    $this->config('models_3d_anatomy.settings')->set('profiles', [$entry])->save();
    $profiles = Packages::profiles();
    $files = ReviewedInventory::hashes($data);
    $manifest = Manifest::initial($files, $profiles);
    $media = $this->createMock(MediaInterface::class);
    $media->method('id')->willReturn(12);
    $record = [
      'digest' => hash('sha256', 'stored'),
      'manifest' => $manifest,
      'files' => $files,
    ];
    $result = Delivery::viewer($media, $record);
    $interaction = $result['interaction'];
    $options = $interaction['#options'];
    $this->assertSame('models_3d_anatomy', $interaction['#theme']);
    $this->assertSame(0, $interaction['#cache']['max-age']);
    $this->assertContains('media_list', $interaction['#cache']['tags']);
    $this->assertContains('user.permissions', $interaction['#cache']['contexts']);
    $this->assertSame('/models-3d/scene/12/' . $record['digest'] . '/0', $options['paths']['part-1.obj']);
    $this->assertCount(31, $options['paths']);
    $this->assertSame($data['parts'], $options['parts']['low']);
    $this->assertFalse($options['extra']);
    $this->assertNull($options['routes']);
    $this->assertStringNotContainsString($data['archive'], json_encode($options, JSON_THROW_ON_ERROR));
    $this->assertArrayNotHasKey('interaction', Delivery::viewer($media, $record, str_repeat('a', 48)));
    $build = $profiles[$manifest['profile']]['build'];
    $path = $options['paths']['part-1.obj'];
    foreach ([
      NULL,
      'https://other.example.org' . $path,
      '//other.example.org' . $path,
      '/other/path',
      $path . '?token=example',
      $path . '#fragment',
      '/models-3d/scene/12/' . $record['digest'] . '/original',
    ] as $bad) {
      $this->assertSame([], $build($manifest, ['part-1.obj' => $bad] + $options['paths'], $files));
    }
    $this->config('models_3d_anatomy.settings')->set('profiles', [])->save();
    $fallback = Delivery::viewer($media, $record);
    $this->assertArrayNotHasKey('interaction', $fallback);
    $scene = json_decode($fallback['scene']['#attributes']['data-scene'], TRUE);
    $this->assertSame('standard', $scene['manifest']['profile']);
    $this->assertSame($manifest['parts'], $scene['manifest']['parts']);
  }

}
