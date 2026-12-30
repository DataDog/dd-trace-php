# Datadog PHP tracer — agent config

Always-loaded shared config (imported into context):

@.claude/general.md
@.claude/project/index.md

On-demand reference (read when reproducing CI jobs), not auto-loaded:
[.claude/ci/index.md](.claude/ci/index.md).

Before adding or changing a `DD_*` configuration, read
[docs/add_new_configurations.md](docs/add_new_configurations.md).

Changes to the guidance files listed in `.llm-validation/config.yaml` are
evaluated in CI ([README](.llm-validation/README.md)); update the affected
cases in the same PR.

Personal config is not kept in this repo — put it in `~/.claude` (global):
`~/.claude/CLAUDE.md`, `~/.claude/skills/`, etc.

## Bits Code specific guidance

(Only applies when running in a Bits Code sandbox, i.e. when the file
`/etc/dd-trace-php/bits-code-env` exists (created by the sandbox setup
script). Otherwise ignore this section.)

Read [.claude/ci/bits-code-environment.md](.claude/ci/bits-code-environment.md).
