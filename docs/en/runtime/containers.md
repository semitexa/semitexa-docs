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
  - disable_functions
  - read_only
  - docker-compose.site.yml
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

The project's `Dockerfile` builds two images with the same PHP and the same Swoole, compiled once:

- `cli` has everything: imagick, pcntl, pcov, composer, git, ssh, node, the compiler. Commands, the worker and the tests run in it. It is the last stage, so a build that names no stage gives this one.
- `http` has what answering a request takes: the same extensions but imagick, pcntl and pcov, and none of the tools. It was 206 MB where the full one was 846 MB, and a site took about 5 MB less memory in it. The site starts no program there and changes no code: see [below](#what-the-site-may-do-in-its-own-image).

The site uses the second one with

```dotenv
HTTP_IMAGE=http
```

in `.env` and `bin/semitexa server:restart`. A new project has the line. A project from before keeps the full image until it adds it: its own pages may call something the small image does not have. PHPStan reports such a call as `semitexa.cliOnly`; ask it about the whole project once before the switch:

```bash
bin/semitexa sh -c 'vendor/bin/phpstan analyse --memory-limit=1G'
```

Where the project's compose files are changed:

- An image named for `app` in `docker-compose.override.yml` stays the image of commands; the site still takes `http` when `HTTP_IMAGE=http` is set. Without the line everything is as before.
- A Dockerfile of the project's own needs a stage named `http` before `HTTP_IMAGE=http` can work. So does one that the override names. Where there is none, or the override chooses a `target` itself, the site stays in the image it had.
- Keep a limit of the site or the worker in one place, `.env` or the override. With `deploy.resources.limits` there, Docker Compose refuses two that differ. With `mem_limit` or `cpus` the override's holds, and a `mem_limit` above the one in `.env` is refused. A command has the limits of `CLI_MEMORY_LIMIT` and `CLI_CPUS` when one of them is set, and those of the override when neither is.

## What the site may do in its own image

A page with a hole runs somebody else's PHP. In the `http` image that PHP has little to work with. `HTTP_IMAGE=http` chooses it where the project's `Dockerfile` has the stage; with an older one the site keeps the image it had, and none of this holds:

- **It starts no program.** `exec`, `shell_exec`, `system`, `passthru`, `popen`, `proc_open`, `pcntl_exec` and `dl` do not exist in the site. Swoole's `Process::exec()` and `Coroutine\System::exec()` are methods, which `disable_functions` does not reach, so the kernel refuses them: a small library in the image sets a seccomp filter when PHP starts, and every process the server makes has it for good.
- **It loads no library.** `Pdo\Sqlite::loadExtension()` is `dl()` by another name; a server worker is refused the file, and memory it wrote cannot be made executable afterwards. OPcache's JIT writes code as it runs, so it stays off in the site.
- **It changes no code.** The project is mounted for reading only, and so is the rest of the container. The site writes in `var`, in `public/assets/ssr`, and in `/tmp` and `/dev/shm`, which are in memory and count in `HTTP_MEMORY_LIMIT`. Uploads wait in `/tmp`, which holds 256 MB. A PHP file put there is not run by its address: the server knows routes, not files.
- **It hands no code to a command.** Compiled templates and the maps of the code are PHP files, so the site keeps its own in `var/cache/site`, and a command reads others. Nor does it write through a command that runs beside it: a server worker may write only in what its container has mounted for writing (Landlock).
- **Its container has no Linux capabilities** and can gain no privileges.

Commands and the worker have none of this: `composer`, `make:*` and the tests work as before. So does your editor, since the files on your machine are the same ones, and `server:reload` reads what you changed (`server:restart` for a file the server's master had loaded: the reload says so).

What the kernel cannot do is said in the site's log at its start, and the site starts all the same. The filters need an x86-64 or ARM processor. Landlock needs Linux 5.19 or newer; without it a page can reach the project through a command, but only while one runs.

It does not make a hole harmless. Code inside a page still reads what the site reads, `.env` and the database with it, still writes files in `var`, and the site itself still runs the compiled templates it finds in its cache.

A page that keeps files elsewhere in the project needs its directory named, in `docker-compose.override.yml`:

```yaml
services:
  app:
    volumes:
      - ./data:/var/www/html/data
```

Make the directory first, or Docker makes it as root's and the site cannot write there. `SSR_TEMPLATE_ASSETS_PATH` outside `public/assets/ssr` is such a directory too. A larger `/tmp` is `tmpfs: ["/tmp:size=1g"]` in the same file. PHP's DNS functions (`checkdnsrr()`, `dns_get_record()`) and `mail()` are not Swoole's here: a call holds its worker until it ends, and `mail()` sends nothing, since it starts a program. Send with [`semitexa/mail`](mail.md).

A page that has to start a program leaves that to a command, as [below](#what-a-request-may-not-do).

## Limits

Nothing is limited until it is set in `.env`:

```dotenv
HTTP_MEMORY_LIMIT=3g
HTTP_CPUS=2
WORKER_MEMORY_LIMIT=1g
WORKER_CPUS=1
CLI_MEMORY_LIMIT=75%
CLI_CPUS=2
```

- Memory is written as Docker writes it: `512m`, `2g`. Processors may be a fraction: `0.5`. The limit of commands may also be a share of the machine's memory; a new project has `75%`.
- `server:restart` applies the site's and the worker's. A command reads its own each time.
- A value that cannot be read (`HTTP_MEMORY_LIMIT=75%`, `HTTP_CPUS=0,5`) is refused in the words of Docker. A full `server:restart` asks before it stops anything: Compose whether it can read the files, and, where `.env` limits the site or the worker, Docker whether it takes a container with these limits. More processors than the machine has are refused too. Where a `docker-compose.yml` of the project's own, from before the limits, does not read them, `server:start` and `server:restart` say that nothing is limited. A value of `CLI_MEMORY_LIMIT` or `CLI_CPUS` that is no limit (`0%`, `0,5`) is named in a warning, and the command runs without it.
- The worker's limit is for all its roles together. Drawing one picture can take up to 500 MB.
- `HTTP_MEMORY_LIMIT` holds every process of the server. Keep it above the number of server workers times `PHP_MEMORY_LIMIT`, or a worker is ended before PHP can say which request was too large. See [Worker Memory and Recycling](worker-recycling.md).

What happens past the limit:

- **A command** is ended, and `bin/semitexa` names the limit and the line of `.env` that raises it.
- **A role of the worker** is ended, named in the worker's log and started again. A picture that ended it is tried again once its lease of five minutes is over, and is given up after its last attempt.
- **The site** loses one process, usually the server worker that grew, with the requests it held; the server starts another. Where the main process is the one that is ended, Docker starts the container again.

Without any limit the order is the same where the machine itself is short: commands wait for the processor and are ended first, then the worker, and the site usually last.

## A small site

A worker that only waits takes about 50 MB, more than a small site itself. With

```dotenv
EVENTS_ASYNC=0
WORKER_ON_DEMAND=60
```

the worker's container keeps a shell of 1.4 MB, and PHP starts when there is work. A site with a queue to read (`EVENTS_ASYNC=1`, mail, webhooks) keeps the worker that waits, whatever the second line says; without a queue, queued listeners run in the site after it has answered. [Workers and Scheduling](../cli/workers-scheduling.md) says what it looks at and how late a job can start.

A picture is not kept waiting for the next look. A request that leaves one also leaves a file, `var/run/work/media-work`, and the shell starts `media:work` within a second or two. `semitexa/media` does that itself, after the row is committed, with

```php
use Semitexa\Core\Queue\WorkWaits;

WorkWaits::for('media:work');
```

The file is named after the command, with a hyphen for the colon. The scaffold's worker looks for this one only; a host of your own may look for others. Nothing is written where `WORKER_ON_DEMAND` is not set, and a file that could not be written costs only the promptness: the next look finds the work.

### A host that starts containers itself

A server with many small sites may have no `worker` container at all. Its own agent does the same for each site, whose `.env` has the two lines above: without the second no file is left.

1. Once after each deploy, ask `vendor/bin/semitexa worker:processes` what the site needs. Each line is a pause and a command: `scheduler:plan`, `scheduler:work <pool>` for every pool a job names, `media:work`. Anything else is a queue to read, and that site needs a worker that waits.
2. Every so many seconds as `WORKER_ON_DEMAND` says, or at the time the next job is due, run each of them, all but `scheduler:plan` with `--until-idle`. Each takes turns of its own, as in the scaffold's worker: a job that runs for minutes must not hold up the planning, or a job with `misfirePolicy: skip` is planned too late and dropped. `media:work` belongs to them although it has a file: a picture whose drawing was ended by the limit is tried again by the next look, and leaves no new file.
3. When a file appears in the site's `var/run/work`, remove the file first, then run the command it is named after in a container of the full image, with the site's directory and its limits: `docker run --rm … vendor/bin/semitexa media:work --until-idle`. Work left while the command runs leaves the file again.

They end by themselves when nothing is left, so most of the time a site has none of these containers, and never more than one for each line. One `media:work` at a time is enough; its limit is what one picture of that site may take.

## What a request may not do

A request reads what it needs, writes down what is to be done, and answers. The work is done by a command:

| Instead of | In a request | The work |
|---|---|---|
| drawing or resizing a picture | read its size with `ImageReaderInterface` (`semitexa/media`), queue the variants | `media:work` |
| starting a process, `exec()` | write a row, or dispatch a queued event | a [scheduled job](scheduler.md), or a [queued listener](../events/queued.md) where events leave the site |
| `pcntl_*` | nothing: the server's image has none | a command |

A queued listener is no command by itself. A worker runs it where its transport is NATS or the database. With `in-memory`, which is what `EVENTS_ASYNC=0` gives and the light set has, it runs in the site's own process after the answer, where there is no imagick and every other visitor of that server worker waits for it. Write a row there, and let a scheduled job take it.

A class that does such work is marked, and so is the contract it is injected by:

```php
use Semitexa\Core\Attribute\CliOnly;

#[CliOnly]
final class PosterRenderer
{
}
```

`eval()` is reported in all the code PHPStan reads, commands too (`semitexa.noEval`): it runs whatever text reaches it, and no setting of PHP switches it off.

For the work of commands PHPStan holds the line, with a rule every project gets from `semitexa/core` (`semitexa.cliOnly`): a class without the mark draws nothing with imagick, starts no process, and neither injects, builds, calls statically nor gets from the container a marked class. A marked class whose contract has no mark is reported too. A console command, a test and an anonymous class may, and the development packages (`semitexa/dev`, `mcp-dev`, `project-graph`, `update`) are not looked at. Calling `pcntl` is let through in a class that asks `function_exists()` or `extension_loaded()` for it first and works without.

The rule reads classes, not what happens when they run: a class name in a variable, or a library in `vendor` that starts a process itself, is not seen. The `http` image is the second check, since what is not there cannot be called.
