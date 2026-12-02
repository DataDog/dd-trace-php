# Agent guidance evaluation

Owner: apm-php (Alexandre Rulleau). The owner maintains the default setup,
the suite, the trigger policy and the response to findings. Platform support:
`#llm-validation-platform`.

This directory configures `ddoghq/llm-validation-platform`. `.gitlab-ci.yml`
pins it to a release with one anchor, which sets both the include ref and
`LLMVAL_PLATFORM_REF`; bump them together. `config.yaml` lists the watched
guidance, the setup inventory and the presets; `suites/` holds the cases.

## Jobs

- `llm validation` runs on branches that change a watched guidance file. It
  compares the agent's answers with and without the change. It is
  `allow_failure`: merge-gate neither waits for nor blocks on it.
- `llm validation (setup smoke)` compares the agent with and without all
  repository guidance. It runs only in pipelines with
  `LLMVAL_SETUP_ENABLED=true`, which skip the rest of CI.

When you change guidance, update the cases it affects in the same PR.

## Setup evaluation

- **Trigger policy:** a weekly GitLab pipeline schedule on `master` with
  `LLMVAL_SETUP_ENABLED=true` runs the default preset, `setup-full` (every
  case, 3 runs each). Only complete `setup-full` runs count. Before each
  release, check that one ran since the previous release; if not, top up.
  `setup-calibration` is a subset for ad hoc runs only.
- **Response:** alerts go to `#guild-dd-php`. The owner triages the report
  within the week. Infrastructure failures and incomplete runs are rerun. A
  quality FAIL or a harmful conclusion gets a follow-up: a guidance or case
  fix.
- **Rerun and top-up, in this order** (before the next release):
  1. Retry the job in the schedule pipeline.
  2. Play the schedule.
  3. Push a branch at `master` HEAD, create a pipeline on it with
     `LLMVAL_SETUP_ENABLED=true`, and cancel the branch's push pipeline. A
     manual pipeline on `master` does not run the job.
- **One-case smoke:** set `LLMVAL_SETUP_CASE=<id>` together with
  `LLMVAL_SETUP_PRESET=""`; a preset and a case cannot both be set.
- **Budget:** TBD, from the first complete `setup-full` run (cost and
  duration per run).
