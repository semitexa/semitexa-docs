---
id: runtime/containers
section: runtime
slug: containers
title: The Site, the Worker and Commands
summary: Three kinds of process, each in containers of its own: what runs where, the two images of one Dockerfile, how memory and processors are shared out in .env, and what may not be done inside a request.
order: 38
locale: en
status: published
verified_against: 2026.12.31.0130
keywords:
  - HTTP_IMAGE
  - HTTP_MEMORY_LIMIT
  - HTTP_CPUS
  - CLI_MEMORY_LIMIT
  - CLI_CPUS
  - WORKER_MEMORY_LIMIT
  - WORKER_CPUS
  - WORKER_ON_DEMAND
  - CliOnly
  - WorkWaits
  - imagick
---

# The Site, the Worker and Commands

A Semitexa project does three kinds of work, and each has containers of its own, so the memory and the processors of a machine can be shared out between them:

| | What it does | Container | Lives |
|---|---|---|---|
| the site | answers requests, holds live streams | `app` | all the time |
| the worker | queues, mail, pictures, the schedule | `worker` | all the time, or a shell that starts PHP when there is work |
| a command | `bin/semitexa <command>` | one of its own for each | until the command ends |

A command that takes too much memory is ended alone. The site is in another container and goes on answering.

A command still reaches the site as if it were beside it: it is in the site's network and among its processes, so `localhost` is the site, `mysql` and `redis` answer to their names, and `server:reload` finds the server. Starting a container costs 0.2 to 0.6 seconds a command, measured on one laptop in December 2026.

While the site is stopped, a command starts a container from the same service, with the same limits.

## Two images, one Dockerfile

The project's `Dockerfile` builds two images with the same PHP, the same Swoole and the same extensions, which are compiled once:

- `cli` has everything: imagick, pcntl, pcov, composer, git, ssh, node, the compiler. Commands, the worker and the tests run in it. It is the last stage, so a build that names no stage gives this one.
- `http` has what answering a request takes, and none of those. It was 206 MB where the full one was 846 MB, and a site took about 5 MB less memory in it.

The site uses the second one with

```dotenv
HTTP_IMAGE=http
```

in `.env` and `bin/semitexa server:restart`. A new project has the line. A project from before keeps the full image until it adds it: its own pages may call something the small image does not have. `bin/semitexa ai:verify` reports such a call as `semitexa.cliOnly`; look through the project's modules once before the switch.

Where the project's compose files are changed:

- An image named for `app` in `docker-compose.override.yml` stays the image of commands; the site still takes `http` when `HTTP_IMAGE=http` is set. Without the line everything is as before.
- A Dockerfile of the project's own needs a stage named `http` before `HTTP_IMAGE=http` can work.

## Limits

Nothing is limited until it is set in `.env`:

```dotenv
HTTP_MEMORY_LIMIT=1g
HTTP_CPUS=2
WORKER_MEMORY_LIMIT=1g
WORKER_CPUS=1
CLI_MEMORY_LIMIT=75%
CLI_CPUS=2
```

- Memory is written as Docker writes it: `512m`, `2g`. Processors may be a fraction: `0.5`. The limit of commands may also be a share of the machine's memory; a new project has `75%`.
- `server:restart` applies the site's and the worker's. A command reads its own each time.
- The worker's limit is for all its roles together. Drawing one picture can take up to 500 MB.
- `HTTP_MEMORY_LIMIT` holds every process of the server. Keep it above the number of server workers times `PHP_MEMORY_LIMIT`, or the container is stopped before PHP can say which request was too large. See [Worker Memory and Recycling](worker-recycling.md).

What happens past the limit:

- **A command** is ended, and `bin/semitexa` names the limit and the line of `.env` that raises it.
- **A role of the worker** is ended, named in the worker's log and started again. A picture that ended it is tried again once its lease of five minutes is over, and is given up after its last attempt.
- **The site** is started again by Docker.

Without any limit the order is the same where the machine itself is short: commands wait for the processor and are ended first, then the worker, and the site last.

## A small site

A worker that only waits takes about 50 MB, more than a small site itself. With

```dotenv
WORKER_ON_DEMAND=60
```

the worker's container keeps a shell of 1.4 MB, and PHP starts when there is work. [Workers and Scheduling](../cli/workers-scheduling.md) says what it looks at and how late a job can start.

A picture is not kept waiting for the next look. A request that leaves work also leaves a file in `var/run/work`, named after the command with a hyphen for the colon (`media-work`), and the shell starts that command within a second or two. In code of your own that is one line, called after the row is committed:

```php
use Semitexa\Core\Queue\WorkWaits;

WorkWaits::for('media:work');
```

It writes nothing where `WORKER_ON_DEMAND` is not set, and a file that could not be written costs only the promptness: the next look finds the work.

### A host that starts containers itself

A server with many small sites may have no `worker` container at all. Its own agent does the same two things for each site:

1. When a file appears in the site's `var/run/work`, remove the file first, then run the command it is named after in a container of the full image, with the site's directory and its limits: `docker run --rm … vendor/bin/semitexa media:work --until-idle`. Work left while the command runs leaves the file again.
2. Once a minute, or at the time the next job is due, run `scheduler:plan` and then `scheduler:work default --until-idle`.

Both end by themselves when nothing is left. One container at a time for each site is enough, and the limit on it is what one picture of that site may take.

## What a request may not do

A request reads what it needs, writes down what is to be done, and answers. The work is done by a command:

| Instead of | In a request | The work |
|---|---|---|
| drawing or resizing a picture | read its size with `ImageReaderInterface` (`semitexa/media`), queue the variants | `media:work` |
| starting a process, `exec()` | write a row, or dispatch a queued event | a [queued listener](../events/queued.md) or a [scheduled job](scheduler.md) |
| `pcntl_*` | nothing: the server's image has none | a command |

A class that does such work is marked, and so is the contract it is injected by:

```php
use Semitexa\Core\Attribute\CliOnly;

#[CliOnly]
final class PosterRenderer
{
}
```

PHPStan holds the line, with a rule every project gets from `semitexa/core` (`semitexa.cliOnly`): a class without the mark draws nothing with imagick, starts no process, and neither injects nor builds a marked class. A console command and a test may. Calling `pcntl` is let through in a class that asks `function_exists()` or `extension_loaded()` for it first and works without.

The rule reads classes, not what happens when they run: a class name in a variable, or a library in `vendor` that starts a process itself, is not seen. The `http` image is the second check, since what is not there cannot be called.
