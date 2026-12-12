#!/bin/sh

set -e

script_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)

: "${GITHUB_RELEASES_MIRROR:?GITHUB_RELEASES_MIRROR must be set}"

echo "=== Setting up Docker Hub authentication ==="

# Determine architecture for binary downloads
arch="$(uname -m)"
case "${arch}" in
  x86_64)
    jq_arch="amd64"
    ;;
  aarch64|arm64)
    jq_arch="arm64"
    ;;
  *)
    echo "Warning: Unsupported architecture: ${arch}. Skipping Docker Hub authentication." >&2
    exit 0
    ;;
esac

# Install jq if not already available
jq_cmd=jq
if ! command -v jq > /dev/null 2>&1; then
  echo "Installing jq..."

  jq_path="/tmp/jq"

  if ! curl -L --fail --retry 5 --retry-delay 2 --retry-connrefused "${GITHUB_RELEASES_MIRROR}/jqlang/jq/releases/download/latest/jq-linux-${jq_arch}" \
      --output "${jq_path}"; then
    echo "Warning: Failed to download jq. Skipping Docker Hub authentication." >&2
    exit 0
  fi

  chmod +x "${jq_path}"
  jq_cmd="${jq_path}"
fi

# Install unzip if not already available
if ! command -v unzip > /dev/null 2>&1; then
  echo "Installing unzip..."
  if command -v apt-get > /dev/null 2>&1; then
    apt-get update -qq && apt-get install -y -qq unzip > /dev/null 2>&1 || {
      echo "Warning: Failed to install unzip. Skipping Docker Hub authentication." >&2
      exit 0
    }
  elif command -v apk > /dev/null 2>&1; then
    apk add --no-cache unzip > /dev/null 2>&1 || {
      echo "Warning: Failed to install unzip. Skipping Docker Hub authentication." >&2
      exit 0
    }
  else
    echo "Warning: No package manager found to install unzip. Skipping Docker Hub authentication." >&2
    exit 0
  fi
fi

# Fetch Docker Hub credentials from Vault
echo "Fetching Docker Hub credentials from Vault..."
vaultoutput="$("${script_dir}/run-vault.sh" --depot kv get --format=json kv/k8s/gitlab-runner/dd-trace-php/dockerhub)" || {
  echo "Warning: Failed to fetch Docker Hub credentials from Vault. Skipping Docker Hub authentication." >&2
  exit 0
}

user="$(echo "$vaultoutput" | "$jq_cmd" -r '.data.data.user')"
token="$(echo "$vaultoutput" | "$jq_cmd" -r '.data.data.token')"

if [ -z "${user}" ] || [ -z "${token}" ] || [ "${user}" = "null" ] || [ "${token}" = "null" ]; then
  echo "Warning: Docker Hub credentials are empty or invalid. Skipping Docker Hub authentication." >&2
  exit 0
fi

echo "Docker Hub user: ${user}"
echo "Logging in to Docker Hub..."
if ! echo "${token}" | docker login -u "${user}" --password-stdin docker.io; then
  echo "Warning: Failed to login to Docker Hub. Continuing without authentication." >&2
  exit 0
fi

echo "=== Docker Hub authentication successful ==="
