#!/usr/bin/env bash

# Install Ubuntu packages from a dated snapshot.ubuntu.com snapshot via Datadog's
# Depot read-through cache (depot-read-api-bzl.us1.ddbuild.io).
set -euo pipefail

if [ "$#" -eq 0 ]; then
    echo "Usage: $0 PACKAGE [PACKAGE...]" >&2
    exit 64
fi

UBUNTU_DEPOT_SNAPSHOT="${UBUNTU_DEPOT_SNAPSHOT:-20261210T000000Z}"
mirror="https://depot-read-api-bzl.us1.ddbuild.io/snapshot.ubuntu.com/ubuntu/${UBUNTU_DEPOT_SNAPSHOT}/"

files=()
for f in /etc/apt/sources.list /etc/apt/sources.list.d/ubuntu.sources; do
    [ -f "$f" ] || continue
    sed -i -E \
        -e "s#https?://([a-z0-9-]+\.)*(archive|security)\.ubuntu\.com/ubuntu/?#${mirror}#g" \
        -e "s#https?://([a-z0-9-]+\.)*ports\.ubuntu\.com/ubuntu-ports/?#${mirror}#g" \
        "$f"
    files+=("$f")
done

if [ "${#files[@]}" -eq 0 ] || ! grep -qF "$mirror" "${files[@]}"; then
    echo "ERROR: failed to rewrite Ubuntu APT sources to ${mirror}" >&2
    exit 1
fi

apt_opts=(
    -o Acquire::Check-Valid-Until=false
    -o Acquire::http::Timeout=120
    -o Acquire::https::Timeout=120
    -o Acquire::Retries=5
)
# Minimal Ubuntu images (e.g. ubuntu:jammy) lack ca-certificates; such jobs pass a bundle via APT_CA_BUNDLE.
if [ ! -f /etc/ssl/certs/ca-certificates.crt ]; then
    if [ ! -f "${APT_CA_BUNDLE:-}" ]; then
        echo "ERROR: no system CA bundle; set APT_CA_BUNDLE to a CA bundle file" >&2
        exit 1
    fi
    apt_opts+=(-o "Acquire::https::CAInfo=${APT_CA_BUNDLE}")
fi

export DEBIAN_FRONTEND=noninteractive
runner="$(dirname -- "$0")/run-with-retryable-download.sh"
"$runner" timeout 900 apt-get "${apt_opts[@]}" update || exit $?
"$runner" timeout 900 apt-get "${apt_opts[@]}" install -y --no-install-recommends "$@" || exit $?
