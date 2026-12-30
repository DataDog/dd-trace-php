#!/bin/sh
# Read a KV v2 secret through the runner's Vault proxy; print only its JSON.
set -eu

script_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
# shellcheck source-path=SCRIPTDIR source=transient-curl-error.sh
. "$script_dir/transient-curl-error.sh"

if [ "$#" -ne 1 ]; then
  echo "Usage: $0 kv/<secret-path>" >&2
  exit 64
fi
case "$1" in
  kv/*) secret_path=${1#kv/} ;;
  *) echo "Expected a secret in the kv mount" >&2; exit 64 ;;
esac
case "$secret_path" in
  ''|/*|*/|*//*|*[!a-zA-Z0-9_/-]*) echo "Invalid Vault secret path" >&2; exit 64 ;;
esac

vault_addr=${VAULT_ADDR:-}
if [ -z "$vault_addr" ] && [ -n "${DD_DATACENTER:-}" ]; then
  vault_addr="https://vault.${DD_DATACENTER}"
fi
if [ -z "$vault_addr" ]; then
  echo "Neither VAULT_ADDR nor DD_DATACENTER is set" >&2
  exit 1
fi

# Never expose a partial response or an error body to callers, and keep the
# secret private while curl reports the HTTP status separately.
umask 077
temp_dir=$(mktemp -d)
trap 'rm -rf -- "$temp_dir"' EXIT
# Do not follow redirects when fetching secrets. --retry-connrefused is not
# available in CentOS 7's curl; connection failures can trigger a job retry.
# curl does not retry Vault's 412 replication-lag response, so retry it here.
for attempt in 1 2 3 4; do
  status=0
  http_status=$(curl --disable -fsS --retry 5 --retry-delay 2 \
    --connect-timeout 15 --max-time 30 -H 'X-Vault-Request: true' \
    --output "$temp_dir/response" --write-out '%{http_code}' \
    -- "${vault_addr%/}/v1/kv/data/$secret_path" 2>"$temp_dir/curl.log") || status=$?
  if [ "$http_status" != 412 ] || [ "$attempt" -eq 4 ]; then
    break
  fi
  echo "Vault returned HTTP 412; retrying in 2 seconds (attempt $attempt/4)" >&2
  sleep 2
done

if [ "$status" -eq 0 ]; then
  case "$http_status" in
    2??) cat "$temp_dir/response"; exit $? ;;
  esac
fi

# curl's diagnostics do not include response bodies, which may contain secrets.
cat "$temp_dir/curl.log" >&2
case "$http_status" in
  # Vault can return 412 while replication catches up.
  408|412|429|500|502|503|504) exit 75 ;;
  4??|5??) exit 1 ;;
esac
if is_transient_curl_error "$status" "$(cat "$temp_dir/curl.log")"; then
  exit 75
fi
echo "Vault request failed (curl $status, HTTP $http_status)" >&2
exit 1
