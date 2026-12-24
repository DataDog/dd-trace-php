#!/usr/bin/env bash

set -uo pipefail

# shellcheck source-path=SCRIPTDIR source=transient-curl-error.sh
. "$(dirname -- "$0")/transient-curl-error.sh" || exit 1

build_log=$(mktemp)
trap 'rm -f "$build_log"' EXIT

"$@" 2>&1 | tee "$build_log"
build_status=${PIPESTATUS[0]}

if [ "$build_status" -eq 0 ]; then
    exit 0
fi

# GitLab retries exit 75. Restrict this to errors that indicate a transient
# download failure; missing releases and build errors should retain the
# original status and fail immediately.
github_server_error='Failed to download archive from https://(github\.com|depot-read-api-github-releases\.us1\.ddbuild\.io)/'
github_server_error+='.*: 5[0-9]{2} '
transport_error='Failed to (download archive|write archive entry contents'
transport_error+=' to file):.*reqwest::Error.*'
transport_error+='(ConnectionReset|ConnectionAborted|TimedOut|IncompleteMessage|UnexpectedEof|Temporary failure in name resolution|failed to lookup address information: Try again)'
if grep -Eq "$github_server_error|$transport_error" "$build_log"; then
    echo "Transient GitHub download failure; exiting 75 for GitLab retry." >&2
    exit 75
fi

# Composer reports an HTTP error it gave up on as
# 'The "URL" file could not be downloaded (HTTP/2 504 )'.
# Symfony can split a word across lines, so remove console whitespace before matching.
if [[ " $* " == *composer* ]] &&
    tr -d '[:space:]' < "$build_log" |
        grep -E 'filecouldnotbedownloaded\(HTTP/(1\.[01]|2(\.0)?|3(\.0)?)(429|5[0-9]{2})([^0-9]|$)' >/dev/null; then
    echo "Transient composer download failure (HTTP 429/5xx); exiting 75 for GitLab retry." >&2
    exit 75
fi

# Composer reports a curl failure it gave up on as
# "curl error N while downloading URL: TEXT".
composer_curl_failures=$(sed -nE 's/.*curl error ([0-9]+) while downloading (.*)/\1 \2/p' "$build_log")
while read -r curl_code curl_text; do
    if is_transient_curl_error "$curl_code" "$curl_text"; then
        echo "Transient composer download failure (curl error $curl_code); exiting 75 for GitLab retry." >&2
        exit 75
    fi
done <<< "$composer_curl_failures"

# CMake reports libcurl's partial-file and receive errors as status_code 18
# and 56. Only match inside HTTP(S) download failure blocks; unrelated errors
# retain their code.
if awk '
    /^[[:space:]]*error: downloading / { http_download = /https?:\/\//; next }
    /--- LOG END ---/ { http_download = 0 }
    http_download && /^[[:space:]]*status_code:[[:space:]]*(18|56)[[:space:]]*$/ { retry = 1 }
    END { exit !retry }
' "$build_log"; then
    echo "Transient CMake download transfer failure; exiting 75 for GitLab retry." >&2
    exit 75
fi

# CMake FetchContent reports depot HTTP failures inside a download log. Match
# the 503 in the same depot download block, not an unrelated HTTP response in
# the build output. Other failures (including 404s) keep their original code.
if awk '
    /error: downloading .*https:\/\/depot-read-api-bzl[.]us1[.]ddbuild[.]io\// { depot_download = 1; next }
    depot_download && /--- LOG END ---/ { depot_download = 0 }
    depot_download && /HTTP\/[0-9.]+[[:space:]]+503([[:space:]]|$)/ { retry = 1 }
    END { exit !retry }
' "$build_log"; then
    echo "Transient depot HTTP 503 during CMake download; exiting 75 for GitLab retry." >&2
    exit 75
fi

# APT's mirror-sync hint may resolve quickly, so try the bounded job retry.
# Persistent failures can also involve stale metadata, proxies, or a bad mirror:
# https://bugs.launchpad.net/ubuntu/+source/apt/+bug/2107223
if grep -Fq 'Mirror sync in progress?' "$build_log"; then
    echo "APT reports a possible mirror sync issue; exiting 75 for GitLab retry." >&2
    echo "If retries fail, refresh APT lists, check any caching proxy, or investigate/switch the mirror." >&2
    exit 75
fi

# Depot keeps what a timed-out APT call already fetched, so a job retry can finish.
if [ "$build_status" -eq 124 ] && [ "${1:-}" = timeout ] && [ "${3:-}" = apt-get ]; then
    echo "Ubuntu APT command timed out; exiting 75 for GitLab retry." >&2
    exit 75
fi

# Transient Depot HTTP 5xx / transport errors during APT fetches (e.g. first-miss S3
# cache fill) exit 75 for GitLab retry; 404s from immutable snapshots keep their exit code.
if grep -Eq '(Err:[0-9]+|E: Failed to fetch) https?://depot-read-api-bzl\.us1\.ddbuild\.io/.*(50[0234]|Could not connect|Connection timed out|Connection reset|Could not resolve|Temporary failure resolving)' "$build_log" ||
    awk '
        /Err:[0-9]+ https?:\/\/depot-read-api-bzl\.us1\.ddbuild\.io\// { depot_apt = 1; next }
        depot_apt && /^[[:space:]]*(50[0234]([[:space:]]|$)|Could not connect|Connection timed out|Connection reset|Could not resolve|Temporary failure resolving)/ { retry = 1 }
        depot_apt { depot_apt = 0 }
        END { exit !retry }
    ' "$build_log"; then
    echo "Transient Depot APT error; exiting 75 for GitLab retry." >&2
    exit 75
fi

# Docker Hub intermittently serves Cloudflare bot challenges or transient registry
# errors even on authenticated pulls; exit 75 so GitLab retries the job.
if grep -Eq 'challenges\.cloudflare\.com|toomanyrequests:|registry-1\.docker\.io/v2/.*(denied: <!DOCTYPE html|toomanyrequests|429|50[0234]|TLS handshake timeout|unexpected EOF)' "$build_log"; then
    echo "Transient Docker Hub registry/Cloudflare error; exiting 75 for GitLab retry." >&2
    exit 75
fi

exit "$build_status"
