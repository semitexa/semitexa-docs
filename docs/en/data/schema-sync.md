---
id: data/schema-sync
section: data
slug: schema-sync
title: Schema Sync, Not Migration Churn
summary: Semitexa creates SQL only when the real schema changed, blocks destructive drops by default, and logs the exact DDL plan as SQL and JSON.
order: 30
locale: en
status: canonical
verified_against: 2026.09.19.1020
keywords:
  - orm:sync
  - --dry-run
  - --allow-destructive
  - two-phase drop
  - AuditLogger
---
# Schema Sync, Not Migration Churn

Semitexa derives the schema change plan by comparing resource attribute definitions against the live database — no hand-written migration files required.

## How it works

Running `bin/semitexa orm:sync` computes the diff between code and database. Safe operations execute immediately. Destructive operations such as `DROP COLUMN` are separated in the plan and require `--allow-destructive` to execute. A missing column triggers a two-phase flow: the first sync marks it deprecated, and a subsequent sync with the explicit flag performs the drop. Every executed sync writes an audit file as both `.json` and `.sql` to `var/migrations/history/`.

### On SQLite

SQLite keeps no comments, so nothing there can be marked for a later drop. A column, a table or a foreign key that the code no longer has stays in the database, with its data, with `--allow-destructive` or without, and `orm:sync` and `orm:status` name it on every run. What stays is still in force: a left foreign key with `ON DELETE CASCADE` deletes the rows that refer to a deleted one, and a unique index on a left column goes on until a run with `--allow-destructive` drops it, so the code that does not know the column, and gives each row its default there, can have a second row refused. With that in mind an app can go back to the version before a new column, and forward again.

- A left column that has to be given (`NOT NULL` without a default) may be empty from then on; otherwise the code that does not know it could not add a row. When the code has the column back, it has to be given again, and the sync is refused while a row has no value for it. This needs SQLite 3.53, which the framework's image has; on an older one the sync is refused.
- Another type, another default or another primary key, one that lost a column included, is refused, and nothing else in that run is applied: the table would have to be recreated, which `orm:sync` does not do. A narrower type is refused so only with `--allow-destructive`; without it that change is skipped with a warning, and the rest of the run is applied.

## Why this matters

Teams waste time writing empty or obvious migrations that mirror what the code already says. Blocking destructive drops by default prevents accidental data loss, and the structured audit output gives ops a reviewable record of exactly what SQL ran and when.
