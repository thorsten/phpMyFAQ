#!/bin/sh

#
# For creating a release artifact run:
#
#   ./scripts/prepare-release-artifacts.sh x.y.z
#
# The script will download the source code from branch and
# it will create the 2 packages plus their MD5 hashes.
#
# This Source Code Form is subject to the terms of the Mozilla Public License,
# v. 2.0. If a copy of the MPL was not distributed with this file, You can
# obtain one at https://mozilla.org/MPL/2.0/.
#
# @package   phpMyFAQ
# @author    Matteo Scaramuccia <matteo@scaramuccia.com>
# @author    Thorsten Rinne <thorsten@phpmyfaq.de>
# @author    Rene Treffer <treffer+phpmyfaq@measite.de>
# @author    David Soria Parra <dsp@php.net>
# @author    Florian Anderiasch <florian@phpmyfaq.de>
# @copyright 2008-2026 phpMyFAQ Team
# @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
# @link      https://www.phpmyfaq.de
# @version   2008-09-10
#

set -eu

# shellcheck disable=SC3040
if (set -o pipefail 2>/dev/null); then
    set -o pipefail
fi
IFS=$(printf ' \t\n')

# shellcheck disable=SC1007
SCRIPT_DIR=$(CDPATH= cd -- "$(dirname "$0")" && pwd)
# shellcheck disable=SC1007
REPO_ROOT=$(CDPATH= cd -- "${SCRIPT_DIR}/.." && pwd)
ORIGINAL_DIR=$(pwd)
cd "${REPO_ROOT}" || exit 1

if [ "$#" -gt 1 ]; then
    printf 'Usage: %s [version]\n' "$0" >&2
    exit 1
fi

: "${PHP_BIN:=php}"
: "${VERSION:=${1:-$(php "${REPO_ROOT}/scripts/get-version.php")}}"
: "${PMF_PACKAGE_FOLDER:=phpmyfaq-${VERSION}}"

if command -v md5sum >/dev/null 2>&1; then
    : "${MD5BIN:=md5sum}"
elif command -v md5 >/dev/null 2>&1; then
    : "${MD5BIN:=md5 -r}"
else
    : "${MD5BIN:=}"
fi

BUILD_DIR="${REPO_ROOT}/build"
CHECKOUT_DIR="${BUILD_DIR}/checkout/${PMF_PACKAGE_FOLDER}"
PACKAGE_DIR="${BUILD_DIR}/package/${PMF_PACKAGE_FOLDER}"
RELEASE_DIR="${BUILD_DIR}/release/${VERSION}"
ARTIFACT_TAR="${RELEASE_DIR}/phpMyFAQ-${VERSION}.tar.gz"
ARTIFACT_ZIP="${RELEASE_DIR}/phpMyFAQ-${VERSION}.zip"
HASH_MANIFEST="${RELEASE_DIR}/hashes-${VERSION}.json"
ARTIFACT_MANIFEST="${RELEASE_DIR}/ARTIFACTS.txt"
SBOM_PHP="${RELEASE_DIR}/phpMyFAQ-${VERSION}.php.sbom.cdx.json"
SBOM_JS="${RELEASE_DIR}/phpMyFAQ-${VERSION}.js.sbom.cdx.json"
SBOM_COMBINED="${RELEASE_DIR}/phpMyFAQ-${VERSION}.sbom.cdx.json"
TCPDF_PATH="${CHECKOUT_DIR}/phpmyfaq/src/libs/tecnickcom/tcpdf"

log() {
    printf '\n[%s] %s\n' "$(date '+%H:%M:%S')" "$*"
}

warn() {
    printf '\n[WARN] %s\n' "$*" >&2
}

fail() {
    printf '\n[ERROR] %s\n' "$*" >&2
    exit 1
}

cleanup() {
    cd "${ORIGINAL_DIR}" || true
    if [ "${KEEP_BUILD:-0}" = "1" ]; then
        warn "KEEP_BUILD=1 set; leaving ${BUILD_DIR} in place"
        return
    fi
    if [ -d "${BUILD_DIR}/checkout" ] || [ -d "${BUILD_DIR}/package" ]; then
        rm -rf "${BUILD_DIR}/checkout" "${BUILD_DIR}/package"
        log "Removed intermediate build directories"
    fi
}

trap cleanup EXIT

require_command() {
    command -v "$1" >/dev/null 2>&1 || fail "Required command '$1' not found in PATH"
}

check_prerequisites() {
    for cmd in git composer pnpm tar zip "${PHP_BIN}"; do
        require_command "$cmd"
    done

    if ! git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
        fail "This script must be run inside a git repository"
    fi
}

prepare_directories() {
    log "Preparing release workspace under ${BUILD_DIR}"
    rm -rf "${CHECKOUT_DIR}" "${PACKAGE_DIR}" "${RELEASE_DIR}"
    mkdir -p "${CHECKOUT_DIR}" "${PACKAGE_DIR}" "${RELEASE_DIR}"
}

checkout_sources() {
    log "Checking out current git index into ${CHECKOUT_DIR}"
    git checkout-index -f -a --prefix="${CHECKOUT_DIR}/"
}

