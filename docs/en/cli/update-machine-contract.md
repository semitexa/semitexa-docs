---
id: cli/update-machine-contract
section: cli
slug: update-machine-contract
title: Driving Updates From Outside
summary: Every command of the update lifecycle takes --json and prints one versioned envelope, with an exit code per outcome, so another install, a CI job or an agent can drive an update without parsing terminal text.
order: 60
locale: en
status: canonical
verified_against: 2026.12.11.2245
aliases:
  - update machine contract
  - update --json
keywords:
  - update:status
  - update:plan
  - update
  - update:packages:rollback
  - update:history
  - --json
  - schema_version
  - exit codes
---

# Driving Updates From Outside

A program that manages a Semitexa project from outside should never read text
meant for a terminal. Examples are another install, a CI job, or an agent. The
five commands of the update lifecycle take `--json` and print **one line**: an
envelope with a version, the command's answer in one word, and its data.

```json
{"schema_version": 1, "command": "update:status", "outcome": "ok", "data": {}}
```

| Field | Meaning |
|---|---|
| `schema_version` | `1`. A field is never renamed or removed without a new version; new fields may be added. |
| `command` | The command that answered. Plain `bin/semitexa update` answers `update`. |
| `outcome` | The answer in one word (per command, below). |
| `data` | The command's own shape (below). |

When a command cannot produce its answer, it still prints an envelope:
`outcome` is `failed` and `data.error` says why. Cases include a refused
database connection or a journal that cannot be read. The process exits with 1.
It never prints a stack trace in place of the line.

## The lifecycle

| Step | Command | Outcomes | Exit code |
|---|---|---|---|
| What is installed and what is offered | `update:status --json [--check-available]` | `ok`, `failed_patches` | 0, 1 |
| What would run | `update:plan --json` | `pending`, `nothing_to_do` | 0 |
| Run it | `update --json [--dry-run]` | `done`, `pending` (dry run), `nothing_to_do`, `failed`, `invalid` | 0, 0, 3, 1, 2 |
| Go back | `update:packages:rollback --json` | `rolled_back`, `rolled_back_with_residue`, `nothing_to_do`, `failed` | 4, 5, 3, 1 |
| What happened | `update:history --json [--id=<run>]` | `ok` | 0 |

The exit codes are those of `--json`. Without it, the commands keep 0 and 1. A
caller can tell the outcomes apart from the exit code alone, without reading
stdout.

## `update:status`

- `updater_version`: the version of `semitexa/update` that answered.
- `release_set.packages`: a list of `{package, version}` for the installed
  `semitexa/*` packages.
- `release_set.dates`: the release dates those versions name. Two or more dates
  mean a mixed set. `null` means no package is installed from the vendor
  directory, as in a workspace on path repositories.
- `policy`: `{automatic, channel}`. The project owns this setting.
  `automatic: true` means the project updates itself.
- `patches`:
  - `by_phase`: applied and pending counts per phase;
  - `pending_count`;
  - `failed`: each failed patch's `identity` and `error`;
  - `last_applied`.
- `available`: `null` unless `--check-available` is given, because asking
  reaches the network. With the flag it holds:
  - the newest release set: `version`, `update_available` and `reason`;
  - `warnings`: a source that could not be asked shows up here, so "no update"
    is degraded and does not mean current;
  - `packages`: each package's `installed_version` and `latest_version`.

  `{error}` when the source could not be asked at all.
- `last_run`: the newest run in the journal, `null` when there is none, or
  `{error}`.

`failed_patches` means a data patch is in a failed state. An operator has to
step in before the next update.

## `update:plan`

`pending_count`, `applied_count`, and `pending`, the patches in run order. Each
pending patch has its `identity`, `phase`, `description`, and `reversible` (it
has a reverse).

## `update`

- `dry_run`: whether this was a dry run.
- `failed_stage`: the stage that failed, or `null`.
- `stages`: one recap per stage, in order.

When the updater upgrades itself mid-run, a fresh process finishes the run.
That process's `stages` start with the recaps of the run before it, so the
envelope tells the whole story.

`nothing_to_do` means every stage succeeded and none changed anything. Under
`--dry-run`, it means nothing would change. `invalid` means the command
refused its options before anything ran. Its `data` is then only `{error}`,
saying which option it refused.

## `update:packages:rollback`

A rollback puts composer's state back to the release set before the last
deploy. It never reverses the data a patch changed, and the report says so.

- `status`, `reason`, `restart_required`: the rollback's own result.
  `restart_required: true` means the stack has to be restarted onto the
  restored release.
- `deployed_at`: when the deploy that was backed out ran.
- `backed_out`: the release set that deploy installed.
- `not_undone`:
  - `{data_patches: [...]}` lists the data patches the journal records as
    applied since that deploy, each with its `phase`, `completed_at` and
    `reversible`. `reversible` is `null` when the patch is no longer in the
    code.
  - `{error}` means the journal could not tell.
  - `null` means nothing was rolled back.

`rolled_back_with_residue` (exit 5) means composer's state is back, but at
least one data patch ran after the deploy. The same outcome applies when the
journal could not say whether any did. Check those patches before you trust
the restored release with the data.

## `update:history`

`data.runs` lists the newest runs first (`--limit`, default 10). With
`--id=<run>`, `data.run` holds that one run. Each run carries:

- `id`, `kind` (`update` or `auto-deploy`), `actor`, `updater_version`;
- `outcome`, `failed_stage`, `stages`;
- `package_deltas`: each package's `{from, to}`;
- `patches_applied`, `error`;
- `started_at`, `completed_at`, `duration_ms`.

A run that is not in the journal answers `failed`, exit 1.

## A minimal driver

```bash
bin/semitexa update:status --json --check-available > status.json
bin/semitexa update --json > run.json
case $? in
    0) echo "updated" ;;
    3) echo "nothing to do" ;;
    *) bin/semitexa update:packages:rollback --json > rollback.json
       case $? in
           4) echo "rolled back" ;;
           5) echo "rolled back; check data.not_undone" ;;
           *) echo "rollback failed: read rollback.json" ;;
       esac ;;
esac
```

The shapes on this page are held by tests in `semitexa/update`
(`UpdateMachineReportTest`, `UpdateApplyJsonTest`, `UpdateRollbackReportTest`,
`UpdateHistoryJsonTest`). A change that breaks a field fails a test there.
