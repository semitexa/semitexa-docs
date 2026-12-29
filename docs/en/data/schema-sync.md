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

Running `bin/semitexa orm:sync` computes the diff between code and database. Safe operations execute immediately. Destructive operations such as `DROP COLUMN` are separated in the plan and require `--allow-destructive` to execute. A missing column triggers a two-phase flow: the first sync marks it deprecated, and a subsequent sync with the explicit flag performs the drop. Every executed sync writes an audit file as both `.json` and `.sql` to `var/migrations/history/`. Where these cannot be written (a project mounted read-only, a full disk), the sync still runs, and the statements it ran are in the command's error output. A plan that stops half-way on MySQL keeps the history of what was already done.

### Two models of one table

Several models may share a table. Declare a column they share the same way in each: its type, whether it may be null, its default and the primary key. Where two differ, the schema has the column as the first model by class name says, and `orm:sync` and `orm:status` name both models and what differs.

### On MySQL

A column or a table that the code no longer has is marked with a comment and stays where it is, with its values, until a later run with `--allow-destructive` drops it. A foreign key goes before the column it stands on.

A foreign key whose relation says something else of it (another `onDelete`, another table, a column that may be empty now) is replaced by one statement, together with what changes of its own column. No data goes with a key, so this needs no `--allow-destructive`, unless the change of the column needs it. Rows that the new key refuses leave the old one in place, the sync stops there and names the key. If the column it points at, or pointed at before, gets another type or `AUTO_INCREMENT` at the same time, the old key has to be gone before that and the new one can come only after it, so the key and that column wait for `--allow-destructive`; the sync of a deploy leaves both as they were and does the rest.

- A marked column that has to be given (`NOT NULL` without a default) may be empty from then on; otherwise the code that does not know it could not add a row. The rest of its definition stays as it is. Only a column of the primary key still has to be given. MySQL rebuilds the table for this, and whether the table can be written meanwhile depends on the table and on the server.
- A row that is added without such a column is `NULL` there, and a version whose class demands a value fails when it reads that row: the one that still runs beside the new one, or the one you go back to. Give such rows a value before you go back. In MySQL's strict mode, which is its default, the `orm:sync` of that version stops while a row has none; it names the column and says how many rows lack it. Or let the property be null one release before you remove it.

### On SQLite

SQLite keeps no comments, so nothing there can be marked for a later drop. A column, a table or a foreign key that the code no longer has stays in the database, with its data, with `--allow-destructive` or without, and `orm:sync` and `orm:status` name it on every run. What stays is still in force: a left foreign key with `ON DELETE CASCADE` deletes the rows that refer to a deleted one, and a unique index on a left column goes on until a run with `--allow-destructive` drops it, so the code that does not know the column, and gives each row its default there, can have a second row refused. With that in mind an app can go back to the version before a new column, and forward again.

- A left column that has to be given (`NOT NULL` without a default) may be empty from then on; otherwise the code that does not know it could not add a row. When the code has the column back, it has to be given again, and the sync is refused while a row has no value for it. This needs SQLite 3.53, which the framework's image has; on an older one the sync is refused.
- Another type, another default or another primary key, one that lost a column included, is refused, and nothing else in that run is applied: the table would have to be recreated, which `orm:sync` does not do. A narrower type is refused so only with `--allow-destructive`; without it that change is skipped with a warning, and the rest of the run is applied.

## Why this matters

Teams waste time writing empty or obvious migrations that mirror what the code already says. Blocking destructive drops by default prevents accidental data loss, and the structured audit output gives ops a reviewable record of exactly what SQL ran and when.
