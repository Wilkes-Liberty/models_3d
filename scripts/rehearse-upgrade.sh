#!/bin/sh
# Rehearses enablement, double config export/import, uninstall and rollback
# from the published alpha tags on a Drupal site. Usage:
#   scripts/rehearse-upgrade.sh /tmp/drupal10-models-3d
set -eu
root=$(CDPATH= cd -- "$(dirname "$0")/.." && pwd)
site=${1:?Usage: scripts/rehearse-upgrade.sh /path/to/drupal}
web="$site/web"
module="$web/modules/contrib/models_3d"
if test -x "$site/vendor/bin/drush" && "$site/vendor/bin/drush" --version >/dev/null 2>&1; then
  drush="$site/vendor/bin/drush"
elif test -x "$site/vendor/bin/dr"; then
  drush="$site/vendor/bin/dr"
else
  echo "Drush is missing in $site" >&2
  exit 1
fi
work=$(mktemp -d)
cleanup() {
  rm -rf "$work"
}
trap cleanup EXIT
mkdir -p "$web/modules/contrib"

checkout_tag() {
  tag=$1
  dest="$work/$tag"
  if test ! -d "$dest/.git"; then
    git clone --quiet --no-checkout "$root" "$dest"
    git -C "$dest" checkout --quiet "$tag"
  fi
  ln -sfn "$dest" "$module"
}

export_twice() {
  label=$1
  first="$work/export-$label-a"
  second="$work/export-$label-b"
  mkdir -p "$first" "$second"
  "$drush" config:export --destination="$first" -y
  "$drush" config:import --source="$first" -y
  "$drush" config:export --destination="$second" -y
  diff -ru "$first" "$second"
}

install_site() {
  if test ! -f "$web/sites/default/settings.php"; then
    "$drush" site:install standard \
      --db-url="sqlite://localhost/$site/upgrade.sqlite" \
      --account-name=admin \
      --account-pass=admin \
      --site-name="3D Models upgrade" \
      --yes
  fi
}

echo "alpha1 enablement"
checkout_tag 1.0.0-alpha1
install_site
"$drush" en models_3d media node -y
"$drush" cr
export_twice alpha1
cp "$site/upgrade.sqlite" "$work/alpha1.sqlite"

echo "alpha2 upgrade"
checkout_tag 1.0.0-alpha2
"$drush" updatedb -y
"$drush" cr
export_twice alpha2
cp "$site/upgrade.sqlite" "$work/alpha2.sqlite"

echo "alpha3 upgrade"
checkout_tag 1.0.0-alpha3
"$drush" updatedb -y
"$drush" cr
export_twice alpha3
cp "$site/upgrade.sqlite" "$work/alpha3.sqlite"

echo "current tree"
ln -sfn "$root" "$module"
"$drush" updatedb -y
"$drush" cr
export_twice current
cp "$site/upgrade.sqlite" "$work/current.sqlite"

echo "uninstall"
"$drush" pmu models_3d_mcp models_3d_audit_chain models_3d_arcgis models_3d -y || \
  "$drush" pmu models_3d -y
"$drush" cr
"$drush" pm:list --status=enabled --filter=models_3d --format=list | grep -q . && {
  echo "models_3d is still enabled after uninstall" >&2
  exit 1
}

echo "rollback to alpha3 snapshot"
cp "$work/alpha3.sqlite" "$site/upgrade.sqlite"
checkout_tag 1.0.0-alpha3
"$drush" cr
"$drush" status --field=bootstrap | grep -q Successful
"$drush" pm:list --status=enabled --filter=models_3d --format=list | grep models_3d

echo "restore current tree"
ln -sfn "$root" "$module"
cp "$work/current.sqlite" "$site/upgrade.sqlite"
"$drush" cr
echo "Upgrade rehearsal passed"
