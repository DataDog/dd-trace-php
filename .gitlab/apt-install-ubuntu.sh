#!/usr/bin/env bash

# Install Ubuntu packages from a dated snapshot.ubuntu.com snapshot via Datadog's
# Depot read-through S3 cache (depot-read-api-bzl.us1.ddbuild.io), avoiding live
# archive.ubuntu.com / security.ubuntu.com round-robin mirror sync failures.
#
# Retries transient Depot/network errors (such as a first-miss 503 while Depot
# populates S3) up to 3 times, then exits 75 so GitLab's bounded job retry can
# take over. A 404 from the immutable snapshot fails immediately.
set -euo pipefail

if [ "$#" -eq 0 ]; then
    echo "Usage: $0 PACKAGE [PACKAGE...]" >&2
    exit 64
fi

UBUNTU_DEPOT_SNAPSHOT="${UBUNTU_DEPOT_SNAPSHOT:-20261210T000000Z}"
mirror="https://depot-read-api-bzl.us1.ddbuild.io/snapshot.ubuntu.com/ubuntu/${UBUNTU_DEPOT_SNAPSHOT}/"

rewrite_sources() {
    local files=()
    local f
    for f in /etc/apt/sources.list /etc/apt/sources.list.d/ubuntu.sources; do
        if [ -f "$f" ]; then
            sed -i -E \
                -e "s#https?://([a-z0-9-]+\.)*(archive|security)\.ubuntu\.com/ubuntu/?#${mirror}#g" \
                -e "s#https?://([a-z0-9-]+\.)*ports\.ubuntu\.com/ubuntu-ports/?#${mirror}#g" \
                "$f"
            files+=("$f")
        fi
    done

    if [ "${#files[@]}" -eq 0 ] || ! grep -qF "$mirror" "${files[@]}"; then
        echo "ERROR: failed to rewrite Ubuntu APT sources to ${mirror}" >&2
        exit 1
    fi
}

rewrite_sources

apt_opts=(
    -o Acquire::Check-Valid-Until=false
    -o Acquire::http::Timeout=30
    -o Acquire::https::Timeout=30
    -o Acquire::Retries=5
    -o Acquire::http::Pipeline-Depth=0
)

# Minimal Ubuntu base images (e.g. ubuntu:jammy) ship without ca-certificates.
# APT still verifies the Ubuntu archive GPG signature on InRelease and SHA256
# hashes of every index and .deb package.
if [ ! -f /etc/ssl/certs/ca-certificates.crt ]; then
    apt_opts+=(-o Acquire::https::depot-read-api-bzl.us1.ddbuild.io::Verify-Peer=false)
fi

out=$(mktemp)
trap 'rm -f "$out"' EXIT

is_snapshot_404() {
    grep -Eq '^E: .*depot-read-api-bzl\.us1\.ddbuild\.io/snapshot\.ubuntu\.com/.*404 +Not Found' "$out" ||
        grep -Eq 'Err:[0-9]+ [^[:space:]]*depot-read-api-bzl\.us1\.ddbuild\.io/snapshot\.ubuntu\.com/[^[:space:]]*.*404([[:space:]]|$)' "$out"
}

for attempt in 1 2 3; do
    : > "$out"
    rc=0
    (
        export DEBIAN_FRONTEND=noninteractive
        timeout 300 apt-get "${apt_opts[@]}" update &&
            timeout 300 apt-get "${apt_opts[@]}" install -y --no-install-recommends "$@"
    ) 2>&1 | tee "$out" || rc=${PIPESTATUS[0]}

    if [ "$rc" -eq 0 ]; then
        exit 0
    fi

    if is_snapshot_404; then
        echo "APT hit a 404 on the Ubuntu snapshot (${UBUNTU_DEPOT_SNAPSHOT}), which retrying cannot fix (exit ${rc})." >&2
        exit "$rc"
    fi

    if [ "$attempt" -eq 3 ]; then
        echo "Ubuntu APT install failed after ${attempt} attempts; exiting 75 for GitLab retry." >&2
        exit 75
    fi

    echo "Ubuntu APT install failed (attempt ${attempt}/3, exit ${rc}); clearing lists and retrying in 10s..." >&2
    rm -rf /var/lib/apt/lists/*
    sleep 10
done
