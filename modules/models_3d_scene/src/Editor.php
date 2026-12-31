<?php

declare(strict_types=1);

namespace Drupal\models_3d_scene;

use Drupal\Component\Utility\Bytes;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\media\MediaInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Uses a review step inside Drupal's Media form, preserving editorial workflow.
 */
final class Editor {

  /**
   * Binds the form to a private, short-lived package review.
   */
  private static function remember(MediaInterface $media, array $record, FormStateInterface $state): void {
    $token = bin2hex(random_bytes(24));
    $record['expires'] = time() + 7200;
    $record['mid'] = $media->id();
    $record['revision'] = $media->getRevisionId();
    \Drupal::service('tempstore.private')->get('models_3d_scene')->set($token, $record);
    $state->set('scene_token', $token);
  }

  /**
   * Adds import, review and alternative text to the full Media form.
   */
  public static function alter(array &$form, FormStateInterface $state, MediaInterface $media): void {
    $field = $media->get(Packages::FIELD);
    $form[Packages::FIELD]['#access'] = FALSE;
    if (!\Drupal::currentUser()->hasPermission('assemble 3d scenes') || !$field->access('edit') || !$field->access('view')) {
      $form['unavailable'] = ['#markup' => t('Ask a scene editor to import or change this package.')];
      $form['actions']['submit']['#access'] = FALSE;
      return;
    }
    if (!$state->get('scene_token') && !isset($state->getUserInput()['scene_review']) && ($existing = Packages::record($media)) && $field->entity->access('download')) {
      self::remember($media, $existing, $state);
    }
    $token = $state->get('scene_token') ?? $state->getUserInput()['scene_review'] ?? NULL;
    if (!is_string($token) || !preg_match('/^[a-f0-9]{48}$/D', $token)) {
      $token = NULL;
    }
    $record = NULL;
    if ($token) {
      try {
        $review = Delivery::review($token);
        if ($review['uuid'] === $media->uuid()) {
          Packages::verify($review);
          $record = $review;
        }
      }
      catch (\RuntimeException) {
        $state->set('scene_unavailable', TRUE);
      }
    }
    $form['#attached']['library'][] = 'models_3d_scene/author';
    $form['#attributes']['class'][] = 'models-3d-author';
    $form['#attributes']['enctype'] = 'multipart/form-data';
    $form['source'] = [
      '#type' => 'details',
      '#weight' => 0.1,
      '#title' => $record ? t('Replace the parts') : t('Choose the parts for your scene'),
      '#open' => !$record,
    ];
    $limit = min(67108864, Bytes::toNumber(ini_get('upload_max_filesize')),
      \Drupal::service('upload_guard.policy')->limits()['@bytes']);
    $status = ScenePolicy::status();
    $approved = $status['mode'] === 'approved';
    $ready = $limit > 0 && $status['ready'];
    $message = match (TRUE) {
      !$ready => t('Scene imports are unavailable. Ask a site administrator to check the 3D scene policy, size limit and scanner in Upload Guard before importing or saving a scene.'),
      $approved => t('This site accepts only approved ZIPs. Use the exact file your administrator approved. You can edit scene settings and text without changing the ZIP. Assembly and ZIP downloads are unavailable.'),
      $status['mode'] === 'on_demand' => t('A scanner starts on demand when you preview or save a scene. Keep this tab open while Drupal checks the ZIP and its files.'),
      default => t('Drupal scans the ZIP and its files when you preview or save a scene.'),
    };
    $form['status_message'] = [
      '#type' => 'container',
      '#attributes' => ['role' => $ready ? 'status' : 'alert'],
      '#weight' => -2,
      'notice' => ['#markup' => $message],
    ];
    $form['source']['scene_zip'] = [
      '#type' => 'file',
      '#title' => t('Scene ZIP'),
      '#attributes' => ['accept' => '.zip'],
      '#description' => $limit > 0
        ? t('Choose the original ZIP, then select Preview parts. Drupal recognizes matching interaction profiles automatically. Maximum size @limit.', ['@limit' => ByteSizeMarkup::create($limit)])
        : t('Ask a site administrator to set a maximum upload size.'),
    ];
    $form['source']['requirements'] = [
      '#type' => 'details',
      '#title' => t('File requirements and interaction profiles'),
      'limits' => [
        '#markup' => t('<p>A standard ZIP can contain up to 95 OBJ or STL parts and 96 entries including folders. The expanded limit is 96 MiB. Drupal keeps materials, textures and other supported files in the original ZIP and displays part colors.</p>'),
      ],
    ];
    foreach (Packages::profiles() as $profile) {
      foreach ($profile['source_archives'] ?? [] as $source) {
        $form['source']['requirements']['originals'][] = [
          '#markup' => t('<p>The @name interaction profile matches one ZIP with @count entries. The file must also pass the site’s import policy. Keep every file and folder in place. Drupal preserves the original and displays @parts approved parts. Uploaded scripts never run.</p>', [
            '@name' => $source['label'],
            '@count' => $source['entries'],
            '@parts' => count($source['files']),
          ]),
        ];
      }
    }
    $form['source']['audience'] = [
      '#markup' => t('<p>Include only files cleared for everyone who can view the scene. Visitors can access hidden parts.</p>'),
    ];
    $form['source']['scene_models'] = [
      '#type' => 'entity_autocomplete',
      '#title' => t('Or choose existing public 3D models'),
      '#access' => !$approved && $status['mode'] !== 'invalid',
      '#tags' => TRUE,
      '#maxlength' => 32768,
      '#target_type' => 'media',
      '#selection_handler' => 'models_3d:media',
      '#selection_settings' => ['formats' => ['stl', 'obj'], 'public_models' => TRUE],
      '#description' => t('Search by name. Separate additional models with a comma. The scene keeps its own copy of each file. Later changes to the originals will not affect this scene.'),
    ];
    $form['source']['preview_parts'] = [
      '#type' => 'submit',
      '#value' => t('Preview parts'),
      '#attributes' => ['formnovalidate' => 'formnovalidate'],
      '#button_type' => 'primary',
      '#limit_validation_errors' => [['scene_zip'], ['scene_models'], ['scene_review']],
      '#validate' => [[self::class, 'preview']],
      '#submit' => [[self::class, 'refresh']],
    ];
    if (!$record) {
      $form['actions']['submit']['#access'] = FALSE;
      return;
    }
    if (self::confirmFallback($record)) {
      $form['scene_fallback'] = [
        '#type' => 'checkbox',
        '#title' => t('Replace the unavailable interaction profile'),
        '#description' => t('Saving replaces the previous interactions with the profile shown under Viewer. Leave this unchecked and ask an administrator to restore the original profile to keep those interactions.'),
        '#required' => TRUE,
        '#weight' => 0.15,
      ];
    }
    $form['scene_review'] = [
      '#type' => 'hidden',
      '#default_value' => $token,
    ];
    $form['scene_manifest'] = [
      '#type' => 'hidden',
      '#default_value' => json_encode($record['manifest'], JSON_THROW_ON_ERROR),
    ];
    $form['parts'] = [
      '#type' => 'container',
      '#weight' => 0.2,
      'summary' => ['#markup' => t('<strong>@count parts verified.</strong> Adjust the scene, then save it for reuse. Preview access lasts two hours.', ['@count' => count($record['files'])])],
      'viewer' => Delivery::viewer($media, $record, $token),
    ];
    if (isset($record['original'])) {
      $form['parts']['summary']['#markup'] = t('<strong>@parts parts verified.</strong> Drupal keeps the entire original ZIP. It contains @entries entries (@files files in total). Your scene settings are stored separately. Preview access lasts two hours.', [
        '@parts' => count($record['files']),
        '@entries' => $record['original']['entries'],
        '@files' => $record['original']['members'],
      ]);
    }
    if (isset($record['replacement'])) {
      $form['parts']['changes'] = self::changes($record['replacement']);
      $form['scene_replace'] = [
        '#type' => 'checkbox',
        '#title' => t('I reviewed the replacement and want to save the new scene settings and files.'),
        '#required' => TRUE,
        '#weight' => 0.3,
      ];
    }
    if (isset($record['review'])) {
      $form['parts']['inventory'] = self::inventory($record['review'], $approved);
    }
    $form['scene_description'] = [
      '#type' => 'textarea',
      '#title' => t('Text alternative'),
      '#description' => t('Describe the arrangement and what people can learn from it without the viewer.'),
      '#required' => TRUE,
      '#default_value' => $record['alternative'] ?? $field->description ?? '',
      '#weight' => 1,
    ];
    $form['#validate'] ??= [];
    array_unshift($form['#validate'], [self::class, 'validate']);
    $form['actions']['submit']['#submit'][] = [self::class, 'finish'];
  }

