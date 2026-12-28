#!/bin/sh
# Installs a local Drupal site that contains 3D Models, a Layout Builder
# node and a Media view. Usage:
#   scripts/prepare-drupal.sh /tmp/drupal11-models-3d
set -eu
root=$(CDPATH= cd -- "$(dirname "$0")/.." && pwd)
site=${1:?Usage: scripts/prepare-drupal.sh /path/to/drupal}
web="$site/web"
if test ! -f "$web/index.php"; then
  echo "No Drupal document root at $web" >&2
  exit 1
fi
mkdir -p "$web/modules/contrib"
ln -sfn "$root" "$web/modules/contrib/models_3d"
cd "$site"
if test -x vendor/bin/drush && vendor/bin/drush --version >/dev/null 2>&1; then
  drush=vendor/bin/drush
elif test -x vendor/bin/dr; then
  drush=vendor/bin/dr
else
  echo "Drush is missing in $site" >&2
  exit 1
fi
if test ! -f "$web/sites/default/settings.php"; then
  "$drush" site:install standard \
    --db-url="sqlite://localhost/$site/drupal.sqlite" \
    --account-name=admin \
    --account-pass=admin \
    --site-name="3D Models lab" \
    --yes
fi
"$drush" en models_3d layout_builder layout_discovery views_ui field_ui media media_library node -y
"$drush" php:script "$root/scripts/seed-drupal.php"
"$drush" cr
echo "Prepared $site"
echo "Start: php -S 127.0.0.1:8888 -t $web $web/.ht.router.php"
echo "DRUPAL_BASE_URL=http://127.0.0.1:8888 DRUPAL_USER=admin DRUPAL_PASS=admin"
