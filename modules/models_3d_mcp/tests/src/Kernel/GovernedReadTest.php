<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d_mcp\Kernel;

use Drupal\media\Entity\Media;
use Drupal\file\Entity\File;
use Drupal\field\Entity\FieldConfig;
use Drupal\user\Entity\User;
use Drupal\mcp_sentinel\Value\McpPrincipalContext;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\models_3d\Controller\ModelMetadata;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies catalog and invocation decisions for a non-admin account.
 *
 * @group models_3d
 */
#[Group('models_3d')]
#[RunTestsInSeparateProcesses]
final class GovernedReadTest extends KernelTestBase {

  use UserCreationTrait;
  use \Drupal\Tests\media\Traits\MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'file', 'node',
    'serialization', 'jsonapi', 'tool', 'key', 'image', 'options',
    'path_alias', 'consumers', 'simple_oauth', 'encrypt', 'audit_chain',
    'mcp_sentinel', 'media', 'language', 'block', 'models_3d', 'models_3d_mcp',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    if (!class_exists(McpPrincipalContext::class)) {
      $this->markTestSkipped('The optional MCP Sentinel integration is absent.');
    }
    parent::setUp();
  }

  /**
   * Fail closed before and after a successful read, even on direct execution.
   */
  public function testRead(): void {
    $this->installSchema('audit_chain', ['audit_chain_log', 'audit_chain_mutex']);
    $this->container->get('database')->insert('audit_chain_mutex')
      ->fields(['id' => 1, 'locked' => 1])->execute();
    $this->installSchema('mcp_sentinel', [
      'mcp_sentinel_tenant_resource',
      'mcp_sentinel_kill_block',
      'mcp_sentinel_operator_binding',
      'mcp_sentinel_content_locks',
    ]);
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user', 'field', 'mcp_sentinel']);
    User::create(['uid' => 1, 'name' => 'root', 'status' => 1])->save();
    $role = Role::load('mcp_api') ?? Role::create(['id' => 'mcp_api', 'label' => 'MCP API']);
    $role->grantPermission('access mcp sentinel context')
      ->grantPermission('access content')
      ->grantPermission('view media')
      ->save();
    $this->config('mcp_sentinel.settings')->set('governed_role_fallback', TRUE)->save();
    $this->installEntitySchema('media');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['file', 'media']);
    $type = $this->createMediaType('file', ['id' => 'model']);
    $source = $type->getSource()->getConfiguration()['source_field'];
    $field = FieldConfig::loadByName('media', 'model', $source);
    $this->assertInstanceOf(FieldConfig::class, $field);
    $field->setSetting('description_field', TRUE)->save();
    $this->container->get('entity_display.repository')->getViewDisplay('media', 'model')
      ->setComponent($source, ['type' => 'models_3d_viewer'])->save();
    $file = File::create([
      'uri' => 'public://sensitive.obj',
      'filename' => 'sensitive.obj',
      'status' => 1,
      'filesize' => 42,
    ]);
    $file->save();
    $media = Media::create([
      'langcode' => 'en',
      'bundle' => 'model',
      'name' => 'sensitive',
      'status' => 1,
      $source => ['target_id' => $file->id(), 'description' => 'sensitive'],
    ]);
    $media->save();
    $inputs = ['uuid' => $media->uuid()];
    $this->setUpCurrentUser(['roles' => ['mcp_api']]);
    $stack = $this->container->get('request_stack');
    $request = $stack->getCurrentRequest()->duplicate();
    $request->attributes->set(McpPrincipalContext::FIXTURE_ATTRIBUTE, TRUE);
    $request->attributes->set(McpPrincipalContext::CLAIMS_ATTRIBUTE, [
      'iss' => 'https://idp.example/realms/agents',
      'sub' => 'reader',
      'azp' => 'local-test',
      'tenant' => 'test',
    ]);
    $stack->push($request);
    $this->denied($inputs);
    $role->grantPermission('use models 3d mcp')->save();
    $this->denied($inputs);
    $role->grantPermission('view approved model metadata')->save();
    $tool = $this->tool($inputs);
    $account = $this->container->get('current_user');
    $this->assertTrue($tool->discoveryAccess($account)->isAllowed());
    $this->assertTrue($tool->access());
    $tool->execute();
    $this->assertTrue($tool->getResultStatus(), (string) $tool->getResultMessage());
    $result = $tool->getResult()->getContextValues();
    $this->assertFalse($result['_mcp_sentinel_untrusted_read']['instructions']);
    $encoded = json_encode($result, JSON_THROW_ON_ERROR);
    $this->assertStringNotContainsString('sensitive', $encoded);
    $this->assertStringNotContainsString('http', $encoded);
    $this->assertStringNotContainsString('public://', $encoded);
    $this->assertArrayNotHasKey('uri', $result);
    $this->assertArrayNotHasKey('url', $result);
    $this->assertSame('obj', $result['format']);
    $this->assertSame(42, $result['bytes']);
    $endpoint = ModelMetadata::create($this->container)->get($media->uuid());
    $this->assertSame(200, $endpoint->getStatusCode());
    $metadata = json_decode($endpoint->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame($metadata['language'], $result['language']);
    $this->assertSame($metadata['format'], $result['format']);
    $this->assertSame($metadata['bytes'], $result['bytes']);
    $this->assertArrayNotHasKey('uri', $metadata);
    $profiles = $this->container->get('entity_type.manager')->getStorage('mcp_policy_profile');
    $policy = $this->config('mcp_sentinel.mcp_policy_profile.default');
    $original = $policy->get('redacted_fields');
    foreach (['filename', 'filesize', 'langcode'] as $field) {
      $policy->set('redacted_fields', [...$original, $field])->save();
      $profiles->resetCache();
      $this->assertFalse($this->tool($inputs)->execute()->getResultStatus(), $field);
    }
    $policy->set('redacted_fields', $original)->save();
    $profiles->resetCache();
    $switcher = $this->container->get('account_switcher');
    $switcher->switchTo(User::load(1));
    $media->setUnpublished()->save();
    $switcher->switchBack();
    $this->assertFalse($this->tool($inputs)->execute()->getResultStatus());
    $role->revokePermission('use models 3d mcp')->save();
    $this->denied($inputs);
    $role->grantPermission('use models 3d mcp')->save();
    $profiles = $this->container->get('entity_type.manager')->getStorage('mcp_policy_profile');
    $policy = $this->config('mcp_sentinel.mcp_policy_profile.default');
    $policy->set('allow_read', FALSE)->save();
    $profiles->resetCache();
    $this->denied($inputs);
    $policy->set('allow_read', TRUE)->save();
    $profiles->resetCache();
    $this->config('mcp_sentinel.settings')->set('audit_enabled', FALSE)->save();
    $this->denied($inputs);
    $this->config('mcp_sentinel.settings')->set('audit_enabled', TRUE)->save();
    $account->setAccount(new AnonymousUserSession());
    $this->denied($inputs);
  }

  /**
   * A denied call must leave no report in the result.
   */
  private function denied(array $inputs): void {
    $tool = $this->tool($inputs);
    $this->assertFalse($tool->discoveryAccess($this->container->get('current_user'))->isAllowed());
    $this->assertFalse($tool->access());
    $tool->execute();
    $this->assertFalse($tool->getResultStatus());
    $this->assertEmpty($tool->getResult()->getContextValues());
  }

  /**
   * Creates a new call without passing an identity in the input.
   */
  private function tool(array $inputs): object {
    $tool = $this->container->get('plugin.manager.tool')->createInstance('models_3d_get_metadata');
    foreach ($inputs as $name => $value) {
      $tool->setInputValue($name, $value);
    }
    return $tool;
  }

}