  /**
   * Shows all affected part names before replacing a saved assembly.
   */
  private static function changes(array $changes): array {
    $build = [
      '#type' => 'details',
      '#title' => t('Compare with the saved scene'),
      '#open' => TRUE,
      '#weight' => -2,
      'summary' => [
        '#markup' => t('Saving replaces the scene in every placement. Your new settings come from this preview. Check the views, annotations and text alternative before saving. To keep the saved version, leave this form without saving.'),
      ],
    ];
    foreach ([
      'added' => t('New parts'),
      'removed' => t('Parts missing from this version'),
      'changed' => t('Parts with different geometry files'),
      'notes' => t('Saved annotations missing from this version'),
    ] as $key => $label) {
      if ($changes[$key]) {
        $build[$key] = [
          '#theme' => 'item_list',
          '#title' => $label,
          '#items' => array_map(static fn($text) => ['#plain_text' => $text], $changes[$key]),
        ];
      }
    }
    if (!$changes['added'] && !$changes['removed'] && !$changes['changed']) {
      $build['same'] = ['#markup' => t('<p>All geometry files match the saved version.</p>')];
    }
    return $build;
  }

  /**
   * Explains unresolved local references without publishing source paths.
   */
  private static function inventory(array $review, bool $approved): array {
    $incomplete = $review['empty'] || $review['missing_materials'] || $review['missing_textures'];
    $build = [
      '#type' => 'details',
      '#title' => $incomplete ? t('Review missing or empty files') : t('Review supporting files'),
      '#open' => (bool) $incomplete,
      '#attributes' => ['class' => ['msc-inventory']],
      '#weight' => -1,
      'summary' => [
        '#markup' => t('Found @materials material files and @textures images. The viewer uses part colors. It does not load external files.', [
          '@materials' => count($review['materials']),
          '@textures' => count($review['textures']),
        ]),
      ],
    ];
    if ($incomplete) {
      $build['guidance'] = [
        '#markup' => $approved
          ? t('<p>Check these paths with the model owner. You can continue with the verified geometry. If a file needs correction, ask your administrator to review and approve a replacement ZIP first.</p>')
          : t('<p>Check the paths below against the source. You can continue with the verified geometry or add the correct files to a copy of the ZIP and preview it again. A verified source profile requires a new review for any changed ZIP. Empty files cannot appear in the viewer.</p>'),
      ];
    }
    $labels = [
      'empty' => t('Empty files (@count)', ['@count' => count($review['empty'])]),
      'missing_materials' => t('Missing material paths (@count)', ['@count' => count($review['missing_materials'])]),
      'missing_textures' => t('Missing texture paths (@count)', ['@count' => count($review['missing_textures'])]),
    ];
    foreach ($labels as $key => $label) {
      if ($review[$key]) {
        $build[$key] = [
          '#type' => 'details',
          '#title' => $label,
          'list' => [
            '#theme' => 'item_list',
            '#items' => array_map(static fn($path) => ['#plain_text' => $path], $review[$key]),
          ],
        ];
      }
    }
    return $build;
  }

