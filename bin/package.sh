#!/usr/bin/env bash
# Build the release zip for the version in StratosCore.php. It packages HEAD, so commit first.
set -euo pipefail

cd "$(dirname "$0")/.."
version="v$(sed -n "s/.*VERSION = '\(.*\)'.*/\1/p" StratosCore.php)"
zip="dist/StratosCore-$version.zip"

mkdir -p dist
rm -f "$zip"

git archive --format=zip --prefix=StratosCore/ -o "$zip" HEAD
zip -q -d "$zip" 'StratosCore/Tests/*' 'StratosCore/phpunit.xml' 'StratosCore/bin/*' 'StratosCore/pint.json' 'StratosCore/.github/*'

echo "$zip"
