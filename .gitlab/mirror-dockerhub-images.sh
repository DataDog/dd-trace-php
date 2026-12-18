#!/usr/bin/env bash

# Copy Docker Hub images into a registry path laid out like Docker Hub, keeping
# their digests, so that DOCKER_MIRROR=<that path> serves the digests pinned in
# appsec/tests/integration/gradle/tag_mappings.gradle.
#
# Publishing dd-appsec-php-ci to Docker Hub rewrites the multi-arch index, so
# the index digest on Docker Hub (the one tests pin) differs from the one
# pushed to APPSEC_IMAGE_REPO. Copying the published index back is what makes
# the pinned digests available outside Docker Hub.
#
# Usage: mirror-dockerhub-images.sh DESTINATION IMAGE:TAG...
#   e.g. mirror-dockerhub-images.sh registry.ddbuild.io/ci/dd-trace-php/dockerhub \
#          datadog/dd-appsec-php-ci:php-8.3-release library/busybox:latest
#
# Images are read through CI's ECR pull-through cache of Docker Hub, by
# digest. The digest is looked up on Docker Hub with a HEAD request, which
# doesn't count against its pull rate limit; the cache may hold a stale tag.
# DOCKERHUB_SOURCE overrides where images are read from (e.g. docker.io).
set -euo pipefail

if [ "$#" -lt 2 ]; then
    echo "Usage: $0 DESTINATION IMAGE:TAG..." >&2
    exit 64
fi

destination=$1
shift
source=${DOCKERHUB_SOURCE:-669783387624.dkr.ecr.us-east-1.amazonaws.com/dockerhub}

dockerhub_digest() {
    local repo=$1 tag=$2 token
    token=$(curl -fsS --retry 3 \
        "https://auth.docker.io/token?service=registry.docker.io&scope=repository:$repo:pull" \
        | jq -r .token)
    curl -fsS --retry 3 --head \
        -H "Authorization: Bearer $token" \
        -H 'Accept: application/vnd.oci.image.index.v1+json' \
        -H 'Accept: application/vnd.docker.distribution.manifest.list.v2+json' \
        -H 'Accept: application/vnd.oci.image.manifest.v1+json' \
        -H 'Accept: application/vnd.docker.distribution.manifest.v2+json' \
        "https://registry-1.docker.io/v2/$repo/manifests/$tag" \
        | tr -d '\r' \
        | awk -F': ' 'tolower($1) == "docker-content-digest" { print $2 }'
}

failed=0
for image in "$@"; do
    repo=${image%:*}
    tag=${image##*:}
    digest=$(dockerhub_digest "$repo" "$tag") || digest=
    if ! [[ $digest =~ ^sha256:[0-9a-f]{64}$ ]]; then
        echo "Could not get the Docker Hub digest of $image" >&2
        failed=1
        continue
    fi

    # With a single source index, imagetools copies it byte for byte.
    target="$destination/$repo:$tag"
    if ! docker buildx imagetools create -t "$target" "$source/$repo@$digest"; then
        echo "Failed to copy $image ($digest) to $target" >&2
        failed=1
        continue
    fi

    copied=$(docker buildx imagetools inspect --format '{{json .Manifest.Digest}}' "$target" | jq -r .)
    if [ "$copied" != "$digest" ]; then
        echo "$target has digest $copied, expected $digest" >&2
        failed=1
        continue
    fi
    echo "Mirrored $image@$digest to $target"
done
exit "$failed"
