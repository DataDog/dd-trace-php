#!/usr/bin/env bash
set -euox pipefail

echo "Aggregating tested versions from all test jobs..."
mkdir -p temp_versions
find . -name "tested_versions_*.json" -path "*/artifacts/*" -exec sh -c 'cp "$1" "temp_versions/$(basename "$1" .json)_$(date +%s_%N).json"' _ {} \;
ls -la temp_versions/

# The job runs `when: always`: if no test job ran (e.g. compile failed), there is nothing to aggregate,
# and the upstream failures already turn the pipeline red.
if [[ -z "$(ls -A temp_versions/)" ]]; then
  echo "No tested_versions_*.json found: no integration test job produced results, nothing to aggregate."
  exit 0
fi

jq -s 'reduce .[] as $item ({};
  . as $acc |
  reduce ($item | to_entries[]) as $entry ($acc;
    .[$entry.key] = (.[$entry.key] + $entry.value | unique)
  )
) | to_entries | sort_by(.key) | from_entries' temp_versions/*.json > aggregated_tested_versions.json

# Same data keyed by PHP version, for supported_versions.json (tooling/tested_versions/generate_supported_versions.py).
# Artifacts are named tested_versions_<target>_<PHP major.minor>_<sapi>_<seconds>_<nanoseconds>.json (see above and
# .gitlab/generate-tracer.php). Files without a PHP version in their name are skipped.
jq -n 'reduce inputs as $item ({};
  (input_filename | (capture("_(?<php>[0-9]+\\.[0-9]+)_[a-z0-9-]+_[0-9]+_[0-9]+\\.json$") | .php) // null) as $php |
  if $php == null then . else
    reduce ($item | to_entries[]) as $entry (.;
      .[$entry.key][$php] = ((.[$entry.key][$php] // []) + [$entry.value] | flatten | unique)
    )
  end
) | to_entries | sort_by(.key) | map(.value |= (to_entries | sort_by(.key) | from_entries)) | from_entries' \
  temp_versions/*.json > aggregated_tested_versions_by_runtime.json

echo "Generating markdown table with bash/jq..."
echo "| Library                     | Min. Supported Version | Max. Supported Version |" > integration_versions.md
echo "|-----------------------------|------------------------|------------------------|" >> integration_versions.md

# Process each library and find min/max versions
jq -r 'to_entries | sort_by(.key) | .[] | @base64' aggregated_tested_versions.json | while read encoded; do
  decoded=$(echo $encoded | base64 -d)
  library=$(echo $decoded | jq -r '.key')
  versions=$(echo $decoded | jq -r '.value | join(" ")')

  # Find min and max versions using sort -V (version sort)
  min_version=$(echo $versions | tr ' ' '\n' | sort -V | head -1)
  max_version=$(echo $versions | tr ' ' '\n' | sort -V | tail -1)

  # Format library name to fit table width
  formatted_library=$(printf "%-27s" "$library")
  formatted_min=$(printf "%-22s" "$min_version")
  formatted_max=$(printf "%-22s" "$max_version")

  echo "| $formatted_library | $formatted_min | $formatted_max |" >> integration_versions.md
done

echo "Markdown table generated successfully"
ls -la aggregated_tested_versions.json aggregated_tested_versions_by_runtime.json integration_versions.md
cat integration_versions.md

if [[ -z "$(git status --porcelain -- aggregated_tested_versions.json aggregated_tested_versions_by_runtime.json integration_versions.md)" ]]; then
  echo "No changes detected, exiting."
  exit 0
fi

# Only create PR if on master
if [[ "${CI_COMMIT_REF_NAME}" == "master" ]]; then
  echo "Changes detected, creating/updating PR..."

  CURRENT_BRANCH=${CI_COMMIT_REF_NAME}
  TARGET_BRANCH="update-supported-versions"

  # Setup git remote with token
  git remote remove origin || true
  git remote add origin https://x-access-token:$GITHUB_TOKEN@github.com/DataDog/dd-trace-php.git

  # Rebuild the branch as one commit on the current master tip: appending to it, or basing it on this
  # pipeline's (possibly older) commit, makes the PR conflict with master.
  git fetch origin "$CURRENT_BRANCH"
  BASE_SHA=$(git rev-parse FETCH_HEAD)
  REMOTE_SHA=""
  if git ls-remote --heads origin $TARGET_BRANCH | grep $TARGET_BRANCH; then
    echo "Branch exists, rebuilding it..."
    git fetch origin $TARGET_BRANCH
    REMOTE_SHA=$(git rev-parse FETCH_HEAD)
  else
    echo "Branch does not exist, creating it..."
  fi
  git symbolic-ref HEAD refs/heads/$TARGET_BRANCH
  git reset $BASE_SHA

  # Add and commit changes
  git add aggregated_tested_versions.json aggregated_tested_versions_by_runtime.json integration_versions.md
  git commit -m "chore: Update supported versions" --author="github-actions[bot] <41898282+github-actions[bot]@users.noreply.github.com>" || {
    echo "No changes detected, exiting."
    exit 0
  }
  if [[ -n "$REMOTE_SHA" && "$(git rev-parse -q --verify "$REMOTE_SHA^")" == "$BASE_SHA" ]] && git diff --quiet "$REMOTE_SHA" HEAD; then
    echo "Branch is already up to date, exiting."
    exit 0
  fi
  # An empty lease (branch absent at fetch time) requires the branch to still not exist.
  git push "--force-with-lease=$TARGET_BRANCH:$REMOTE_SHA" origin "$TARGET_BRANCH"

  # Create or update PR
  PR_NUMBER=$(gh pr list --repo DataDog/dd-trace-php --head $TARGET_BRANCH --json number --jq '.[0].number' || echo "")
  if [[ -z "$PR_NUMBER" ]]; then
    echo "Creating new PR..."
    gh pr create --repo DataDog/dd-trace-php \
      --base $CURRENT_BRANCH \
      --head $TARGET_BRANCH \
      --title "chore: update supported versions" \
      --body "This PR updates the tested versions list automatically."
  else
    echo "A PR already exists."
  fi
else
  echo "Not on master branch, skipping PR creation"
fi
