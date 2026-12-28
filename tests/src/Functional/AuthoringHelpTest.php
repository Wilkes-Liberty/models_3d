<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d\Functional;

use Drupal\field\Entity\FieldConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\models_3d\Traits\ModelFixturesTrait;

/**
 * Guides an editor through upload, correction, description and Help.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class AuthoringHelpTest extends BrowserTestBase {

  use MediaTypeCreationTrait;
  use ModelFixturesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'models_3d', 'block', 'help', 'locale', 'language', 'file',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if ($this->container->get('extension.list.module')->exists('help_topics')) {
      $this->container->get('module_installer')->install(['help_topics']);
    }
  }

  /**
   * Serves the module Help page and links to the setup topic.
   */
  public function testModuleHelpPage(): void {
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalLogin($this->drupalCreateUser(['access help pages']));
    $this->drupalGet('admin/help/models_3d');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('3D Models validates and displays interactive STL, OBJ, GLB and glTF models');
    $this->assertSession()->linkExists('Publishing an accessible 3D model');
    $this->assertSession()->elementExists('css', 'a[href*="/admin/help/topic/models_3d.setup"]');
    $this->clickLink('Publishing an accessible 3D model');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Prepare the viewer');
  }

  /**
   * Completes the authoring task with Help present and Tour absent.
   */
  public function testAuthoringWithoutTour(): void {
    $this->assertFalse($this->container->get('module_handler')->moduleExists('tour'));
    $type = $this->createMediaType('file', ['id' => 'model']);
    $name = $type->getSource()->getConfiguration()['source_field'];
    /** @var \Drupal\field\Entity\FieldConfig $field */
    $field = FieldConfig::loadByName('media', 'model', $name);
    $field
      ->setSetting('file_extensions', 'obj stl glb gltf')
      ->setSetting('description_field', TRUE)
      ->save();
    $this->container->get('entity_display.repository')
      ->getFormDisplay('media', 'model')
      ->setComponent($name, ['type' => 'models_3d_upload'])
      ->save();
    $this->container->get('entity_display.repository')
      ->getViewDisplay('media', 'model')
      ->setComponent($name, ['type' => 'models_3d_viewer'])
      ->save();
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalPlaceBlock('system_messages_block');
    $account = $this->drupalCreateUser([
      'access content',
      'create model media',
      'view media',
      'access help pages',
    ]);
    $this->drupalLogin($account);
    $this->drupalGet('admin/help/topic/models_3d.setup');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Prepare the viewer');
    $this->assertSession()->pageTextContains('Describe the model');

    ConfigurableLanguage::createFromLangcode('fr')->save();
    $source = $this->container->get('locale.storage')->createString([
      'source' => 'A face refers to a missing vertex. Export triangular faces that use only vertices listed in this file.',
    ])->save();
    $this->container->get('locale.storage')->createTranslation([
      'lid' => $source->lid,
      'language' => 'fr',
      'translation' => 'Une face pointe vers un sommet manquant.',
    ])->save();

    $directory = $this->container->get('file_system')->realpath('public://');
    $invalid = $directory . '/author-invalid.obj';
    file_put_contents($invalid, "f 1 2 3\n");
    $this->drupalGet('fr/media/add/model');
    $this->getSession()->getPage()->attachFileToField('files[' . $name . '_0]', $invalid);
    $this->getSession()->getPage()->pressButton('Upload');
    $this->assertSession()->pageTextContains('Une face pointe vers un sommet manquant.');
    $this->drupalGet('media/add/model');
    $this->getSession()->getPage()->fillField('name[0][value]', 'Licensed triangle');
    $this->getSession()->getPage()->attachFileToField('files[' . $name . '_0]', $invalid);
    $this->getSession()->getPage()->pressButton('Upload');
    $this->assertSession()->pageTextContains('A face refers to a missing vertex');
    $this->assertSame("f 1 2 3\n", file_get_contents($invalid));

    $valid = $directory . '/author-valid.obj';
    file_put_contents($valid, self::triangleObj());
    $this->getSession()->getPage()->attachFileToField('files[' . $name . '_0]', $valid);
    $this->getSession()->getPage()->pressButton('Upload');
    $this->assertSession()->buttonExists('Remove');
    $this->getSession()->getPage()->fillField('name[0][value]', 'Licensed triangle');
    $description = $this->getSession()->getPage()->findField($name . '[0][description]');
    $this->assertNotNull($description);
    $description->setValue('Right triangle in the XY plane. Units are meters. Synthetic fixture with no client data.');
    $this->getSession()->getPage()->pressButton('Save');
    $this->assertSession()->pageTextContains('Licensed triangle');
  }

  /**
   * Shows the French correction when the interface language is French.
   */
  public function testFrenchValidationMessage(): void {
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->config('language.negotiation')
      ->set('url.prefixes', ['en' => '', 'fr' => 'fr'])
      ->save();
    $this->container->get('language_negotiator')->saveConfiguration('language_interface', [
      'language-url' => -8,
      'language-selected' => 12,
    ]);
    $this->container->get('router.builder')->rebuild();
    $this->resetAll();
    $type = $this->createMediaType('file', ['id' => 'modele']);
    $name = $type->getSource()->getConfiguration()['source_field'];
    $field = FieldConfig::loadByName('media', 'modele', $name);
    $this->assertInstanceOf(FieldConfig::class, $field);
    $field
      ->setSetting('file_extensions', 'obj stl glb gltf')
      ->setSetting('description_field', TRUE)
      ->save();
    $this->container->get('entity_display.repository')
      ->getFormDisplay('media', 'modele')
      ->setComponent($name, ['type' => 'models_3d_upload'])
      ->save();
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalPlaceBlock('system_messages_block');
    $account = $this->drupalCreateUser([
      'access content',
      'create modele media',
      'view media',
    ]);
    $this->drupalLogin($account);
    $source = $this->container->get('locale.storage')->createString([
      'source' => 'A face refers to a missing vertex. Export triangular faces that use only vertices listed in this file.',
    ])->save();
    $this->container->get('locale.storage')->createTranslation([
      'lid' => $source->lid,
      'language' => 'fr',
      'translation' => 'Une face pointe vers un sommet manquant.',
    ])->save();
    $this->resetAll();
    $directory = $this->container->get('file_system')->realpath('public://');
    $invalid = $directory . '/fr-invalid.obj';
    file_put_contents($invalid, "f 1 2 3\n");
    $this->drupalGet('fr/media/add/modele');
    $this->assertSession()->statusCodeEquals(200);
    $this->getSession()->getPage()->attachFileToField('files[' . $name . '_0]', $invalid);
    $this->getSession()->getPage()->pressButton('Upload');
    $this->assertSession()->pageTextContains('Une face pointe vers un sommet manquant.');
    $this->assertSession()->pageTextNotContains('A face refers to a missing vertex');
    $this->assertSame("f 1 2 3\n", file_get_contents($invalid));
  }

  /**
   * Shows the model tour only on the configured Media add form.
   */
  public function testAuthoringWithTour(): void {
    if (!$this->container->get('extension.list.module')->exists('tour')) {
      $this->markTestSkipped('Tour is optional and is not available on this site.');
    }
    $this->container->get('module_installer')->install(['tour']);
    $type = $this->createMediaType('file', ['id' => 'model']);
    $this->createMediaType('file', ['id' => 'document']);
    $name = $type->getSource()->getConfiguration()['source_field'];
    $this->container->get('entity_display.repository')
      ->getFormDisplay('media', 'model')
      ->setComponent($name, ['type' => 'models_3d_upload'])
      ->save();
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalLogin($this->drupalCreateUser([
      'access help pages', 'access tour', 'create model media', 'create document media',
    ]));
    $this->drupalGet('admin/help/topic/models_3d.setup');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Prepare the viewer');
    $tour = $this->config('tour.tour.models_3d_setup');
    $this->drupalGet('media/add/model');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains('Upload a supported model');
    $this->assertSession()->elementExists('css', $tour->get('tips.models_3d_file.selector'));
    $this->assertSession()->elementExists('css', $tour->get('tips.models_3d_description.selector'));
    $this->drupalGet('media/add/document');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseNotContains('Upload a supported model');
  }

}
