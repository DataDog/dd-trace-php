#!/usr/bin/env bash
# Recreates HEAD through the GitHub API, which signs commits made with a GitHub App token and no author.
# HEAD^ must already be on GitHub. Usage: GITHUB_TOKEN=<App token> github-sign-head-commit.sh <owner/repo>
set -euo pipefail
shopt -s inherit_errexit

repo=$1
api() {
  curl -sS --fail-with-body --retry 3 -H "Authorization: Bearer ${GITHUB_TOKEN}" \
    -H "Accept: application/vnd.github+json" "https://api.github.com/repos/${repo}/$1" --data-binary @-
}

tree=$(git rev-parse 'HEAD^{tree}')
entries=$(git diff-tree -z -r --no-renames --raw HEAD^ HEAD | while IFS= read -r -d '' meta && IFS= read -r -d '' path; do
  read -r old_mode new_mode _ sha status <<< "${meta#:}"
  if [[ $status == D ]]; then
    mode=$old_mode sha=""
  else
    mode=$new_mode
    if [[ $mode != 160000 ]]; then
      git cat-file blob "$sha" | base64 -w0 | jq -Rsc '{content: ., encoding: "base64"}' | api git/blobs > /dev/null
    fi
  fi
  jq -nc --arg path "$path" --arg mode "$mode" --arg sha "$sha" \
    '{path: $path, mode: $mode, type: (if $mode == "160000" then "commit" else "blob" end), sha: ($sha | select(. != "") // null)}'
done | jq -sc .)

if [[ $entries != "[]" ]]; then
  remote_tree=$(jq -nc --arg base "$(git rev-parse 'HEAD^^{tree}')" --argjson tree "$entries" '{base_tree: $base, tree: $tree}' \
    | api git/trees | jq -r .sha)
  [[ $remote_tree == "$tree" ]] || { echo "GitHub built tree $remote_tree, expected $tree" >&2; exit 1; }
fi

# GitHub occasionally leaves an API commit unsigned (see DataDog/commit-headless), so retry
for attempt in 1 2 3; do
  commit=$(git cat-file commit HEAD | sed '1,/^$/d' \
    | jq -Rsc --arg tree "$tree" --arg parent "$(git rev-parse HEAD^)" '{message: ., tree: $tree, parents: [$parent]}' \
    | api git/commits)
  sha=$(jq -r .sha <<< "$commit")
  [[ $(jq -r .verification.verified <<< "$commit") == true ]] && break
  echo "GitHub did not sign $sha: $(jq -c .verification <<< "$commit")" >&2
  [[ $attempt == 3 ]] && exit 1
  sleep $((attempt * 5))
done

git fetch -q --no-recurse-submodules "https://x-access-token:${GITHUB_TOKEN}@github.com/${repo}.git" "$sha"
git reset -q --soft "$sha"
echo "Signed commit: https://github.com/${repo}/commit/${sha}"
