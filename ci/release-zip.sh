#!/bin/sh
set -eu

VERSION=${1:?Usage: release-zip.sh <version> [output dir]}
OUT=$(cd "${2:-.}" && pwd)
MODULE_DIR=$(cd "$(dirname "$0")/.." && pwd)
BUILD=$(mktemp -d)
trap 'rm -rf "$BUILD"' EXIT

git -C "$MODULE_DIR" archive --format=tar --prefix=tmgmt_digitaltolk/ HEAD | tar -x -C "$BUILD"
printf "version: '%s'\n" "$VERSION" >> "$BUILD/tmgmt_digitaltolk/tmgmt_digitaltolk.info.yml"
rm -f "$OUT/tmgmt_digitaltolk-$VERSION.zip"
(cd "$BUILD" && zip -qrX "$OUT/tmgmt_digitaltolk-$VERSION.zip" tmgmt_digitaltolk)
echo "$OUT/tmgmt_digitaltolk-$VERSION.zip"
