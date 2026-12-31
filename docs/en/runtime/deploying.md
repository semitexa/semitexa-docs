---
id: runtime/deploying
section: runtime
slug: deploying
title: Deploying and Updating a Server
summary: Put a project on a fresh Ubuntu server with update:packages:bootstrap-remote, keep its semitexa/* packages current with update:packages:auto and a systemd timer, and know what a failed deploy rolls back and what no deploy does.
order: 100
locale: en
status: canonical
verified_against: 2026.10.20.0340
keywords:
  - update:packages:bootstrap-remote
  - update:packages:check
  - update:packages:auto
  - update:packages:materialize
  - SEMITEXA_REMOTE_DEPLOY_TARGETS
  - SEMITEXA_AUTO_DEPLOY_ENABLED
  - SEMITEXA_AUTO_DEPLOY_SOURCE
  - SEMITEXA_AUTO_DEPLOY_HEALTHCHECK_URL
  - SEMITEXA_AUTO_DEPLOY_RESTART_COMMAND
  - install-auto-deploy-systemd.sh
  - semitexa-auto-deploy.timer
  - required-settings
  - APP_SECRET
  - blocked.json
  - var/log/deployments
  - app:check
  - code:seal
  - SEMITEXA_SEALED_CODE
---

# Deploying and Updating a Server

A Semitexa server runs the same Docker Compose stack as a development machine. `bin/semitexa server:start` builds the image and runs `docker compose up -d --build`. The `app` container runs Swoole and publishes `SWOOLE_PORT` on the host. There is no separate production runtime.

`semitexa/update` adds four commands for servers:

| Command | What it does |
|---|---|
| `update:packages:bootstrap-remote` | the first deployment of a project to a fresh Ubuntu host, over SSH |
| `update:packages:check` | shows the auto-deploy settings and any newer `semitexa/*` release; changes nothing |
| `update:packages:auto` | updates the `semitexa/*` packages when it is enabled and a newer release exists |
| `update:packages:materialize` | writes a `composer.json` with exact `semitexa/*` versions |

These commands move the framework packages. None of them brings your own code (`src/modules/`) to a server after the first deployment. Upgrading a project by hand, with data patches and `.new` scaffold files, is described in [Upgrading](../get-started/upgrading.md). Every option is listed in the [update command reference](../reference/commands-update.md).

## Where the commands run

`bin/semitexa` runs every command except `server:*` in a container of its own, made from the `app` service and gone when the command ends. While the stack is up it joins the `app` container's network and processes. A project without `docker-compose.command.yml` runs it inside the `app` container, with `docker compose exec`, until `bin/semitexa update` brings the file. [The Site, the Worker and Commands](containers.md) has the rest. Three things follow:

- Settings are read from the container's environment first, then from `.env.default` and `.env`. The container's environment is fixed when the container is created. A command in a container of its own has today's values. The running site has those it was started with, and a server worker started since then also reads the lines `.env` has gained; so does a command that runs inside the site's container by `exec`. After changing or adding a setting of the site, recreate it with `bin/semitexa server:restart app`.
- The health check of `update:packages:auto` is fetched from inside the container; the systemd wrapper's, after its restart, from the host. A URL both can reach is the published one, such as `http://127.0.0.1:9502/health` with your `SWOOLE_PORT`.
- Only tools in the image are available. The scaffold image has `composer`, `git`, `tar` and the SSH client (`ssh`, `scp`). It has no Docker CLI and no `sshpass`.

`bin/semitexa` also runs the containers as the uid of whoever calls it, unless `SEMITEXA_UID` and `SEMITEXA_GID` are set (under rootless Docker, as `0`). Run every command on a server as the same user.

## First deployment: `update:packages:bootstrap-remote`

Configure the target in the project's `.env`:

```dotenv
SEMITEXA_REMOTE_DEPLOY_TARGETS=deploy@203.0.113.10
SEMITEXA_REMOTE_DEPLOY_PATH=/srv/semitexa/my-project
SEMITEXA_REMOTE_DEPLOY_SSH_PORT=22
SEMITEXA_REMOTE_DEPLOY_DOMAIN=my-project.example.com
```

| Setting | Default | Meaning |
|---|---|---|
| `SEMITEXA_REMOTE_DEPLOY_TARGETS` | none | comma-separated `user@host` targets. With none, the command asks for one and offers to append it to `.env`. With several, it asks which one. `--target` overrides it. |
| `SEMITEXA_REMOTE_DEPLOY_PATH` | `/srv/semitexa/<project directory name>` | the directory on the server. `--path` overrides it. |
| `SEMITEXA_REMOTE_DEPLOY_SSH_PORT` | `22` | a value outside 1–65535 falls back to `22` |
| `SEMITEXA_REMOTE_DEPLOY_DOMAIN` | none | written into the generated `.env` and into the deployment marker. Nothing else uses it. |
| `SEMITEXA_REMOTE_DEPLOY_SSH_IDENTITY_FILE` | none | a private key passed to `ssh` and `scp` as `-i`. Read like the other settings, `.env` included. |
| `SEMITEXA_REMOTE_DEPLOY_USE_PASSWORD` | `false` | `true` asks for the SSH password at once and offers no key (it needs `sshpass` locally); otherwise a key is tried first and the password is asked only when the server wants one. |

A host is letters, digits, dots and dashes, or an IPv6 address in brackets: `deploy@[2001:db8::10]`. A link-local address with a zone (`fe80::1%eth0`) is not accepted.

Then run it from a terminal:

```bash
bin/semitexa update:packages:bootstrap-remote
```

It needs an interactive TTY and `ssh`, `scp` and `tar` on the machine that runs it; password authentication also needs `sshpass`. Through `bin/semitexa` that machine is the `app` container, which has `ssh` and `scp`. An older project gets them with `bin/semitexa update`, which replaces a `Dockerfile` you never changed (a changed one gets `Dockerfile.new` to merge by hand), and `bin/semitexa server:restart`, which rebuilds the image. The container runs as your user's uid; when the image has no account for it, the command adds one, since `ssh` refuses to run without.

There is no `sshpass` and no SSH agent in the container, so authenticate with a key that has no passphrase. Name it with `SEMITEXA_REMOTE_DEPLOY_SSH_IDENTITY_FILE`; it must be readable inside the container and `chmod 600`, or `ssh` ignores it. Under the project directory, `.ssh/` is the place: it is in `.gitignore` and never packed into the artifact. Host keys the command accepts are kept in `var/ssh/known_hosts`, also never packed; the first connection to a server trusts its key (`StrictHostKeyChecking=accept-new`). The same run then uploads the project archive to that server, so on a network you do not trust add the server's host key to `var/ssh/known_hosts` before the first run (`ssh-keyscan <host>`, once `ssh-keygen -lf` of that line matches the fingerprint the server's own console prints for `/etc/ssh/ssh_host_ed25519_key.pub`): a known key that does not match is refused, `accept-new` or not.

### What it does

On your side, in order:

1. Asks you to type `DEPLOY NEW SERVER`.
2. Checks for `ssh`, `scp` and `tar`.
3. Connects with a key (`BatchMode=yes`, `StrictHostKeyChecking=accept-new`). If the error looks like an authentication failure and `sshpass` is installed, it asks for the password.
4. Reads `/etc/os-release` on the server. Only Ubuntu 20.04 and newer is accepted. Ubuntu 20.04 and 22.04 get their own script; 24.04 and anything newer get the 24.04 script.
5. Inspects the deploy path. A path that holds a `.semitexa-deployment.json` marker, a `docker-compose.yml`, or any file at all counts as initialized and is refused. `--force-reinitialize` overrides that after one more confirmation.
6. Packs the project into a `.tar.gz`, leaving out `.git`, `.env`, `vendor`, `node_modules`, `.phpunit.cache`, `var/cache`, `var/log`, `var/run`, `.idea`, `.claude` and `.codex`. When `composer.release.json` exists (see [Exact versions](#exact-versions-updatepackagesmaterialize)), it packs a release instead: `vendor/` included, `packages/` and `composer.lock` left out, and that manifest as `composer.json`.
7. Prepares the server's `.env`: the file given with `--remote-env-file`, or a new one with `APP_ENV=prod`, `APP_DEBUG=0`, a random `APP_SECRET` and the domain.
8. Uploads the archive, the scripts and the `.env` to `/tmp/semitexa-remote-bootstrap-<time>-<random>` on the server, runs the bootstrap and verify scripts, and removes that directory.

On the server, the bootstrap script needs root or passwordless `sudo`. It:

- runs `apt-get update` and installs `ca-certificates`, `curl`, `jq`, `tar` and `git` (the 24.04 script adds `php-cli`);
- installs Docker with Docker's install script when `docker` is missing, and the Compose plugin when Compose is missing, then enables the Docker service;
- with `--force-reinitialize`, runs `docker compose down --remove-orphans` and deletes the deploy directory. Named volumes, such as the MySQL data volume, are not deleted;
- unpacks the archive and checks for `bin/semitexa`, `composer.json` and `docker-compose.yml`;
- copies the `.env` in, owned by `root` with mode `600`;
- runs `bin/semitexa install` when `vendor/` is missing, then `bin/semitexa server:start` and `cache:clear`, as root;
- writes `.semitexa-deployment.json` with the time, the scenario, the path and the domain.

Every script refuses a relative deploy path, one with `..` or `.` segments, and system directories such as `/`, `/srv` or `/var`. With `--force-reinitialize` it deletes the deploy path only when an earlier bootstrap made it (it holds `.semitexa-deployment.json`) or it is empty; any other directory is refused.

The verify script passes when the marker exists and the `app` container is running. It sends no HTTP request.

Once a target is chosen, every run, successful or not, writes `var/log/deployments/remote-bootstrap-<YmdHis>.json` on your side, with the steps completed and the reason it stopped.

### What it does not do

- It is for a first deployment only. Running it against a used path needs `--force-reinitialize`, which deletes that directory.
- It sets up no TLS, reverse proxy, DNS record or firewall. The app answers plain HTTP on `SWOOLE_PORT`. The project's edge does TLS and the proxy once `EDGE_DOMAINS` is set: see [Serving on the internet, and behind Cloudflare](edge.md).
- It puts only `APP_ENV`, `APP_DEBUG`, `APP_SECRET` and the domain into the server's `.env`. Everything else comes from `.env.default`, including database credentials. Pass production values with `--remote-env-file`.
- It does not install the auto-deploy timer.

Because the stack was started as root and `.env` is readable only by root, run `bin/semitexa` on that server as root.

## Keeping a server updated

### Settings

Auto-deploy is off until you turn it on in the server's `.env`:

```dotenv
SEMITEXA_AUTO_DEPLOY_ENABLED=true
SEMITEXA_AUTO_DEPLOY_SOURCE=packagist
SEMITEXA_AUTO_DEPLOY_HEALTHCHECK_URL=http://127.0.0.1:8080/health
```

| Setting | Default | Meaning |
|---|---|---|
| `SEMITEXA_AUTO_DEPLOY_ENABLED` | `false` | only `true` (any case) turns it on; `1` or `yes` leave it off |
| `SEMITEXA_AUTO_DEPLOY_CHANNEL` | `stable` | the only channel; any other value becomes `stable` |
| `SEMITEXA_AUTO_DEPLOY_SOURCE` | `packagist` | `packagist`, `private` or `mixed`; any other value becomes `packagist` |
| `SEMITEXA_AUTO_DEPLOY_PRIVATE_REPOSITORY_URL` | none | a git repository whose newest stable tag counts as a release (`private` and `mixed` only) |
| `SEMITEXA_AUTO_DEPLOY_HEALTHCHECK_URL` | none | fetched after the restart; anything but a 2xx answer fails the deploy; each request waits up to 10 seconds, and the wrapper tries for about a minute and a half |
| `SEMITEXA_AUTO_DEPLOY_RESTART_COMMAND` | none | a shell command run from the project root instead of the built-in restart |
| `SEMITEXA_AUTO_DEPLOY_HOME` | none | exported as `HOME` for the commands the deploy runs |
| `SEMITEXA_AUTO_DEPLOY_COMPOSER_HOME` | none | exported as `COMPOSER_HOME` |
| `SEMITEXA_AUTO_DEPLOY_GIT_SSH_COMMAND` | none | exported as `GIT_SSH_COMMAND` |
| `SEMITEXA_UPDATE_ACTOR` | `auto-deploy` | the actor written to the run journal |

The sources:

- `packagist` asks the public Composer registry for the newest stable version of each installed `semitexa/*` package. A package the registry does not know is skipped. When the registry does not answer, the lookup is tried once more, then reported as a warning.
- `private` runs `git ls-remote --tags` against the VCS repositories declared in `composer.json` for those packages, and against `SEMITEXA_AUTO_DEPLOY_PRIVATE_REPOSITORY_URL` when it is set.
- `mixed` does both, and the newer version of each package wins.

Installed versions are read from `vendor/composer/installed.json`, or from `composer.lock` when there is no `vendor/`. Packages installed from a path repository are listed separately and not checked for updates.

`/health` is answered by the server itself: `200` with `{"status":"ok", …}` from whichever worker takes the request. It does not check the database or which release is loaded.

### `update:packages:check`

```bash
bin/semitexa update:packages:check
bin/semitexa update:packages:check --json
```

It prints the settings, the version a deploy would move to, the reason, a table of package updates, and any packages skipped because they come from a path repository. When a source failed it says so: `Release discovery was DEGRADED — "no update" below may hide a newer release`. It changes nothing and always exits `0`.

### `update:packages:auto`

```bash
bin/semitexa update:packages:auto --json
```

When auto-deploy is off it ends with status `skipped`. With no newer release it ends with `noop`. It also ends with `noop`, without running composer, when `composer.json` pins every package that has a newer release at exactly the version installed; the reason names them. And it ends with `noop` while the newest releases are no newer than the ones a rollback backed out (see [Rolling back the last deploy](#rolling-back-the-last-deploy)). Otherwise it:

1. Takes `var/lock/semitexa-update.lock`, the same lock `bin/semitexa update` uses. If another run holds it, this run fails and the next tick tries again.
2. Starts a run-journal record.
3. Keeps a copy of `composer.json` and `composer.lock` in memory.
4. Runs `composer update 'semitexa/*' --with-all-dependencies --prefer-dist --no-dev --no-interaction --optimize-autoloader`, with `composer` from the `PATH` or `vendor/bin/composer`.
5. Compares every `semitexa/*` package in `composer.lock` with `vendor/composer/installed.json` and fails if one is missing or at another version. A `require-dev` package is not counted as missing: `--no-dev` takes it out of `vendor/` while `composer.lock` keeps it.
6. Asks `system:doctor --json`, on the new code, whether a setting the release requires is missing (see [A missing required setting](#a-missing-required-setting)). Then runs `orm:sync`, then `cache:clear`. When the server runs in the same container, `cache:clear` also reloads its workers.
7. Restarts: with `SEMITEXA_AUTO_DEPLOY_RESTART_COMMAND`, that command. Otherwise `docker compose restart`, but only when `docker-compose.yml` and the Docker CLI exist and the command is not running inside a container. Otherwise nothing, and the result says `restart_required: true`.
8. Fetches `SEMITEXA_AUTO_DEPLOY_HEALTHCHECK_URL` when it is set; a failure fails the deploy and rolls it back. After a restart in step 7 it tries four times, three seconds apart. Without one (inside the `app` container) it asks the workers `cache:clear` reloaded on the new `vendor/`. A deploy that passes keeps the `composer.json` and `composer.lock` it replaced in `var/update/rollback/` (`rollback_snapshot: kept` in the result), so the systemd wrapper's check after its restart can still roll it back with `update:packages:rollback`.

After step 5, when composer installed none of the newer releases (a constraint, or a pinned package a newer one needs, held them back) and `composer.lock` did not change, the run ends as `noop` there: no sync, no restart, and the reason says so. Composer still runs on each such tick until the constraints move.

The result is `updated`, `noop` or `failed`. The command exits `1` only for `failed`. With `--json` it prints one line of JSON, including `status`, `reason`, `selected_version`, `updated_packages`, `restart_required`, `restart_status`, `healthcheck`, `rollback`, `run_journal`, `release_set` and the source settings.

Through `bin/semitexa` the command runs inside the `app` container, so step 7 never runs `docker compose restart` there and the result says `restart_required: true`; the systemd wrapper below restarts from the host. Leave `SEMITEXA_AUTO_DEPLOY_RESTART_COMMAND` unset on such a project: it would run inside that container too, where there is no Docker CLI, so `bin/semitexa server:start` cannot work as a restart command.

`update:packages:auto` does not edit `composer.json`. Composer moves a package only as far as its constraint allows. A project created from `semitexa/ultimate` pins every `semitexa/*` package to an exact version, so there auto-deploy reports `noop` until the pins move: take a new release set with `bin/semitexa update` ([Upgrading](../get-started/upgrading.md)). Auto-deploy is for a project whose constraints let packages move (`^2026.10`, `*`). `updated_packages` in the result names each package's `deployed_version`, the version `vendor/` holds afterwards.

### The systemd timer

Install the timer as root, passing the project root:

```bash
cd /srv/semitexa/my-project
sudo vendor/semitexa/update/tools/install-auto-deploy-systemd.sh /srv/semitexa/my-project
sudo systemctl enable --now semitexa-auto-deploy.timer
```

The installer needs `bin/semitexa` in that directory and an existing user to run as. It writes `semitexa-auto-deploy.service` and `semitexa-auto-deploy.timer`, copies the wrapper script to `<project>/tools/run-auto-deploy-systemd.sh` (and the install.sh refresh script to `<project>/tools/refresh-install-sh.sh`), and runs `systemctl daemon-reload`. A run that takes longer than 30 minutes is stopped. A project path with a double quote, a backslash or a newline is refused; `%` and `$` in one are escaped for systemd. The copy in `tools/` is not refreshed when the package updates; run the installer again to refresh it.

| Variable | Default | Meaning |
|---|---|---|
| `SEMITEXA_AUTO_DEPLOY_UNIT_PREFIX` | `semitexa-auto-deploy` | the unit names |
| `SEMITEXA_AUTO_DEPLOY_TIMER_INTERVAL` | `15m` | time from the start of one run to the next |
| `SEMITEXA_AUTO_DEPLOY_SYSTEMD_DIR` | `/etc/systemd/system` | where the units are written |
| `SEMITEXA_AUTO_DEPLOY_RUN_AS_USER` | `root` | the service's `User=`; `HOME` is that user's home directory |
| `SEMITEXA_AUTO_DEPLOY_ENABLE` | `0` | `1` enables and starts the timers |

Pass them on the installer's command line, for example `sudo SEMITEXA_AUTO_DEPLOY_TIMER_INTERVAL=1h vendor/semitexa/update/tools/install-auto-deploy-systemd.sh /srv/semitexa/my-project`. Set `SEMITEXA_AUTO_DEPLOY_RUN_AS_USER` to the user that runs `bin/semitexa` for this project.

The timer first fires one minute after it starts (two minutes after boot), then `SEMITEXA_AUTO_DEPLOY_TIMER_INTERVAL` after each run started, with up to one minute of random delay. The service is `Type=oneshot`.

The installer also writes `semitexa-refresh-install-sh.service` and `.timer`. They are not for your project, and `SEMITEXA_AUTO_DEPLOY_ENABLE=1` leaves that timer off unless the project has a `packages/semitexa-ultimate` checkout, and turns off one an earlier install enabled.

Each tick runs the wrapper, which:

1. Runs `./bin/semitexa update:packages:auto --json`. When that fails, it stops with its exit code; first, if the deploy was rolled back and the result says `restart_required: true`, it runs `./bin/semitexa server:restart`, so every container goes back onto the restored release. A rollback that `FAILED` restarts nothing: `vendor/` is half-written then.
2. Reads `status` and `restart_required` from that JSON. It needs no PHP on the host, only `curl` (which the bootstrap installs).
3. When the status is `updated` and `restart_required` is true, runs `./bin/semitexa server:restart`, holding the update lock (`var/lock/semitexa-update.lock`, with `flock`), so a `bin/semitexa update` started meanwhile is refused as "already in progress" rather than having its container stopped mid-composer: it builds the image, then takes every container down and starts them again, so the `worker` container (the queue, scheduler and mail workers) runs the new code too. The app is down until it boots. Then it fetches the health-check URL from the host and wants a 2xx answer, trying six times, five seconds apart, up to about a minute and a half. It prints the URL without its query string or credentials, and passes it to `curl` on standard input, not on its command line. When the check fails, or the restart itself fails, it runs `./bin/semitexa update:packages:rollback --json` and exits `1`. When that answers `rolled_back` with `restart_required: true`, it first restarts the stack again, so every container runs the restored release. Later ticks do not deploy the releases it backed out (see [Rolling back the last deploy](#rolling-back-the-last-deploy)). Any other answer leaves the failing release in place, live or with the stack down when the restart failed, and the journal says so: the next tick finds nothing newer to deploy, so act on it.

Check and trigger it:

```bash
systemctl list-timers --all | grep semitexa
sudo systemctl start semitexa-auto-deploy.service
journalctl -u semitexa-auto-deploy.service -n 100 --no-pager
```

## When a deploy fails

Any failure after the lock is taken ends the run as `failed`, with the error as its `reason`. When `composer update` itself failed before changing `composer.lock` or `vendor/` (the repository unreachable, an expired token), there is nothing to roll back: `rollback` says `not needed`, and nothing restarts. Otherwise — a later step failed, or composer failed after rewriting the lock — the run rolls back:

1. It writes the saved `composer.json` and `composer.lock` back. If there was no lock before, the new one is deleted.
2. It runs `composer install --prefer-dist --no-dev --no-interaction --optimize-autoloader`.
3. It restarts the same way step 7 does. Where nothing restarts (inside the `app` container), it runs `cache:clear` instead, so the workers reload onto the restored `vendor/`, and the result says `restart_required: true` for the wrapper, which then restarts the stack.

`rollback` in the result says how far it got:

| Value starts with | Meaning |
|---|---|
| `performed` | files and `vendor/` are back on the previous versions, and the restart ran |
| `partial` | files and `vendor/` are back, but nothing restarted: the restart failed, or there was none to run (inside the `app` container the workers were reloaded with `cache:clear`). The systemd wrapper restarts the stack; without it, restart by hand |
| `FAILED` | the files could not be written, or `composer install` failed: `vendor/` is still on the new versions |

The rollback does not undo schema changes `orm:sync` made and does not repeat the health check. During the run the saved files are kept in memory only: a run killed mid-update has nothing to roll back from.

### A missing required setting

A doctor check can name the env settings it judges. `AppSecretDoctorCheck` names `APP_SECRET`, which is required outside `dev` and `test`. When such a check fails on the new code, the release needs a setting `.env` does not have. Left alone, the pages that need it would answer 500 at their first use.

- **`update:packages:auto` stops before `orm:sync` and rolls back**, as for any failed deploy. The database is untouched. The release is **not** written to `rejected.json`, because the release is fine.
- **The following ticks wait.** `var/update/rollback/blocked.json` records the release set, the missing settings and a hash of `.env`. While both still match, each tick ends as `noop`, and the reason names the setting. Fix `.env`, and the next tick tries again; a newer release does too. A setting given only through the process environment does not change the hash: delete `blocked.json` after setting it there. The process environment also wins over `.env`: an `APP_SECRET` set there, even empty, hides the one in `.env`. Fix or remove it, recreate the container (a restart keeps the old environment), and delete `blocked.json` here too: removing a process value changes `.env` no more than setting one does, so the marker still holds and the next tick would end as `noop`.
- **A marker that cannot be read stops the tick before composer.** So does a `.env` that cannot be read; the file stays where it is.
- **`bin/semitexa update` runs the same check** as its `required-settings` stage, after the packages and before the scaffold and the database. A missing setting ends the update with a non-zero exit. The message names the setting, the check, the `APP_ENV` it judged and the fix, for example `openssl rand -hex 32` for `APP_SECRET`.
- **A doctor that cannot answer does not block.** That covers an older core that names no settings, a crash, or a run past 120 seconds. You get a warning saying the check did not run.

The server also says it when it starts: with `APP_ENV` other than `dev` or `test` and an empty `APP_SECRET`, it prints an `[Semitexa] APP_SECRET IS NOT SET` block to stderr once, and starts anyway.

### Rolling back the last deploy

```bash
bin/semitexa update:packages:rollback --json
```

It takes the update lock, puts back the files kept in `var/update/rollback/` by the last deploy that passed, then runs the same `composer install` and restart steps as the rollback above, with `SEMITEXA_AUTO_DEPLOY_RESTART_COMMAND` when it is set. After a rollback, `release_set` in the result names the release now installed. Its `status` is:

| Status | Meaning |
|---|---|
| `rolled_back` | the previous release is back; `rollback` says how far it got, and `restart_required: true` means the stack still has to restart |
| `nothing` | no kept state; the deploy started with no `composer.lock`; or `composer.lock` has changed since that deploy wrote it, and going back would undo that change too |
| `failed` | another update run holds the lock, the lock file cannot be opened, or the rollback `FAILED` |

A rollback is used once: after it, the kept files are removed. The next deploy that passes keeps new ones. The command exits `1` only for `failed`. It writes a deployment log like a deploy does, but no run-journal entry: the journal keeps that deploy as a success.

With `vendor/` back on the older versions, the releases that were backed out look newer again. So the rollback writes the `semitexa/*` versions that deploy installed to `var/update/rollback/rejected.json` (`rejected: recorded` in the result), and `update:packages:auto` answers `noop` while no package has a release newer than its rejected version. One newer release of any package lifts the hold, and that run deploys like any other: composer installs what `composer.json` allows. The rejection holds even when the failure was passing (a Docker hiccup, a health URL down for a minute), and a `noop` exits `0`: the reason is in the journal and the deployment log only. To try the rejected releases again, delete that file.

Each run is recorded in two places:

- **Deployment log.** One JSON file per run in `var/log/deployments/`, named by UTC time (`2026-10-21T091500Z.json`). It holds the same fields as the `--json` output. It is written on every run, `skipped` and `noop` included; the newest 200 are kept and older ones removed (the `remote-bootstrap-*.json` logs in the same directory are not counted). If it cannot be written, the result says `deployment_log: unavailable: …` and the run's outcome stays as it was.
- **Run journal.** A row in `platform_update_run_journal` with kind `auto-deploy`, written only when a deploy is attempted. Its package deltas are what `vendor/` holds after a successful run (a package composer held back is left out) and what was attempted for a failed one. When the database is unreachable the row is skipped. Read it with `bin/semitexa update:history`.

## Exact versions: `update:packages:materialize`

```bash
bin/semitexa update:packages:materialize
bin/semitexa update:packages:materialize --write-root
```

It builds a manifest from `composer.json`:

- every `semitexa/*` package in `require` and `require-dev` gets the exact installed version;
- each path repository under `packages/semitexa-*` is removed when that package has an open license, and becomes an HTTPS `vcs` repository when its license is proprietary or missing. Other repositories are kept;
- `semitexa/dev` moves from `require-dev` to `require`;
- `minimum-stability` becomes `stable` and `prefer-stable` becomes `true`.

By default it writes `composer.release.json` (`--output` changes the path, inside the project). `--write-root` writes it over `composer.json` and keeps the previous file as `composer.dev-workspace.json`. It needs `composer.lock` to exist.

`update:packages:bootstrap-remote` builds a release archive whenever `composer.release.json` exists.

## When the code is part of an image

The commands above keep the code in a directory next to the containers. A host that builds one image per version, with the code inside, can make the start of a container much shorter.

At every start Semitexa looks through all source files for classes and their attributes. In a directory it remembers unchanged files between starts. In an image it cannot: unpacking gives every file a new change time, so each start reads all of them again and loads every class.

Write the map of the code as the last step of the image's build, when all code is in place, and say that the code does not change after it.

First keep the secrets out. `COPY` takes the whole project directory, and Docker does not read `.gitignore`: whoever can pull the image could read your keys. Semitexa ships no `.dockerignore`, so write one in the project root:

```
.env
.env.*
!.env.default
.ssh/
auth.json
.composer/
docker/edge/origin/
.git/
vendor/
var/ssh/
var/backups/
var/cache/
var/log/
```

Add any other file of yours that holds a secret or a visitor's data, a SQLite database for example. Do not leave out all of `var/`: `var/migrations/` belongs to the code. If Composer needs the `auth.json` for a private package, give it to that one step as a [build secret](https://docs.docker.com/build/building/secrets/), which stays in no layer.

```dockerfile
WORKDIR /var/www/html
COPY --chown=semitexa:semitexa . .
RUN composer install --no-dev --no-interaction --optimize-autoloader
ENV SEMITEXA_SEALED_CODE=1
RUN php vendor/bin/semitexa app:check && php vendor/bin/semitexa code:seal
```

- `--chown` names the user the project's `Dockerfile` runs as. Without it the files belong to root, and the server cannot write to `var/`.
- [`app:check`](../reference/commands-app.md) needs no database and no network, and stops the build when the code would not start.
- [`code:seal`](../reference/commands-code.md) writes `vendor/composer/semitexa_code_map.php`. It is beside Composer's own maps and not in `var/`, which is often a volume.
- `SEMITEXA_SEALED_CODE` counts only in the environment of the process, as the image's `ENV` sets it. Semitexa does not take it from the project's `.env`, but Docker Compose may: a service with `env_file: .env` gets every line of that file as its environment.
- `code:seal` stops with an error when it cannot read a directory of `src/`, or one of the files there that the next point names, so the build stops too.
- The map is read only while `SEMITEXA_SEALED_CODE` is on, and only by the PHP version, the extensions, the path and the installed packages it was made with, over the same `src/`: every file there that Composer can take code from (`.php`, `.inc`, `.hh`, each `composer.json`, and what `autoload.files` names), behind a link to a directory too. If any of them differs or cannot be read, the start looks through the files as before.
- So does a start where a class that did not load at the build loads now. Run `code:seal` in the environment the server has.
- Such a start is slow, and finds what a start without `SEMITEXA_SEALED_CODE` finds. Its log counts it as a skip, `[skip][SealedCodeMap]: 1`; with `BOOT_VERBOSE=1` it says why. If the reason is a directory that cannot be read, give the server its access back: one inside a module is passed over without a word, and its classes are missing.
- An app mounted at `src/modules` into an image sealed without it makes every start such a one: seal the image together with its app. Packages updated in place do the same until `code:seal` runs again.
- What a package in `vendor/` gains after `code:seal` is not discovered: a new class, or an attribute added to a class. A changed method body does run, because the class is still loaded from its file. Packages are compared by what Composer wrote about them, not file by file. The same goes for a package from a path repository, where `vendor/` holds a link to its working copy. Leave the variable off wherever the code can change: in development, and on a server that `update:packages:auto` updates.

## Is a deploy zero-downtime?

No. Nothing in these commands runs a second copy of the app, switches traffic, or rolls containers one at a time. There is one `app` container, and it publishes `SWOOLE_PORT` itself.

- `composer update` rewrites `vendor/` in place, in the directory the running workers load code from.
- `cache:clear` reloads the workers. A leaving worker gives each request it is answering up to `SWOOLE_MAX_WAIT_TIME` less one second (nine by default), and cuts its SSE streams at once ([Worker Memory and Recycling](worker-recycling.md)). A reload does not reload classes the server loaded before it started its workers. The notes on `server:reload` say a reload covers changes inside existing files, and that new, renamed or deleted classes need `server:restart`.
- `docker compose restart` stops and starts every container. Requests are refused while `app` is down.
- `bin/semitexa server:restart` runs `docker compose down` and then `up -d`; `server:restart app` recreates only the `app` container. Either way the app is down until the new container boots.

The systemd wrapper restarts the whole stack after a deploy that installed something and restarted nothing itself (`restart_required: true`), so every class is the new one in the app and in the workers; that restart is the outage. With `SEMITEXA_AUTO_DEPLOY_RESTART_COMMAND` set, that command is the restart and the wrapper does not restart again: it has to restart every container that loads `vendor/` (the `app` and the `worker` container), or the queue, scheduler and mail workers go on with the old code. Run by hand, `update:packages:auto` leaves it to you: `bin/semitexa server:restart`.
