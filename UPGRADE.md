# Upgrade to 3D Models 2.0

Test on a copy of your site first. Back up the database, exported
configuration, code, private files and any dedicated scene directory
together. Keep the previous viewer build with the backup.

## Choose your path

- If you use only model fields or standard scenes, update the package
  and [rebuild the viewer](README.md#install). Existing placements keep
  their Media references. You can enable 3D Interactions later.
- If **3D Anatomy** is installed, complete the two steps below. The
  [3D Interactions](modules/models_3d_interactions/README.md) submodule
  replaces it. Drupal must uninstall the old extension while its code
  is still available. An ordinary cache rebuild cannot do that.
- If you use [3D Model Generation](modules/models_3d_generation/README.md)
  with a direct provider, set its [resource names](modules/models_3d_generation/README.md#service-contract)
  in deployment settings before testing. Use the exact three path components
  from the existing service. Incomplete direct settings leave requests
  disabled. Finish outstanding jobs before switching versions.

## 1. Stage existing profiles on version 1.1

Download [the upgrade script](https://git.drupalcode.org/project/models_3d/-/blob/2.0.0/scripts/upgrade-profiles.php)
from the 2.0.0 source and keep a reviewed copy outside the web root.
The examples assume a Composer project with a web directory. Adjust the
script and module paths for your installation.

Record the roles allowed to approve profiles and any site-specific
configuration overrides. Use maintenance mode and stop other writes,
including queue workers and scheduled imports. With version 1.1 running,
execute these commands one at a time.

```sh
vendor/bin/drush php:script /private/upgrade-profiles.php
vendor/bin/drush pm:uninstall models_3d_anatomy -y
```

Before uninstalling, check that the staged count matches the approved
profiles. Stop if the count differs or the script reports an error.
Do not uninstall 3D Model Scenes or delete Media. The script stages the
stored approvals in the site database. If a deployment supplies profiles
through settings overrides, convert those separately and check the active
list before reopening the site.

## 2. Restore on version 2.0

Update the package and build the local viewer. Check configuration
management before running an import. Replace references to the retired
module in configuration splits and ignore rules. The new settings object
is `models_3d_interactions.settings`. Keep private profile data separate
from shared configuration where required.

```sh
composer require drupal/models_3d:^2.0 --with-dependencies
npm --prefix web/modules/contrib/models_3d ci --ignore-scripts
npm --prefix web/modules/contrib/models_3d run build
vendor/bin/drush updatedb -y
vendor/bin/drush en models_3d_interactions -y
vendor/bin/drush php:script /private/upgrade-profiles.php
vendor/bin/drush cr
```

Restore before approving new profiles. The script validates the converted
inventories, keeps the optional detail associations and generation choices,
and updates matching scene references. It leaves Media IDs, revisions,
source ZIPs and geometry unchanged. It refuses to overwrite existing
approvals. Review **Approve 3D interaction profiles** for the intended
roles. No role receives the permission automatically.

Open **Configuration → Media → 3D interaction profiles** and compare the
titles, digests and detail selections with the backup. Check the
[profile guide](modules/models_3d_interactions/PROFILES.md) to customize
the default interface text. Test an existing placement and a fresh upload
as an editor. Check both an allowed viewer and a signed-out visitor.
Verify export controls separately. When importing an older portable
export, check the selected interaction under **Viewer** before saving.

Reconcile and export the final site configuration before reenabling writes.
If any step fails, restore the matching backup as a unit before reopening
the site. Reverting code alone leaves Drupal with the wrong extension list.
