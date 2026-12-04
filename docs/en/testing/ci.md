---
id: testing/ci
section: testing
slug: ci
title: Tests in CI
summary: The two commands any CI job runs on a Semitexa project, what the runner needs, which runner shapes are proven, and the pipeline make:ci writes for GitHub or GitLab. The framework ships no pipeline file.
order: 50
locale: en
status: canonical
verified_against: 2026.12.03.0000
keywords:
  - CI
  - continuous integration
  - test:run
  - install
  - GitHub Actions
  - GitLab
  - Docker
  - docker:dind
  - make:ci
---

# Tests in CI

A Semitexa project ships no pipeline file, for any host. Its checks are two
commands, and every CI service can run them:

```bash
bin/semitexa install    # composer install, inside a container
bin/semitexa test:run   # PHPUnit, then the E2E (Playwright) phase
```

`install` is needed because a CI job starts from a clean checkout of your
repository. `vendor/` and `.env` are ignored by git, so neither is there, and
`test:run` would have no code to run. No `.env` is needed: the commands read
`.env.default`, which is committed.

`test:run` exits non-zero when a phase fails, which fails the job. It runs:
1. PHPUnit, against a test database it creates in the project's own MySQL
   container;
2. the E2E specs (`src/modules/*/tests/E2E/*.spec.ts`), on an app and a database
   of their own (see [E2E Data](./e2e-data.md)).

A run that names test paths or a `--filter` runs PHPUnit only.

## Write the pipeline

`bin/semitexa make:ci` writes the pipeline for the host you name, and only when
you ask. Without `--write` it shows the file and writes nothing:

```bash
bin/semitexa make:ci --host=github --write   # .github/workflows/semitexa.yml
bin/semitexa make:ci --host=gitlab --write   # .gitlab-ci.yml, docker executor with docker:dind
bin/semitexa make:ci --host=gitlab --runner=shell --write   # .gitlab-ci.yml, shell executor
```

The file is yours after that; edit it freely. An existing file is left alone
unless you add `--force`.

## What the runner needs

- **A Docker daemon and Docker Compose v2.** Every phase runs in containers: the
  app image and the PHPUnit and Playwright runners are built on the runner, and
  MySQL, Redis and NATS are pulled.
- **Network access** to Docker Hub and Packagist.
- **About 2 GB of free memory** for the E2E phase. `test:run` prints the host's
  headroom before it starts E2E. With `SEMITEXA_E2E_REQUIRE_HEADROOM=1` it refuses
  to start below `SEMITEXA_E2E_MIN_AVAIL_MB` (2048 by default) instead of
  producing a red run that might be the host's fault.
- **Bind mounts that work.** The containers mount the project directory, so the
  daemon must see the same path the job sees.

PHP, Composer and Node are not needed on the runner.

## Runner shapes

| Runner | Status |
|---|---|
| A VM with its own Docker daemon (GitHub-hosted `ubuntu-latest`, a GitLab shell executor on a VM, a self-hosted machine) | **Proven.** Every Semitexa release runs both commands in a clean checkout of a new project on a GitHub-hosted runner, with one E2E spec, and fails the release if either phase fails. |
| A container runner with its own daemon (GitLab docker executor with a `docker:dind` service) | **Proven.** Every release runs both commands in a clean checkout under `/builds`, from a job container that reaches a privileged `docker:dind` service over TCP, as GitLab's docker executor does. This is the shape `make:ci --host=gitlab` writes. |
| A container runner sharing the host's socket (`/var/run/docker.sock` mounted into the job) | Not expected to work. The daemon resolves mount paths on the host, where the job's directory does not exist. |

## GitHub Actions

```yaml
name: tests
on: [push, pull_request]
jobs:
  test:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - run: bin/semitexa install
      - run: bin/semitexa test:run
```

Playwright writes what it keeps of a failing spec (screenshots, traces) to
`var/test-results/e2e/`. Upload `var/test-results/` as a job artifact to read
them after a red run.

## GitLab

GitLab's docker executor runs the job in a container with no Docker daemon of
its own, so the job brings one: a `docker:dind` service. This is what
`make:ci --host=gitlab` writes:

```yaml
stages:
  - test

semitexa:
  stage: test
  image: docker:29-cli
  services:
    - name: docker:29-dind
      alias: docker
  variables:
    DOCKER_HOST: tcp://docker:2375
    DOCKER_TLS_CERTDIR: ""
    SWOOLE_BIND: 0.0.0.0
  timeout: 1h
  before_script:
    - apk add --no-cache bash curl git
  script:
    - bin/semitexa install
    - bin/semitexa test:run
```

- **The runner must be privileged** (`privileged = true` in its
  `config.toml`), which `docker:dind` needs. GitLab.com's Linux runners are.
  A privileged job has root on the runner host, so on a runner of your own
  use a dedicated one, ideally a fresh VM per job, and let only trusted
  jobs run on it (protected branches, for example).
- **The mounts resolve because GitLab shares `/builds`** between the job and
  its services, so the daemon sees the project where the job does.
- **`SWOOLE_BIND: 0.0.0.0`** publishes the app's port on every interface of
  the daemon's container. The default, `127.0.0.1`, is the daemon's own
  loopback, which the job (another container) never reaches.
- **A runner host with Ubuntu's `mysql-server` installed** carries an AppArmor
  profile for `/usr/sbin/mysqld`. That profile also confines the MySQL nested
  under dind, which then cannot read its config and never becomes healthy.
  Unload it on that host:
  `ln -sf /etc/apparmor.d/usr.sbin.mysqld /etc/apparmor.d/disable/ && apparmor_parser -R /etc/apparmor.d/usr.sbin.mysqld`.
  That also lifts the confinement from the host's own MySQL, if it runs one:
  a runner host is better without one.

**The daemon in this file takes connections without TLS** (`tcp://docker:2375`,
`DOCKER_TLS_CERTDIR: ""`). That is safe where the job's network is its own:
GitLab.com, or a self-managed runner with per-job networking
(`FF_NETWORK_PER_BUILD`). On a self-managed runner whose jobs share Docker's
default bridge, another job could reach this daemon and what it runs. There,
turn per-job networking on, or switch the service to TLS: drop
`DOCKER_TLS_CERTDIR: ""` and use `DOCKER_HOST: tcp://docker:2376` with
`DOCKER_TLS_VERIFY: 1` and `DOCKER_CERT_PATH: /certs/client`, as GitLab's
[Docker executor guide](https://docs.gitlab.com/ci/docker/using_docker_build/) describes.

A runner with a shell executor on a host with Docker needs none of this:
`make:ci --host=gitlab --runner=shell` writes the two commands alone. Put that
runner's tag under `tags`.

## What your agent runs

`bin/semitexa ai:verify --files=<changed files>` is the check an AI agent runs
on its change before committing. It answers a different question than
`test:run`: whether this change is done, rather than whether the suite is
green. Running it in CI is not covered on this page.