  /**
   * Validates one source and stages the private review.
   */
  public static function preview(array &$form, FormStateInterface $state): void {
    /** @var \Drupal\Core\Entity\EntityFormInterface $editor */
    $editor = $state->getFormObject();
    // Keep valid unsaved edits on screen if a replacement fails inspection.
    $previous = $state->getValue('scene_review');
    $submitted = $state->getValue('scene_manifest');
    if (is_string($previous) && is_string($submitted) && strlen($submitted) <= 1048576) {
      try {
        $review = Delivery::review($previous);
        Packages::verify($review);
        $data = json_decode($submitted, TRUE, 32);
        if (is_array($data) && $review['uuid'] === $editor->getEntity()->uuid()) {
          Manifest::validate($data, $review['files'], Packages::profiles());
          $attributes = &$form['parts']['viewer']['scene']['#attributes'];
          $settings = json_decode($attributes['data-scene'], TRUE, 32);
          $settings['manifest'] = $data;
          $attributes['data-scene'] = json_encode($settings, JSON_THROW_ON_ERROR);
        }
      }
      catch (\RuntimeException) {
        $state->setErrorByName('scene_zip', t('Reopen the scene before changing its parts.'));
        return;
      }
    }
    if ($state->get('scene_unavailable')) {
      $state->setErrorByName('scene_zip', t('This preview expired, the scene changed or access was withdrawn. Reopen the scene to review the latest version.'));
      $state->set('scene_unavailable', FALSE);
      $state->set('scene_token', NULL);
      return;
    }
    $files = \Drupal::request()->files->all('files');
    $upload = $files['scene_zip'] ?? NULL;
    $selection = $state->getValue('scene_models');
    $ids = is_array($selection) ? array_column($selection, 'target_id') : [];
    if ((bool) $upload === (bool) $ids || ($upload && (!$upload instanceof UploadedFile
      || !$upload->isValid() || strtolower($upload->getClientOriginalExtension()) !== 'zip'))) {
      $state->setErrorByName('scene_zip', ScenePolicy::status()['mode'] === 'approved'
        ? t('Choose the approved ZIP and select Preview parts.')
        : t('Choose a ZIP or select existing models. Use one source at a time.'));
      return;
    }
    /** @var \Drupal\Core\Entity\EntityFormInterface $editor */
    $editor = $state->getFormObject();
    /** @var \Drupal\media\MediaInterface $media */
    $media = $editor->getEntity();
    if ($state->getErrors() || !self::allowed($media)) {
      $state->setErrorByName('scene_zip', t('Check your access and selection.'));
      return;
    }
    try {
      $record = Packages::preview($upload?->getPathname(), $ids, $media);
      if (!$media->isNew() && ($saved = Packages::record($media))) {
        if (!$media->get(Packages::FIELD)->entity->access('download')) {
          throw new \RuntimeException('Check access to the saved scene before replacing it.');
        }
        $record['replacement'] = Manifest::compare($saved, $record);
      }
      self::remember($media, $record, $state);
    }
    catch (EntryLimitException $error) {
      $state->setErrorByName('scene_zip', t('Could not preview the parts. This ZIP lists @count entries. The limit is @limit, including folders. Keep the original intact. Ask a site administrator to review the full package for a source profile.', [
        '@count' => $error->entries,
        '@limit' => $error->limit,
      ]));
    }
    catch (\RuntimeException $error) {
      $state->setErrorByName('scene_zip', t('Could not preview the parts. @reason', ['@reason' => $error->getMessage()]));
    }
  }

