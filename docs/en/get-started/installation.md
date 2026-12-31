---
id: get-started/installation
section: get-started
slug: installation
title: Installation
summary: Create the project with the one-line installer, start it, create the database tables, and know what the installer changes outside the project.
order: 10
locale: en
status: canonical
verified_against: 2026.12.03.0000
keywords:
  - install.sh
  - orm:sync
  - bin/semitexa
  - .env.default
  - .env
  - self-test
  - routes:list
demo_preview: get-started-playbook
recommended_runtime_panels:
  - install-checklist
  - boot-verification
---
# Installation

Installation in Semitexa should end with a running runtime and a trustworthy operator shell, not with half-finished setup notes.

## Prerequisites

- Docker with Compose v2, and a user that can run `docker` without `sudo` (on Linux: the `docker` group).
- No PHP and no Composer on the host. PHP 8.4 + Swoole 6 and Composer run inside the containers.

## Canonical flow

Run from the parent directory of where the project should live:

```bash
curl -fsSL https://semitexa.com/install.sh | bash -s my-project
cd my-project
bin/semitexa server:start
bin/semitexa orm:sync
```

1. The installer creates `my-project/` with the Semitexa scaffold and picks the app port.
2. `server:start` builds the image and starts the stack. The first run takes about a minute because Composer installs the dependencies in the `setup` container. When the app is up it prints its URL.
3. Open that URL: `http://<project>.localhost:9502`, where `<project>` is the Compose project name, or else the project directory's name, written as one DNS label (`my-project`). Browsers resolve any `*.localhost` name to this machine themselves. If 9502 was busy at install time, the installer chose a free port in 9501–9599 and wrote it to `.env` as `SWOOLE_PORT`. `http://localhost:<port>` opens the app too, but not the developer tools; see [Who can open the Observatory](../cli/ai-tooling.md#who-can-open-the-observatory).
4. `orm:sync` creates the database tables. The installed stack runs MySQL, Redis and NATS next to the app.

`.env.default` is the committed baseline. Create or edit `.env` only for overrides on this machine, and do not commit it.

## A small site: the light set

For a site of server-rendered pages that shares its server with others, add `--essential`:

```bash
curl -fsSL https://semitexa.com/install.sh | bash -s my-site --essential
cd my-site
bin/semitexa server:start
bin/semitexa orm:sync
```

The project starts from [`semitexa/essential`](https://github.com/semitexa/semitexa-essential) in place of `semitexa/ultimate`: ten Semitexa packages, SQLite and Redis, no MySQL and no NATS container. On one site of ours, measured with 192 MB of memory, one CPU and one server process, the application took 44 MB at rest against 61 MB with the full set, and answered as many pages a second.

- The packages are the same ones at the same versions. A project grows by a package at a time: `bin/semitexa sh -c 'composer require semitexa/media'`, then `bin/semitexa server:restart` and `bin/semitexa orm:sync`. That one is for uploads, `semitexa/rbac` for signed-in pages, `semitexa/cms` for an admin. The README of `semitexa/essential` lists what each brings. With `semitexa/cms` most of the saving is gone.
- The settings that make it light are in `.env.essential`. Commit that file: `.env` is not committed, and the first `bin/semitexa` command in a clone makes it from `.env.essential`.
- The site runs in an image of its own, without imagick and the tools only commands use (`HTTP_IMAGE`). `semitexa/media` needs no change there: it draws pictures in the worker. See [The Site, the Worker and Commands](../runtime/containers.md).
- No worker process waits in memory: scheduled jobs are looked at once a minute (`WORKER_ON_DEMAND`). A package that brings a queue gets the resident worker back at the next `server:restart`.
- The starter page is the `Welcome` module. The agent tools (`ai:verify`, `make:page`) are not in the light set: `bin/semitexa sh -c 'composer require --dev semitexa/dev'` and `bin/semitexa server:restart` add them.

## What the installer changes outside the project

- **Port registry.** The app is registered in `~/.semitexa/router/registry/apps/<uuid>.env`, so Semitexa projects on the same machine never claim the same port. `bin/semitexa local-app:list` shows the entries; `local-app:remove` deletes one.
- **Local domain (optional).** A `<name>.test` domain is opt-in: the installer asks (default **No**), and a non-interactive or `--start` run never sets one up unless you pass `--local-domain`. Accepting it needs `sudo`, changes system DNS (systemd-resolved / `/etc/resolv.conf`) or `/etc/hosts`, and starts shared router containers that bind host port 80. See [Local Domain](local-domain.md) to add one later.

## Verify the install

```bash
bin/semitexa self-test
bin/semitexa routes:list --json
```

- `self-test` checks that Docker and Compose are installed, that the project files exist (`docker-compose.yml`, `Dockerfile`, `server.php`, `.env.default`, `composer.json`, `vendor/bin/semitexa`), and which CPU architecture you are on (AMD64 and ARM64 are supported). It also says whether the app container is running. It does not send a request to the app.
- `routes:list` shows the discovered routes; the starter `Hello` module answers `/`.
- Load the printed URL in a browser.
- `bin/semitexa logs:app` shows the application log when something fails.

When a new release comes out, [Upgrading](upgrading.md) moves the project to it with `bin/semitexa update`.

## Why this matters

If the first boot path is ambiguous, every later problem becomes harder to diagnose. Semitexa should feel operationally legible from the first hour.
