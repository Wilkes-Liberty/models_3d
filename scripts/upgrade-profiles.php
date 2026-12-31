<?php

/**
 * @file
 * Stages or restores approved version 1 inventories during a major upgrade.
 *
 * Run with Drush on a site in maintenance mode, following UPGRADE.md.
 */

declare(strict_types=1);

use Drupal\models_3d_interactions\InteractionProfile;

if (PHP_SAPI !== 'cli' || !class_exists('Drupal', FALSE)) {
  throw new RuntimeException('Run this script through Drush.');
}

$stage = \Drupal::keyValue('models_3d_upgrade');
$modules = \Drupal::moduleHandler();
if ($modules->moduleExists('models_3d_anatomy')) {
  $entries = \Drupal::configFactory()->getEditable('models_3d_anatomy.settings')->get('profiles') ?? [];
  if (!is_array($entries) || $stage->has('profiles')) {
    throw new RuntimeException('Check the current approvals and any previously staged upgrade before continuing.');
  }
  // Only the old installation provides the version 1 inventory reader.
  $reader = ['Drupal\models_3d_anatomy\Inventory', 'read'];
  if (!is_callable($reader)) {
    throw new RuntimeException('Stage profiles on version 1.1 before replacing the module files.');
  }
  $converted = [];
  foreach ($entries as $entry) {
    $data = $reader($entry['inventory']);
    $data['version'] = 2;
    $data['text'] = new stdClass();
    // Preserve the order and ranges of the five original shape channels.
    $data['variants'] = [];
    foreach ($data['faces'] as $targets) {
      $data['variants'][] = [
        'label' => $data['files'][$targets[0]]['group'],
        'files' => $targets,
      ];
    }
    unset($data['faces']);
    $data['morphs'] = [];
    // Use the source labels for the four weighted targets. A middle dot
    // separates the target name from its position on the final scale.
    $targets = $data['variants'][0]['files'];
    foreach (array_slice($targets, 1, 4) as $target) {
      $source = $data['files'][$target]['label'];
      $label = trim(explode(' · ', $source, 2)[0]) ?: $source;
      $data['morphs'][] = [
        'label' => $label,
        'min' => 0,
        'max' => 100,
        'initial' => 0,
        'unit' => '%',
        'blend' => TRUE,
      ];
    }
    $end = $data['files'][$targets[5]]['label'];
    $scale = explode(' · ', $end, 2)[1] ?? $end;
    $data['morphs'][] = [
      'label' => trim(preg_replace('/\s+70$/', '', $scale)) ?: $end,
      'min' => 18,
      'max' => 70,
      'initial' => 20,
      'unit' => '',
      'blend' => FALSE,
    ];
    $entry['inventory'] = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $converted[] = $entry;
  }
  if (!$stage->setIfNotExists('profiles', $converted)) {
    throw new RuntimeException('An upgrade is already staged.');
  }
  printf("Profiles staged: %d. Keep the database and private files together.\n", count($converted));
  return;
}

if (!$modules->moduleExists('models_3d_interactions') || !$stage->has('profiles')) {
  throw new RuntimeException('Enable 3D Interactions and check for a staged upgrade.');
}
$config = \Drupal::configFactory()->getEditable('models_3d_interactions.settings');
if ($config->get('profiles')) {
  throw new RuntimeException('Restore profiles before adding new approvals. No existing profile was replaced.');
}
$profiles = [];
$entries = $stage->get('profiles');
foreach ($entries as $entry) {
  $profile = new InteractionProfile($entry);
  $legacy = 'anatomy_' . substr($profile->id(), strlen('composite_'));
  if (isset($profiles[$legacy])) {
    throw new RuntimeException('Duplicate inventory. Restore the backup and check for duplicate approvals.');
  }
  $profiles[$legacy] = $profile;
}

$scenes = \Drupal::keyValue('models_3d_scene');
$transaction = \Drupal::database()->startTransaction();
$count = 0;
try {
  foreach ($scenes->getAll() as $key => $record) {
    $id = $record['manifest']['profile'] ?? '';
    if (isset($profiles[$id])) {
      $record['manifest']['profile'] = $profiles[$id]->id();
      $scenes->set($key, $record);
      $count++;
    }
  }
  $config->set('profiles', $entries)->save();
  $stage->delete('profiles');
}
catch (Throwable $error) {
  $transaction->rollBack();
  throw $error;
}
unset($transaction);
printf("Profiles restored: %d. Scene references updated: %d.\n", count($entries), $count);
