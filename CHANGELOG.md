# Changelog

Changes to `semitexa/docs` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins with 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## Unreleased

### Added
- "Components" has "Columns that stay in sight": what a wide grid or table keeps while it scrolls sideways, how a column says otherwise, and the
  attributes for a table of your own. "Collection Feeds" names `pinStart()`, `pinEnd()` and `unpin()`.
- "What the Chat of Semitexa OS Knows": what the chat is told about whoever writes, when it says that it does not know, how a project tells it
  its own words with `#[AsChatGuidance]`, what of a workaround can go, and what "Clear the conversation" deletes.

### Fixed
- Six pages show the documents they are related to: their front matter named them under a key that nothing reads.

## 2027.01.02.0615 — 2027-01-02

### Added
- "Sign in through GitHub, GitLab or another provider" (`auth/external-sign-in`): setting a provider up with Semitexa OS, whose account a person gets, writing an adapter, and the two routes of a project without the OS.

### Changed
- "Adding routes" says how to send a browser to another site (`setExternalRedirect()`), and that `setRedirect()` does not.

## 2026.12.31.2212 — 2026-12-31

### Added
- "Installation" describes `--essential`, the light set for a small site: what it leaves out, how such a project grows, and which file to commit.
- A new page, "The Site, the Worker and Commands" (`runtime/containers`): what runs in which container, the two images of one `Dockerfile` (`HTTP_IMAGE`), how to share out memory and processors in `.env`, how a small site or a host of many sites starts PHP only when there is work, and what a request may not do (`#[CliOnly]`).
- That page also says what a page may not do in the site's own image (start a program, load a library, change code), where it may write, and what this does not stop.
- "Workers and Scheduling" describes `WORKER_ON_DEMAND`: a small site without a resident worker, and how late a job can start.
- "Worker Memory and Recycling": a server with one worker warns its clients before the worker is replaced, as one with several does.

### Fixed
- `docs:claims` called a setting unknown when only the scaffold's shell reads it, such as `WORKER_REPLICAS` written with a value. It takes the names in `.env.default` too.

## 2026.12.31.0130 — 2026-12-31

### Added
- "ORM Working Guide" describes two traits for resource models: `Seedable` with `defaults()` (the rows a table starts with, and what each `orm:seed` does to them) and `HasCopyWith` (a changed copy of a readonly resource), and when to take each.
- "ORM Working Guide" says how MySQL and SQLite read text: which queries answer alike on both, which compare bytes on SQLite, and what an order by text costs there.
- "Search" says how a match and an order by text work on SQLite, which columns are sorted as text there, and how a search backend of your own gets both right.

### Changed
- The attribute reference says when an example is from a test. It quotes one only where no package uses the attribute in its own code.

## 2026.12.30.0435 — 2026-12-30

### Added
- A new page, "App Access per Site" (`platform/app-access`): how to turn an application on, off or restricted on one site, how to grant it to an account or a group from the command line, what closes with it, and how to make your own application follow it with `#[PartOfApp]`.
- "Outbound HTTP" has a part on proxies: which variables are read, what to name in `NO_PROXY`, and which proxies cannot be used inside the server.
- "Providers & Backends" describes how models are chosen from the provider's own list, the row of a provider that works from `.env`, and how a provider of your own offers its models (`ListsModelsInterface`).
- Shorter additions: how a changed foreign key is replaced ("Schema Sync, Not Migration Churn"), `refused_operations` in the answer of an update's dry run, how a project lets fewer callers into `/mcp`, and what a form says when its application is closed to the visitor.

### Fixed
- "Tenant Context Resolution" offered `header`, `path` and `query` as values of `TENANCY_STRATEGY`, which have no effect. It now says that the host decides, and shows how to take the tenant from a header, a path or a query with a provider of your own. **Check** your project if you followed the old page.
