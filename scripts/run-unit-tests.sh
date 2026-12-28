#!/bin/sh
# Runs isolated unit tests without a Drupal root.
set -eu
root=$(CDPATH= cd -- "$(dirname "$0")/.." && pwd)
phpunit=${PHPUNIT:-}
if [ -z "$phpunit" ]; then
  for candidate in "$root/vendor/bin/phpunit" /tmp/models-3d-tools/vendor/bin/phpunit /tmp/drupal-models-3d/vendor/bin/phpunit /tmp/drupal11-models-3d/vendor/bin/phpunit /tmp/drupal10-models-3d/vendor/bin/phpunit; do
    if [ -x "$candidate" ]; then
      phpunit=$candidate
      break
    fi
  done
fi
if [ -z "$phpunit" ]; then
  echo "Install PHPUnit or set PHPUNIT to its path." >&2
  exit 1
fi
exec "$phpunit" --configuration "$root/scripts/phpunit-unit.xml" "$@"
