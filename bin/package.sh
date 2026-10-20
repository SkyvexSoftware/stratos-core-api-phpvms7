#!/usr/bin/env bash
# Build the release zip. Run it from anywhere; it packages HEAD, so commit first.
set -euo pipefail

cd "$(dirname "$0")/.."
mkdir -p dist
rm -f dist/StratosCore-v1.0.0.zip

git archive --format=zip --prefix=StratosCore/ -o dist/StratosCore-v1.0.0.zip HEAD
zip -q -d dist/StratosCore-v1.0.0.zip 'StratosCore/Tests/*' 'StratosCore/phpunit.xml' 'StratosCore/bin/*' 'StratosCore/pint.json'

echo dist/StratosCore-v1.0.0.zip
