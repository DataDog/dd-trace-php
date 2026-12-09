#!/usr/bin/env bash

# Tag the current GitLab job with green_ci.excluded:true.
#
# Green CI's job metrics filter on job-level tags, and the pipeline-level tag
# set by tag-pipeline-green-ci-excluded.sh does not reach job events. So, on a
# libdatadog-latest schedule run, generate-common.php injects this script in the
# before_script of every job it builds against libdatadog main.
#
# It runs on every compile image (centos-7, alpine, arm64…), so it only needs
# bash and curl: the Vault proxy (VAULT_ADDR) gives the API key, and the call is
# the same one `datadog-ci tag --level job` makes on GitLab. It never fails the
# job: any problem is a warning and the job goes on untagged.

warn() {
  echo "WARNING: green_ci.excluded job tag not sent: $1" >&2
  exit 0
}

command -v curl >/dev/null 2>&1 || warn "curl is not installed"

vault_addr="${VAULT_ADDR:-}"
if [ -z "${vault_addr}" ] && [ -n "${DD_DATACENTER:-}" ]; then
  vault_addr="https://vault.${DD_DATACENTER}"
fi
[ -n "${vault_addr}" ] || warn "neither VAULT_ADDR nor DD_DATACENTER is set"

secret="$(curl -sf --max-time 10 --retry 2 -H "X-Vault-Request: true" \
  "${vault_addr}/v1/kv/data/k8s/gitlab-runner/dd-trace-php/datadoghq-api-key")" \
  || warn "could not read the Datadog API key from Vault"
api_key="$(printf '%s' "${secret}" | sed -n 's/.*"key":"\([^"]*\)".*/\1/p')"
[ -n "${api_key}" ] || warn "no key in the Vault answer"

# Same body as datadog-ci's `tag` command for GitLab: ci_level 1 is the job.
payload=$(cat <<EOF
{"data":{"type":"ci_custom_tag","attributes":{"provider":"gitlab","ci_level":1,
"ci_env":{"CI_PROJECT_URL":"${CI_PROJECT_URL}","CI_PIPELINE_ID":"${CI_PIPELINE_ID}",
"CI_JOB_ID":"${CI_JOB_ID}","CI_JOB_STAGE":"${CI_JOB_STAGE}"},
"tags":{"green_ci.excluded":"true"}}}}
EOF
)

curl -sf --max-time 10 --retry 3 -o /dev/null \
  -X POST "https://api.datadoghq.com/api/v2/ci/pipeline/tags" \
  -H "Content-Type: application/json" -H "DD-API-KEY: ${api_key}" \
  --data "${payload}" \
  || warn "the Datadog API refused the tag request"

echo "green_ci.excluded:true sent for job ${CI_JOB_ID}"
exit 0
