#!/bin/sh
# Runs isolated unit tests without a Drupal root.
set -eu
root=$(CDPATH= cd -- "$(dirname "$0")/.." && pwd)
phpunit=${PHPUNIT:-"$root/vendor/bin/phpunit"}
if [ ! -x "$phpunit" ]; then
  echo "Install PHPUnit locally or set PHPUNIT to its executable path." >&2
  exit 1
fi
exec "$phpunit" --configuration "$root/scripts/phpunit-unit.xml" "$@"
