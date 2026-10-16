#!/usr/bin/env bash
# Drupal uses the host site's Composer autoloader: never bundle vendor/core.
# tests/ ships in the tarball per drupal.org packaging convention (T-104).
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
version="$(sed -nE "s/^version: '([^']+)'/\1/p" spamtroll.info.yml)"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo 'Invalid module version' >&2; exit 1; }
stage="$(mktemp -d "${TMPDIR:-/tmp}/spamtroll-drupal-release.XXXXXX")"
trap 'rm -rf "$stage"' EXIT
mkdir -p "$stage/spamtroll" build
for path in composer.json LICENSE README.md CHANGELOG.md spamtroll.module spamtroll.install spamtroll.*.yml config src tests; do
  cp -R "$path" "$stage/spamtroll/"
done
COPYFILE_DISABLE=1 tar -czf "build/spamtroll-drupal-${version}.tar.gz" -C "$stage" spamtroll
echo "Built build/spamtroll-drupal-${version}.tar.gz (install SDK in the Drupal project root)"
