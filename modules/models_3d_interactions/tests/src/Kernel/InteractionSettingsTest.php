<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d_interactions\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\MediaInterface;
use Drupal\models_3d_interactions\Form\InteractionSettings;
use Drupal\models_3d_scene\Delivery;
use Drupal\models_3d_scene\Manifest;
use Drupal\models_3d_scene\Packages;
use Drupal\Tests\models_3d_interactions\Fixtures\ReviewedInventory;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Tests profile approval, withdrawal and protected scene rendering.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\Group('models_3d')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class InteractionSettingsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'file', 'filter', 'media', 'image',
    'models_3d', 'models_3d_scene', 'models_3d_interactions',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('media');
    $this->installConfig(['system', 'user', 'models_3d_interactions']);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Authorization and explicit confirmation are distinct approval steps.
   */
  public function testApproval(): void {
    $route = Url::fromRoute('models_3d_interactions.settings');
    $this->assertFalse($route->access());
    $account = $this->createMock(AccountInterface::class);
    $account->method('hasPermission')->willReturnCallback(static fn ($name) => $name === 'administer 3d interaction profiles');
    $this->assertTrue($route->access($account));
    $this->assertSame(['standard', 'interactions'], array_keys(Packages::profiles()));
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
      $builder->submitForm(InteractionSettings::class, $state);
      $this->assertArrayHasKey('inventory', $state->getErrors());
      $this->assertSame(['standard', 'interactions'], array_keys(Packages::profiles()));
      $state = (new FormState())->setValues(['approve' => TRUE]);
      $builder->submitForm(InteractionSettings::class, $state);
      $this->assertSame([], $state->getErrors());
      $this->assertCount(3, Packages::profiles());
      $form = $builder->getForm(InteractionSettings::class);
      $this->assertTrue($form['profiles'][0]['generation']['#disabled']);
      $state = (new FormState())->setValues(['approve' => TRUE, 'profiles' => [['remove' => FALSE]]]);
      $builder->submitForm(InteractionSettings::class, $state);
      $this->assertArrayHasKey('inventory', $state->getErrors());
      $this->assertCount(3, Packages::profiles());
    }
    finally {
      $request->files->remove('files');
      unlink($path);
    }
    $state = (new FormState())->setValues(['profiles' => [['remove' => TRUE]]]);
    $builder->submitForm(InteractionSettings::class, $state);
    $this->assertSame([], $state->getErrors());
    $this->assertSame(['standard', 'interactions'], array_keys(Packages::profiles()));
  }

  /**
   * An outdated list cannot redirect a withdrawal to a different profile.
   */
  public function testConcurrentApproval(): void {
    $entry = ReviewedInventory::entry(ReviewedInventory::data());
    $config = $this->config('models_3d_interactions.settings');
    $config->set('profiles', [$entry])->save();
    $builder = $this->container->get('form_builder');
    $form = $builder->getForm(InteractionSettings::class);
    $other = ReviewedInventory::data();
    $other['archive'] = hash('sha256', 'replacement');
    $replacement = ReviewedInventory::entry($other);
    $config->set('profiles', [$replacement])->save();
    $state = (new FormState())->setValues([
      'profile_revision' => $form['profile_revision']['#default_value'],
      'profiles' => [['remove' => TRUE]],
    ]);
    $builder->submitForm(InteractionSettings::class, $state);
    $this->assertArrayHasKey('profiles', $state->getErrors());
    $this->assertSame([$replacement], $this->config('models_3d_interactions.settings')->get('profiles'));
  }

  /**
   * An unavailable scene remains linked until explicitly removed.
   */
  public function testMissingSupplement(): void {
    $entry = ReviewedInventory::entry(ReviewedInventory::data());
    $entry['supplement'] = '57cb6cd1-082c-4849-8aa7-3ff2ede96435';
    $this->config('models_3d_interactions.settings')->set('profiles', [$entry])->save();
    $builder = $this->container->get('form_builder');
    $form = $builder->getForm(InteractionSettings::class);
    $this->assertTrue($form['profiles'][0]['unlink']['#access']);
    foreach ([FALSE, TRUE] as $unlink) {
      $state = (new FormState())->setValues([
        'profiles' => [['supplement' => NULL, 'unlink' => $unlink]],
      ]);
      $builder->submitForm(InteractionSettings::class, $state);
      $this->assertSame([], $state->getErrors());
      $saved = $this->config('models_3d_interactions.settings')->get('profiles');
      $this->assertSame($unlink ? '' : $entry['supplement'], $saved[0]['supplement']);
    }
  }

  /**
   * A malformed stored profile is inactive and can be removed by the form.
   */
  public function testInvalidConfiguration(): void {
    $invalid = ReviewedInventory::entry(['version' => 99]);
    $this->config('models_3d_interactions.settings')->set('profiles', [$invalid])->save();
    $this->assertSame(['standard', 'interactions'], array_keys(Packages::profiles()));
    $builder = $this->container->get('form_builder');
    $form = $builder->getForm(InteractionSettings::class);
    $this->assertArrayHasKey('remove', $form['profiles'][0]);
    $state = (new FormState())->setValues(['profiles' => [['remove' => TRUE]]]);
    $builder->submitForm(InteractionSettings::class, $state);
    $this->assertSame([], $state->getErrors());
    $this->assertSame([], $this->config('models_3d_interactions.settings')->get('profiles'));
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
    $this->config('models_3d_interactions.settings')->set('profiles', [$entry])->save();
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
    $this->assertSame('models_3d_composite', $interaction['#theme']);
    $this->assertSame(0, $interaction['#cache']['max-age']);
    $this->assertContains('media_list', $interaction['#cache']['tags']);
    $this->assertContains('user.permissions', $interaction['#cache']['contexts']);
    $this->assertSame('/models-3d/scene/12/' . $record['digest'] . '/0', $options['paths']['part-1.obj']);
    $this->assertCount(10, $options['paths']);
    $this->assertSame($data['parts'], $options['parts']['low']);
    $this->assertSame(['Part 1', 'Part 2', 'Part 3'], $options['labels']);
    $this->assertSame($data['morphs'], $options['morphs']);
    $this->assertSame($data['variants'], $options['variants']);
    $this->assertSame($data['text'], $options['text']);
    $this->assertContains('models_3d_interactions/composite', $interaction['#attached']['library']);
    $this->assertFalse($options['extra']);
    $this->assertNull($options['routes']);
    $this->assertStringNotContainsString($data['archive'], json_encode($options, JSON_THROW_ON_ERROR));
    $token = str_repeat('a', 48);
    $edition = Delivery::viewer($media, $record, $token);
    $this->assertArrayNotHasKey('interaction', $edition);
    $embedded = $edition['scene']['previews'][$manifest['profile']]['#context']['viewer'];
    $this->assertTrue($embedded['#options']['preview']);
    $this->assertNull($embedded['#options']['routes']);
    $this->assertSame("/models-3d/preview/$token/0", $embedded['#options']['paths']['part-1.obj']);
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
    $this->config('models_3d_interactions.settings')->set('profiles', [])->save();
    $fallback = Delivery::viewer($media, $record);
    $this->assertArrayNotHasKey('interaction', $fallback);
    $scene = json_decode($fallback['scene']['#attributes']['data-scene'], TRUE);
    $this->assertSame('standard', $scene['manifest']['profile']);
    $this->assertSame($manifest['parts'], $scene['manifest']['parts']);
  }

  /**
   * Only parts in the same ordered private preview can share a viewer.
   */
  public function testPreview(): void {
    $data = ReviewedInventory::data();
    $this->config('models_3d_interactions.settings')->set('profiles', [ReviewedInventory::entry($data)])->save();
    $profiles = Packages::profiles();
    $files = array_reverse(ReviewedInventory::hashes($data), TRUE);
    $manifest = Manifest::initial($files, $profiles);
    $profile = $profiles[$manifest['profile']];
    $token = str_repeat('b', 48);
    $urls = [];
    foreach (array_keys($files) as $index => $name) {
      $urls[$name] = "/subsite/en/models-3d/preview/$token/$index";
    }
    $build = $profile['preview']($manifest, $urls, $files);
    $this->assertEquals($urls, $build['#options']['paths']);
    $this->assertNull($build['#options']['routes']);
    $this->assertSame([], $profile['build']($manifest, $urls, $files));
    $first = array_key_first($files);
    $path = $urls[$first];
    foreach ([
      NULL,
      'https://example.org' . $path,
      '//example.org' . $path,
      '/../' . substr($path, 1),
      $path . '?token=more',
      $path . '#fragment',
      str_replace($token, str_repeat('z', 48), $path),
      str_replace($token, str_repeat('a', 48), $path),
      str_replace($token, str_repeat('a', 47), $path),
      $urls['part-1.obj'],
      '/models-3d/scene/12/' . str_repeat('c', 64) . '/0',
      "/subsite/en/models-3d/preview/$token/original",
    ] as $bad) {
      $this->assertSame([], $profile['preview']($manifest, [$first => $bad] + $urls, $files));
    }
  }

}
