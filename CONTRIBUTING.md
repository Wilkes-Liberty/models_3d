# Contributing to 3D Models

Development takes place on [GitHub](https://github.com/Wilkes-Liberty/models_3d).
Maintainers mirror the development branch and release tags to Drupal.org
for packaging.

Search the [Drupal.org issue queue](https://git.drupalcode.org/project/models_3d/-/work_items)
before reporting a bug or proposing a feature. Include the Drupal, PHP and
module versions, steps to reproduce and the expected result. Report suspected
vulnerabilities privately through the project's confidential reporting link.
Keep credentials, user data and private site details out of reports.

## Submit a change

1. Start from the latest `2.x` and use a topic branch referencing the issue.
2. Follow [Drupal coding standards](https://www.drupal.org/docs/develop/standards).
   Cover changed behavior with a regression test. Check permissions, cache
   invalidation and keyboard access where relevant.
3. From a Drupal development installation with Coder and core-dev, run
   the following checks with the test database and base URL configured.

   ```sh
   module=web/modules/contrib/models_3d
   vendor/bin/phpcs --standard=Drupal,DrupalPractice --extensions=php,module,inc,install,test,profile,theme,yml "$module"
   vendor/bin/phpunit -c web/core/phpunit.xml.dist "$module/tests/src"
   vendor/bin/phpunit -c web/core/phpunit.xml.dist "$module/modules"
   npm --prefix "$module" test
   VERIFY_OFFLINE=1 npm --prefix "$module" run verify-assets
   npm --prefix "$module/tests/playwright" ci
   npm --prefix "$module/tests/playwright" test
   ```

4. Open a pull request against `2.x`. Link the Drupal.org issue, explain
   the change and record what you tested. Include upgrade steps for changes
   to saved configuration. Drupal.org runs the full module pipeline.

## Check that scene features are reusable

Before adding a shared feature, describe two unrelated uses and exercise
both with independent fixtures. Vary the file format and part count. Keep
part labels, expected filenames, inventories, service URLs and domain
rules in content or a separately enabled provider. Check that the shared
feature works with that provider absent. Keep existing selections usable
on upgrade and verify the standard viewer with the feature disabled.

The viewer build runs the scene browser tests against the local assets.
Run them independently after building the assets and installing test
dependencies.

```sh
tests/playwright/node_modules/.bin/playwright install chromium --only-shell
npm --prefix tests/playwright run test:scenes
```

For visitor tools, verify pointer and keyboard input, visible changes,
undo and reset. Close the preview and confirm that the saved scene is
unchanged. Include the results with the review.

## Verification and mirroring

GitHub handles pull request review and repository policy. Drupal.org runs
the module tests and coding standards checks. For a pull request, link
the Drupal.org pipeline for the same commit or record which checks remain
outstanding. A passing run on an earlier commit does not cover a new change.

After an approved merge, fetch both branches and check for divergence.
Push the reviewed commit to Drupal.org only if the update is a fast-forward.
Confirm both branch tips match and inspect the Drupal.org pipeline for
that revision before packaging. Publish release tags separately.
