# Agent guidance evaluation

Owner: apm-php (Alexandre Rulleau). The owner maintains the default setup,
the suite, the trigger policy and the response to findings. Platform support:
`#llm-validation-platform`.

This directory configures `ddoghq/llm-validation-platform`. `.gitlab-ci.yml`
pins it to a release with one anchor, which sets both the include ref and
`LLMVAL_PLATFORM_REF`; to upgrade, bump the SHA and its tag comment.
`config.yaml` lists the watched guidance, the setup inventory and the
presets; `suites/` holds the cases.

## Jobs

- `llm validation` runs in every non-master, non-tag pipeline and exits early
  (no installs) unless the branch changes a watched guidance file. It
  compares the agent's answers with and without the change. It is
  `allow_failure`: merge-gate neither waits for nor blocks on it.
- `llm validation (setup smoke)` compares the agent with and without all
  repository guidance. It runs only in pipelines with
  `LLMVAL_SETUP_ENABLED=true`, which skip the rest of CI.

When you change guidance, update the cases it affects in the same PR.

Known limitation: the agent under test can read `.llm-validation/` in its
checkout; a platform fix has been requested.

## Setup evaluation

- **Trigger policy:** a weekly GitLab pipeline schedule on `master` with
  `LLMVAL_SETUP_ENABLED=true` runs the default preset, `setup-full` (every
  case, 3 runs each). Only complete `setup-full` runs count. Before each
  release, check that one ran since the previous release; if not, top up.
  `setup-calibration` is a subset for ad hoc runs only.
- **Response:** a `#guild-dd-php` monitor is created with the schedule after
  merge (follow-up). The owner triages the report within the week.
  Infrastructure failures and incomplete runs are rerun. A quality FAIL or a
  harmful conclusion gets a follow-up: a guidance or case fix.
- **Rerun and top-up, in this order** (before the next release):
  1. Retry the job in the schedule pipeline.
  2. Play the schedule.
  3. Push a branch at `master` HEAD, create a pipeline on it with
     `LLMVAL_SETUP_ENABLED=true`, and cancel the branch's push pipeline. A
     manual pipeline on `master` does not run the job.
- **One-case smoke:** set `LLMVAL_SETUP_CASE=<id>` together with
  `LLMVAL_SETUP_PRESET=""`; a preset and a case cannot both be set.
- **Budget:** a complete `setup-full` run (every case × 3 runs, concurrency
  2) costs ~$23–27 and takes 55–65 min: $23.10 and 55 min at v0.1.7
  (pipeline 157338632, no confirmation trials), $27.21 and 65 min at v0.1.8
  (pipeline 160128802, confirmation trials for one case). A phase-1 run
  costs ~$1.70 and takes ~6 min for 2 cases.
