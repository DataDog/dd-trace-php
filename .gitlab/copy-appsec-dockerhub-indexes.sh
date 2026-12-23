#!/usr/bin/env bash

# Copy the multi-arch indexes of datadog/dd-appsec-php-ci from Docker Hub into
# DESTINATION as <tag>-dockerhub, keeping their digests, so that the digests
# pinned in appsec/tests/integration/gradle/tag_mappings.gradle can be pulled
# from DESTINATION (-PappsecImageMirror=DESTINATION).
#
# Publishing to Docker Hub rewrites each index, so its digest there (the one
# tests pin) differs from the one pushed to APPSEC_IMAGE_REPO. The per-arch
# images it lists are the same, so with DESTINATION=APPSEC_IMAGE_REPO only the
# index itself is uploaded.
#
# Usage: copy-appsec-dockerhub-indexes.sh DESTINATION TAG...
#   e.g. copy-appsec-dockerhub-indexes.sh \
#          registry.ddbuild.io/ci/dd-trace-php/dd-appsec-php-ci php-8.3-release
#
# Indexes are read through CI's ECR pull-through cache of Docker Hub, by
# digest. The digest is looked up on Docker Hub with a HEAD request, which
# doesn't count against its pull rate limit; the cache may hold a stale tag.
# DOCKERHUB_SOURCE overrides where indexes are read from (e.g. docker.io).
set -euo pipefail

if [ "$#" -lt 2 ]; then
    echo "Usage: $0 DESTINATION TAG..." >&2
    exit 64
fi

repo=datadog/dd-appsec-php-ci
destination=$1
shift
source=${DOCKERHUB_SOURCE:-669783387624.dkr.ecr.us-east-1.amazonaws.com/dockerhub}

dockerhub_digest() {
    local tag=$1 token
    token=$(curl -fsS --retry 3 \
        "https://auth.docker.io/token?service=registry.docker.io&scope=repository:$repo:pull" \
        | jq -r .token)
    curl -fsS --retry 3 --head \
        -H "Authorization: Bearer $token" \
        -H 'Accept: application/vnd.oci.image.index.v1+json' \
        -H 'Accept: application/vnd.docker.distribution.manifest.list.v2+json' \
        "https://registry-1.docker.io/v2/$repo/manifests/$tag" \
        | tr -d '\r' \
        | awk -F': ' 'tolower($1) == "docker-content-digest" { print $2 }'
}

failed=0
for tag in "$@"; do
    digest=$(dockerhub_digest "$tag") || digest=
    if ! [[ $digest =~ ^sha256:[0-9a-f]{64}$ ]]; then
        echo "Could not get the Docker Hub digest of $repo:$tag" >&2
        failed=1
        continue
    fi

    # With a single source index, imagetools copies it byte for byte.
    target="$destination:$tag-dockerhub"
    if ! docker buildx imagetools create -t "$target" "$source/$repo@$digest"; then
        echo "Failed to copy $repo:$tag ($digest) to $target" >&2
        failed=1
        continue
    fi

    copied=$(docker buildx imagetools inspect --format '{{json .Manifest.Digest}}' "$target" | jq -r .)
    if [ "$copied" != "$digest" ]; then
        echo "$target has digest $copied, expected $digest" >&2
        failed=1
        continue
    fi
    echo "Copied $repo:$tag@$digest to $target"
done
exit "$failed"
