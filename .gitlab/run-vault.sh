#!/bin/sh
# Run the image-provided Vault client, or verify a pinned download before use.
set -eu

script_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
releases=https://releases.hashicorp.com
if [ "${1:-}" = "--depot" ]; then
  releases=https://depot-read-api-bzl.us1.ddbuild.io/releases.hashicorp.com
  shift
fi

vault_cmd=$(command -v vault 2>/dev/null || true)
case "$vault_cmd" in
  /tmp/*|/var/tmp/*) vault_cmd="" ;;
esac

if [ -z "$vault_cmd" ]; then
  version=1.20.0
  machine=$(uname -m)
  case "$machine" in
    x86_64|amd64)
      arch=amd64
      digest=25e9f1f9a6dd9866219d6a37c6d1af1d26d0e73aa95a4e755188751de133dea7
      ;;
    aarch64|arm64)
      arch=arm64
      digest=b7b87fef8d10126ad69e7130fb5fe4903dd0011506c61e7fec4502af0519c2fa
      ;;
    *) echo "Unsupported Vault architecture: $machine" >&2; exit 1 ;;
  esac

  if ! command -v sha256sum >/dev/null 2>&1; then
    echo "sha256sum is required to verify the Vault download" >&2
    exit 1
  fi

  temp_dir=$(mktemp -d)
  trap 'rm -rf -- "$temp_dir"' EXIT
  archive="$temp_dir/vault.zip"
  vault_cmd="$temp_dir/vault"

  "$script_dir/download-file.sh" "$releases/vault/$version/vault_${version}_linux_$arch.zip" "$archive"
  if ! printf '%s  %s\n' "$digest" "$archive" | sha256sum -c - >&2; then
    echo "Vault checksum verification failed" >&2
    exit 1
  fi

  if command -v unzip >/dev/null 2>&1; then
    unzip -p "$archive" vault > "$vault_cmd"
  else
    # The green-CI job image ships Perl but no unzip.
    perl -MIO::Uncompress::Unzip=unzip -e 'unzip($ARGV[0] => $ARGV[1], Name => "vault") or die' \
      "$archive" "$vault_cmd"
  fi
  chmod +x "$vault_cmd"
fi

if ! "$vault_cmd" "$@"; then
  echo "Vault command failed; exiting 75 so GitLab can retry" >&2
  exit 75
fi