# A shipped database.php makes the installer refuse to run on a fresh installation.
verify_no_database_configuration() {
    log "Verifying that no database configuration is part of the sources"
    for config_file in \
        "${CHECKOUT_DIR}"/phpmyfaq/content/core/config/database.php \
        "${CHECKOUT_DIR}"/phpmyfaq/config/database.php \
        "${CHECKOUT_DIR}"/phpmyfaq/multisite/*/database.php; do
        if [ -f "${config_file}" ]; then
            fail "Database configuration must not be packaged: ${config_file}"
        fi
    done
}

install_php_dependencies() {
    log "Installing PHP dependencies"
    (
        cd "${CHECKOUT_DIR}" &&
            COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --prefer-dist --no-progress --no-interaction
    )
}

install_js_dependencies() {
    log "Installing Node.js dependencies"
    (cd "${CHECKOUT_DIR}" && pnpm install --frozen-lockfile)
}

build_frontend() {
    log "Building frontend assets"
    (cd "${CHECKOUT_DIR}" && pnpm build:prod)
}

strip_sourcemaps() {
    log "Removing JavaScript source maps from built assets"
    find "${CHECKOUT_DIR}/phpmyfaq/assets/public" -name '*.map' -type f -delete
}

strip_tcpdf_assets() {
    if [ -d "${TCPDF_PATH}" ]; then
        log "Removing TCPDF development leftovers"
        rm -rf "${TCPDF_PATH}/examples" "${TCPDF_PATH}/test" \
            "${CHECKOUT_DIR}/phpmyfaq/src/libs/tecnickcom/tc-lib-pdf-font/util" \
            "${CHECKOUT_DIR}/phpmyfaq/src/libs/tecnickcom/tc-lib-pdf-font/target"
    else
        warn "TCPDF path ${TCPDF_PATH} not found; skipping cleanup"
    fi
}

generate_hash_manifest() {
    log "Generating hash manifest"
    (cd "${CHECKOUT_DIR}" && "${PHP_BIN}" scripts/createHashes.php > "${HASH_MANIFEST}")
}

# Command line tools shipped next to the phpmyfaq/ web root: the console, the
# queue worker and the task scheduler all expect ../phpmyfaq relative to bin/.
PACKAGED_BIN_SCRIPTS="console worker.php scheduler.php"

stage_for_packaging() {
    log "Staging phpMyFAQ payload"
    rm -rf "${PACKAGE_DIR}/phpmyfaq" "${PACKAGE_DIR}/bin"
    mv "${CHECKOUT_DIR}/phpmyfaq" "${PACKAGE_DIR}/phpmyfaq"
    mkdir -p "${PACKAGE_DIR}/bin"
    for script in ${PACKAGED_BIN_SCRIPTS}; do
        cp "${CHECKOUT_DIR}/bin/${script}" "${PACKAGE_DIR}/bin/${script}"
        chmod 0755 "${PACKAGE_DIR}/bin/${script}"
    done
}

create_packages() {
    log "Creating release archives in ${RELEASE_DIR}"
    tar czf "${ARTIFACT_TAR}" -C "${PACKAGE_DIR}" phpmyfaq bin
    (cd "${PACKAGE_DIR}" && zip -rq "${ARTIFACT_ZIP}" phpmyfaq bin)
}

generate_sboms() {
    log "Generating CycloneDX SBOMs"
    VERSION="${VERSION}" "${SCRIPT_DIR}/generate-sbom.sh" "${CHECKOUT_DIR}" "${RELEASE_DIR}"
}

write_checksums() {
    log "Creating checksum files"

    SHA256_CMD=""
    if command -v sha256sum >/dev/null 2>&1; then
        SHA256_CMD="sha256sum"
    elif command -v shasum >/dev/null 2>&1; then
        SHA256_CMD="shasum -a 256"
    else
        warn "No SHA256 tool found; skipping .sha256 files"
    fi

    # Hash by bare filename from inside the artifact's directory so the
    # checksum files stay verifiable via `sha256sum -c` next to the download
    # and don't leak the local build path.
    for artifact in "${ARTIFACT_TAR}" "${ARTIFACT_ZIP}"; do
        artifact_dir=$(dirname "${artifact}")
        artifact_name=$(basename "${artifact}")
        (cd "${artifact_dir}" && ${MD5BIN} "${artifact_name}" > "${artifact_name}.md5")
        if [ -n "${SHA256_CMD}" ]; then
            (cd "${artifact_dir}" && ${SHA256_CMD} "${artifact_name}" > "${artifact_name}.sha256")
        fi
    done
}

write_manifest() {
    cat > "${ARTIFACT_MANIFEST}" <<EOF
Release artifact layout for phpMyFAQ ${VERSION}

Directory:
${RELEASE_DIR}

Artifacts:
- $(basename "${ARTIFACT_ZIP}")
- $(basename "${ARTIFACT_TAR}")
- $(basename "${HASH_MANIFEST}")
- $(basename "${SBOM_PHP}")
- $(basename "${SBOM_JS}")
- $(basename "${SBOM_COMBINED}")

Reserved for signing phase:
- SHA256SUMS
- SHA256SUMS.asc
- $(basename "${ARTIFACT_ZIP}").asc
- $(basename "${ARTIFACT_TAR}").asc
- $(basename "${SBOM_PHP}").asc
- $(basename "${SBOM_JS}").asc
- $(basename "${SBOM_COMBINED}").asc
EOF
}

main() {
    check_prerequisites
    prepare_directories
    checkout_sources
    verify_no_database_configuration
    install_php_dependencies
    install_js_dependencies
    build_frontend
    strip_sourcemaps
    strip_tcpdf_assets
    generate_hash_manifest
    stage_for_packaging
    create_packages
    generate_sboms
    write_checksums
    write_manifest

    log "Prepared release artifacts:"
    printf ' - %s\n' \
        "${ARTIFACT_TAR}" \
        "${ARTIFACT_ZIP}" \
        "${HASH_MANIFEST}" \
        "${SBOM_PHP}" \
        "${SBOM_JS}" \
        "${SBOM_COMBINED}" \
        "${ARTIFACT_MANIFEST}"
}

main
