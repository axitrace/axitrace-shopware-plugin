#!/usr/bin/env bash
# Build the AxiTrace Shopware 6 plugin distribution ZIP.
# Produces:
#   landing-page/public/downloads/axitrace-shopware-plugin-latest.zip
#   landing-page/public/downloads/axitrace-shopware-plugin-latest.zip.sha256
#
# ZIP structure (extracts to AxitraceShopware6/):
#   AxitraceShopware6/composer.json
#   AxitraceShopware6/src/...
#   AxitraceShopware6/README.md
#   AxitraceShopware6/LICENSE.md
#   AxitraceShopware6/CHANGELOG.md
#
# Excluded: composer.lock, vendor/, .git/, tests/, .github/, scripts/, phpunit.xml, .gitignore, .idea/
set -euo pipefail

PLUGIN_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
REPO_ROOT="$(cd "${PLUGIN_DIR}/.." && pwd)"
# AXITRACE_DOWNLOADS_DIR builds the archive elsewhere (e.g. to validate a release
# before it is published on the landing page).
DOWNLOADS_DIR="${AXITRACE_DOWNLOADS_DIR:-${REPO_ROOT}/landing-page/public/downloads}"
TMP_DIR="$(mktemp -d)"
STAGING="${TMP_DIR}/AxitraceShopware6"

mkdir -p "${STAGING}"
mkdir -p "${DOWNLOADS_DIR}"

# Copy plugin files into the staging directory, excluding dev artifacts.
rsync -a \
    --exclude='vendor/' \
    --exclude='composer.lock' \
    --exclude='tests/' \
    --exclude='.git/' \
    --exclude='.git' \
    --exclude='.phpunit.result.cache' \
    --exclude='.phpunit.cache/' \
    --exclude='.github/' \
    --exclude='scripts/' \
    --exclude='phpunit.xml' \
    --exclude='.gitignore' \
    --exclude='.idea/' \
    --exclude='*.swp' \
    --exclude='*.swo' \
    --exclude='.DS_Store' \
    "${PLUGIN_DIR}/" "${STAGING}/"

# The built web SDK for the shop-domain relay (`/?<param>=l`), so a shop whose
# visitors block stat.axitrace.com still loads the SDK from its own domain. The
# plugin never downloads code at runtime: the file ships inside the ZIP only
# (web-sdk/ is the single source of the SDK).
SDK_MIN="${REPO_ROOT}/web-sdk/velitrack-sdk.min.js"
[ -s "${SDK_MIN}" ] || { echo "build-zip: ${SDK_MIN} is missing - run: cd web-sdk && npm run build" >&2; exit 1; }
SDK_VERSION="$(python3 -c 'import json,sys;print(json.load(open(sys.argv[1]))["version"])' "${REPO_ROOT}/web-sdk/package.json")"
grep -q "\"${SDK_VERSION}\"" "${SDK_MIN}" || { echo "build-zip: velitrack-sdk.min.js is not the ${SDK_VERSION} build - run: cd web-sdk && npm run build" >&2; exit 1; }
mkdir -p "${STAGING}/src/Resources/relay"
cp "${SDK_MIN}" "${STAGING}/src/Resources/relay/sdk.min.js"

# Produce the ZIP from the parent of the staging directory so paths inside the
# archive begin with AxitraceShopware6/...
# Remove any previous archive first: `zip -r` UPDATES an existing archive in
# place and never deletes entries missing from the input, so files removed from
# the plugin tree would otherwise ship forever (a stale
# src/DependencyInjection/services.xml persisted this way until 2026-08-13).
rm -f "${DOWNLOADS_DIR}/axitrace-shopware-plugin-latest.zip"
( cd "${TMP_DIR}" && zip -r -X -q "${DOWNLOADS_DIR}/axitrace-shopware-plugin-latest.zip" "AxitraceShopware6" )

# SHA-256 checksum file (matches `shasum -a 256` output format).
( cd "${DOWNLOADS_DIR}" && shasum -a 256 "axitrace-shopware-plugin-latest.zip" > "axitrace-shopware-plugin-latest.zip.sha256" )

# Report
ZIP_PATH="${DOWNLOADS_DIR}/axitrace-shopware-plugin-latest.zip"
SHA_PATH="${DOWNLOADS_DIR}/axitrace-shopware-plugin-latest.zip.sha256"
echo "Built: ${ZIP_PATH}"
echo "Size:  $(du -h "${ZIP_PATH}" | cut -f1)"
echo "SHA-256: $(cat "${SHA_PATH}")"

# Cleanup
rm -rf "${TMP_DIR}"
