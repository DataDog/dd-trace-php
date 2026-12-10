#!/usr/bin/env bash
# Writes supported_versions.json at the repository root (or at the path given as first argument).
# One-pipeline's generate-supported-versions job runs this through SUPPORTED_VERSIONS_GENERATOR.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"

if [[ ! -f "$SCRIPT_DIR/vendor/autoload.php" ]]; then
    composer install --no-dev --no-interaction --prefer-dist --working-dir="$SCRIPT_DIR"
fi

php "$SCRIPT_DIR/generate_supported_versions.php" "$@"
