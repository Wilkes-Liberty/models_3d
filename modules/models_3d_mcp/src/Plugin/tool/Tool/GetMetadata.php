<?php

declare(strict_types=1);

namespace Drupal\models_3d_mcp\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_sentinel\Plugin\tool\Tool\McpEntityToolTrait;
use Drupal\mcp_sentinel\Plugin\tool\Tool\McpGovernedToolBase;
use Drupal\models_3d\Controller\ModelMetadata;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a governed read for 3D Models.
 */
#[Tool(
  id: 'models_3d_get_metadata',
  label: new TranslatableMarkup('3D Models · get metadata'),
  description: new TranslatableMarkup('Check an accessible published model for its format, size and translation. No file paths or download links.'),
  operation: ToolOperation::Read,
  permission: 'use models 3d mcp,view approved model metadata',
  input_definitions: [
    'uuid' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Model Media UUID'),
      description: new TranslatableMarkup('Model Media UUID.'),
      required: TRUE,
      constraints: ['Regex' => ['pattern' => '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D']],
    ),
  ],
  output_definitions: [
    'language' => new OutputDefinition(
      'string',
      new TranslatableMarkup('Language'),
      new TranslatableMarkup('Language.'),
    ),
    'format' => new OutputDefinition(
      'string',
      new TranslatableMarkup('Format'),
      new TranslatableMarkup('Format.'),
    ),
    'bytes' => new OutputDefinition(
      'integer',
      new TranslatableMarkup('Bytes'),
      new TranslatableMarkup('Bytes.'),
    ),
  ],
)]
final class GetMetadata extends McpGovernedToolBase {

  use McpEntityToolTrait;

  /**
   * The metadata service.
   */
  protected ModelMetadata $metadata;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->metadata = ModelMetadata::create($container);
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function checkGovernedDiscoveryAccess(AccountInterface $account): AccessResultInterface {
    return $this->checkGovernedAccess([], $account);
  }

  /**
   * {@inheritdoc}
   */
  protected function checkGovernedAccess(array $values, AccountInterface $account): AccessResultInterface {
    $profile = $this->governancePolicyResolver?->resolve($account);
    if (!$profile?->allowsRead()) {
      return AccessResult::forbidden()->setCacheMaxAge(0);
    }
    return AccessResult::allowedIfHasPermissions($account, [
      'use models 3d mcp',
      'view approved model metadata',
    ])->setCacheMaxAge(0);
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $refusal = ExecutableResult::failure($this->t('This report is unavailable.'));
    try {
      // Direct Tool API execution can omit the discovery and access steps.
      if (!$this->checkAccess($values, $this->currentUser)) {
        return $refusal;
      }
      $profile = $this->governancePolicyResolver?->resolve($this->currentUser);
      if (!$profile || !$this->governanceExfiltrationGuard || !$this->governanceRateLimiter) {
        return $refusal;
      }
      if ($limited = $this->checkRateLimit($profile, $this->getPluginId())) {
        return $limited;
      }
      if (!is_string($values['uuid'] ?? NULL) || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $values['uuid'])) {
        return $refusal;
      }
      $report = $this->report($values);
      if ($report === NULL) {
        return $refusal;
      }
      $size = strlen(json_encode($report, JSON_THROW_ON_ERROR));
      if ($size > 8192 || $this->governanceExfiltrationGuard->exceedsResponseSizeCap($size, $profile)) {
        return $refusal;
      }
      return ExecutableResult::success($this->t('Report available.'), $report);
    }
    catch (\Throwable $exception) {
      // Never relay the exception text, identifiers or source content.
      $this->logger->warning('Report unavailable (@type).', ['@type' => get_class($exception)]);
      return $refusal;
    }
  }

  /**
   * Returns only the approved report fields.
   */
  private function report(array $values): ?array {
    // The same service checks access to every field used in both reports.
    $response = $this->metadata->get($values['uuid']);
    if ($response->getStatusCode() !== 200) {
      return NULL;
    }
    $data = json_decode($response->getContent(), TRUE, 16, JSON_THROW_ON_ERROR);
    return [
      'language' => $data['language'],
      'format' => $data['format'],
      'bytes' => $data['bytes'],
    ];
  }

}
