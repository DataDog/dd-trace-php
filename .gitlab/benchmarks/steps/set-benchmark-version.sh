#!/usr/bin/env bash

set -euo pipefail

if [ "$#" -lt 1 ] || [ "$#" -gt 2 ]; then
  echo "Usage: $0 <source-directory> [git-directory]" >&2
  exit 1
fi

SRC_DIR=$1
GIT_DIR=${2:-$SRC_DIR}
VERSION_FILE="$SRC_DIR/VERSION"

if [ ! -f "$VERSION_FILE" ]; then
  echo "VERSION file not found: $VERSION_FILE" >&2
  exit 1
fi

# Strip whitespace and any existing SemVer build metadata (+...) before appending +dev.
base_version=$(tr -d '[:space:]' < "$VERSION_FILE")
base_version=${base_version%%+*}
if [ -z "$base_version" ]; then
  echo "VERSION file is empty: $VERSION_FILE" >&2
  exit 1
fi

# Use a fixed-length short SHA so baseline and candidate versions have equal length
# while uniquely identifying each benchmarked revision and its sidecar socket.
if sha=$(git -c safe.directory='*' -C "$GIT_DIR" rev-parse --verify --quiet HEAD 2>/dev/null) && [ -n "$sha" ]; then
  version="${base_version}+dev.${sha:0:12}"
else
  version="${base_version}+dev"
fi

printf '%s' "$version" > "$VERSION_FILE"
echo "Set benchmark version in $VERSION_FILE to $version"
