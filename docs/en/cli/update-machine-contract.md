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
It never prints a stack trace in place of the line. A failed rollback is the
exception: it reports why in `data.reason`, the field its result already has.

## The lifecycle

| Step | Command | Outcomes | Exit code |
|---|---|---|---|
| What is installed and what is offered | `update:status --json [--check-available]` | `ok`, `failed_patches` | 0, 1 |
| What would run | `update:plan --json` | `pending`, `nothing_to_do` | 0 |
| Run it | `update --json [--dry-run]` | `done`, `pending` (dry run), `nothing_to_do`, `failed`, `invalid` | 0, 0, 3, 1, 2 |
| Go back | `update:packages:rollback --json` | `rolled_back`, `rolled_back_with_residue`, `nothing_to_do`, `failed` | 4, 5, 3, 1 |
| What happened | `update:history --json [--id=<run>]` | `ok` | 0 |

The exit codes are those of `--json`. Without it, the commands keep 0 and 1.
An exit code tells success from failure. It does not tell every outcome apart:
`update:plan` answers both `pending` and `nothing_to_do` with 0, and `update`
answers both `done` and a dry run's `pending` with 0. Read `outcome` from the
envelope when the difference matters.

## `update:status`

- `updater_version`: the version of `semitexa/update` that answered.
- `release_set.packages`: a list of `{package, version}` for the installed
  `semitexa/*` packages.
- `release_set.dates`: the release dates those versions name. Two or more dates
  mean a mixed set. An empty list means the installed versions name no date
  (semantic versions). `null` means no package is installed from the vendor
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

When there are any, the stage of the schema sync also carries `refused_operations`: under `--dry-run`,
the changes the run would make and this database cannot, as on SQLite in a table that exists. The stage then fails and the outcome is
`failed`, because the real run would stop at the same place.

When the updater upgrades itself mid-run, a fresh process finishes the run.
That process's `stages` start with the recaps of the run before it, so the
envelope tells the whole story.

`nothing_to_do` means every stage succeeded and none changed anything. Under
`--dry-run`, it means nothing would change. `invalid` means the command
refused its options before anything ran. Its `data` is then only `{error}`,
saying which option it refused.

## `update:packages:rollback`

A rollback puts composer's state back to the release set that the last
automatic deployment (`update:packages:auto`) replaced. That deployment keeps
the state it replaced on disk for this purpose. A plain `bin/semitexa update`
keeps nothing to roll back to. A rollback never reverses the data a patch
changed, and the report says so.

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

Stop when a patch has failed, then update and branch on the exit code:

```bash
bin/semitexa update:status --json > status.json
if [ $? -ne 0 ]; then
    echo "status says failed_patches or failed: an operator steps in first (read status.json)"
    exit 1
fi

bin/semitexa update --json > run.json
case $? in
    0) echo "updated" ;;
    3) echo "nothing to do" ;;
    2) echo "options refused, nothing ran: read data.error in run.json"; exit 2 ;;
    *) echo "update failed: read data.failed_stage (or data.error) in run.json"; exit 1 ;;
esac
```

A failed `update` is not rolled back by this driver: it keeps no state to go
back to.

When a release that `update:packages:auto` deployed fails to restart or fails
its health check, `update:packages:rollback --json` puts the previous release
set back. The systemd wrapper (`tools/run-auto-deploy-systemd.sh` in
`semitexa/update`) already runs it in both cases and prints its JSON line to the service's log;
a second run then finds nothing kept and exits 3, so read that first line. Exit 4
and 5 both mean composer's state is restored, and `restart_required: true`
means the stack must be restarted to run it. Exit 5 also means data patches
may have run since that deploy: read `data.not_undone` and decide whether the
restored release can work on that data before you restart it. Exit 3 means
there was nothing to roll back, and exit 1 a failed rollback, with the cause in
`data.reason`.

The shapes on this page are held by tests in `semitexa/update`
(`UpdateMachineReportTest`, `UpdateApplyJsonTest`, `UpdateRollbackReportTest`,
`UpdateHistoryJsonTest`). A change that breaks a field fails a test there.