  /**
   * Starts the review without losing a partially entered name or description.
   */
  public static function refresh(array &$form, FormStateInterface $state): void {
    $input = $state->getUserInput();
    unset($input['scene_replace'], $input['scene_models'], $input['scene_manifest'], $input['scene_review']);
    $state->setUserInput($input)->setRebuild();
  }

  /**
   * Requires an explicit decision before discarding unavailable interactions.
   */
  private static function confirmFallback(array $record): bool {
    return !empty($record['confirm_fallback']) || !isset(Packages::profiles()[$record['manifest']['profile']]);
  }

  /**
   * Rechecks grants for cached forms.
   */
  private static function allowed(MediaInterface $media): bool {
    return \Drupal::currentUser()->hasPermission('assemble 3d scenes')
      && $media->get(Packages::FIELD)->access('view') && $media->get(Packages::FIELD)->access('edit')
      && ($media->isNew() ? \Drupal::entityTypeManager()->getAccessControlHandler('media')->createAccess('model_scene') : $media->access('update'));
  }

  /**
   * Validates the exact preview again before Drupal validates the Media item.
   */
  public static function validate(array &$form, FormStateInterface $state): void {
    /** @var \Drupal\Core\Entity\EntityFormInterface $editor */
    $editor = $state->getFormObject();
    /** @var \Drupal\media\MediaInterface $media */
    $media = $editor->getEntity();
    $description = trim((string) $state->getValue('scene_description'));
    if (!self::allowed($media)) {
      $state->setErrorByName('scene_description', t('You no longer have permission to edit this scene.'));
      return;
    }
    if (!empty(\Drupal::request()->files->get('files')['scene_zip']) || $state->getValue('scene_models')) {
      $state->setErrorByName('scene_zip', t('Preview the replacement before saving.'));
      return;
    }
    try {
      $token = $state->getValue('scene_review');
      if (!is_string($token) || !preg_match('/^[a-f0-9]{48}$/D', $token)) {
        throw new \RuntimeException('Preview the parts again.');
      }
      $record = Delivery::review($token);
      Packages::verify($record);
      if ($record['uuid'] !== $media->uuid()) {
        throw new \RuntimeException('Preview the parts again.');
      }
      $state->set('scene_token', $token);
      $raw = $state->getValue('scene_manifest');
      if (!is_string($raw) || strlen($raw) > 1048576 || !is_array($manifest = json_decode($raw, TRUE, 32))) {
        throw new \RuntimeException('Check your scene settings.');
      }
      Manifest::validate($manifest, $record['files'], Packages::profiles());
      // Preserve the editor's validated changes when another widget fails.
      $record['confirm_fallback'] = self::confirmFallback($record);
      $record['manifest'] = $manifest;
      $view = Delivery::viewer($media, $record, $token);
      $form['parts']['viewer']['scene']['#attributes'] = $view['scene']['#attributes'];
      if (self::confirmFallback($record) && !$state->getValue('scene_fallback')) {
        $state->setErrorByName('scene_fallback', t('Confirm the change of interaction profile before saving.'));
      }
      if (isset($record['replacement']) && !$state->getValue('scene_replace')) {
        $state->setErrorByName('scene_replace', t('Review the replacement before saving.'));
      }
      if (!$description) {
        $state->setErrorByName('scene_description', t('Describe the model before saving.'));
      }
      if ($state->getErrors()) {
        return;
      }
      $lock = 'models_3d_scene.' . $media->uuid();
      if (!\Drupal::lock()->acquire($lock, 240)) {
        throw new \RuntimeException('This scene is being saved. Wait for the save to finish and reload it.');
      }
      // Keep the lock across validation and storage. Drupal releases it on
      // request shutdown even if validation fails or a save is interrupted.
      Delivery::review($token, TRUE);
      if (mb_strlen($description) > 4000) {
        $state->setErrorByName('scene_description', t('Use up to 4,000 characters.'));
        return;
      }
      $file = Packages::commit($media, $record, $manifest, $description);
      Delivery::review($token, TRUE);
      $state->setValue(Packages::FIELD, [['target_id' => $file->id(), 'description' => $description]]);
    }
    catch (NotFoundHttpException) {
      unset($form['parts'], $form['scene_manifest'], $form['scene_review'], $form['scene_description']);
      $form['actions']['submit']['#access'] = FALSE;
      $state->setErrorByName('scene_zip', t('This preview expired, the scene changed or access was withdrawn. Reopen the scene to review the latest version.'));
    }
    catch (\RuntimeException $error) {
      $state->setErrorByName('scene_manifest', t('Could not save this scene. @reason', [
        '@reason' => $error->getMessage() ?: t('Reopen the editor and review the parts again.'),
      ]));
    }
  }

  /**
   * Invalidates a used preview after a successful save.
   */
  public static function finish(array &$form, FormStateInterface $state): void {
    \Drupal::service('tempstore.private')->get('models_3d_scene')->delete($state->get('scene_token'));
  }

}
