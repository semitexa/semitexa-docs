---
id: runtime/worker-recycling
section: runtime
slug: worker-recycling
title: Worker Memory and Recycling
summary: How a long-lived Swoole worker is restarted: SWOOLE_MAX_REQUEST, the memory limit, the memory watchdog, and what happens to the requests a leaving worker is still answering.
order: 40
locale: en
status: published
verified_against: 2026.10.15.2225
keywords:
  - SWOOLE_MAX_REQUEST
  - SWOOLE_MAX_WAIT_TIME
  - PHP_MEMORY_LIMIT
  - SWOOLE_MEMORY_WATCHDOG_RATIO
  - SWOOLE_MEMORY_WATCHDOG_INTERVAL
  - SWOOLE_WORKER_NUM
  - SSR_DEFERRED_REQUEST_ROWS
  - SWOOLE_SESSION_TABLE_SIZE
  - WorkerMemoryWatchdog
  - InFlightRequests
---

# Worker Memory and Recycling

A Semitexa worker is a Swoole process that serves thousands of requests and holds every open SSE stream for its whole life. Three settings decide when one is replaced by a fresh process. All three go through the same graceful exit, described at the end of this page.

## The memory limit

`PHP_MEMORY_LIMIT` (scaffold default `512M`) is handed to the server as `php -d memory_limit=…` by `docker-compose.yml`. It is a per-worker limit, not a per-request one, so PHP's usual `128M` is too small: at that size workers die under load, mid-request.

`bin/semitexa system:doctor` reports the configured value (check `server.worker-memory`) and warns below `256M`. It reads `PHP_MEMORY_LIMIT`, not the CLI's own `memory_limit`: a CLI process can run with a different limit from the server, and on one production host the CLI said `128M` while every worker ran with `256M`.

With `SEMITEXA_METRICS_ENABLED=1`, `/metrics` shows the figures of the worker that answered, named by `worker_pid`: `worker_memory_usage`, `worker_memory_limit` and `worker_memory_watchdog_threshold`. Ask a few times to see more than one worker.

## Shared memory in a small container

Before the first visitor the server creates tables in memory its workers share: sessions, live streams, pages whose deferred blocks are on their way. Every row costs about 4 KB from the start, with nothing in it, so on a small plan the number of rows matters more than anything stored in them. A server with two workers and the default limits holds about 190 MB of it.

The tables follow what the server may hold, so tell it. With Redis and

```
SWOOLE_WORKER_NUM=2
SSE_MAX_CONN_GLOBAL=50
SSR_DEFERRED_REQUEST_ROWS=256
```

the same server held 31 MB, measured in December 2026. `SSE_MAX_CONN_GLOBAL` times the number of workers is about the most live streams the server holds, so this one serves a hundred open pages. The cap is soft: workers that admit at the same moment can pass it by fewer streams than there are workers. `SSR_DEFERRED_REQUEST_ROWS` (default `4096`, at least `256`) is the number of pages waiting for their deferred blocks; past about 60% of it a page draws those blocks at once, which is slower and never wrong.

With Redis the session table is made small by itself. Without Redis it is where sessions live: keep `SWOOLE_SESSION_TABLE_SIZE` (default `4096`) well above the number of sessions active within `SESSION_LIFETIME` (an hour by default): each keeps its row that long after its last request, and a table with no room left, at about 70% of its rows, ends the sessions closest to their expiry to take a new one: those visitors are signed out. A size given by hand, there or in `SWOOLE_SSE_DELIVER_TABLE_SIZE`, is always used as it is.

## Recycling after N requests

`SWOOLE_MAX_REQUEST` (default `10000`) restarts a worker after about that many requests: each worker picks its limit between that number and half as much again, so workers that started together do not leave together. `0` turns it off. It bounds slow leaks. It does nothing for a worker that stops taking requests, for example one wedged on a blocking read: that worker never reaches the count.

A worker warns its clients before it goes. Near its limit it answers with `Connection: close`, and it leaves 100 ms later. A client that honours the header reconnects, to another worker or to the one that takes its place, and loses nothing. A connection that was idle in those 100 ms hears nothing and is closed as the worker leaves, and a request longer than that hears nothing either, so slow routes gain less from this than fast ones.

A keep-alive connection also ends after a tenth of `SWOOLE_MAX_REQUEST` requests, so load keeps reaching the worker that replaced the last one. Without that, clients stay on the workers they moved to and the new one sits idle. A connection the worker told to go this way is closed by the server a second later if the client has not left, unless a stream is still writing to it.

One worker goes the same way, but no other serves meanwhile: new connections wait until the requests it is still answering are done and the next one has booted (about 0.2 s on a small site). Open streams are cut: a browser's `EventSource` reconnects by itself, any other client has to. See [Run at least two workers](#run-at-least-two-workers).

## The memory watchdog

Every `SWOOLE_MEMORY_WATCHDOG_INTERVAL` seconds (default `10`) a worker compares `memory_get_usage(true)` with `SWOOLE_MEMORY_WATCHDOG_RATIO` of its limit (default `0.8`). Past it, the worker logs what it was holding (memory, coroutine count, where its coroutines are parked) under the `lifecycle` channel and stops itself. The manager starts a replacement and the other workers keep serving. It is not counted as a crash.

Set `SWOOLE_MEMORY_WATCHDOG_RATIO=0` to turn it off. With no memory limit (`-1`) it has nothing to measure against and stays off.

## Run at least two workers

The replacement comes from Swoole's manager, and the other workers serve while it boots. With `SWOOLE_WORKER_NUM=1` there are no others: while the one worker is recycled nothing serves, and every open connection, SSE streams included, is cut. With `SWOOLE_MAX_REQUEST=0` as well, Swoole runs that worker without a manager at all, so a watchdog recycle or a fatal error ends the server process. Docker's restart policy starts the container again, but until it is up requests are refused.

So in production run two or more (the scaffold sets `4`). With `APP_ENV=prod` and one worker, `bin/semitexa server:start` warns before it starts the containers, and `system:doctor` warns in check `server.worker-count`. In development one worker is allowed and doctor only says what it would mean.

## What a leaving worker does with its requests

Whatever started it (the request count, the watchdog, a reload), a leaving worker drains:

- Timers are cleared and background coroutines (subscribers, warm-ups, timer bodies) are cancelled at once, so nothing holds the worker past its exit timeout.
- A request being answered, and any coroutine it spawned, is left to finish for up to nine seconds: one second less than `SWOOLE_MAX_WAIT_TIME` (10 by default, 2 to 300), the time the manager waits before it kills the worker. One still running after that is cancelled and answers 500. It was two seconds of three until October 2026: a long request (a slow report, a sync chain of handlers) was cancelled at every recycle. A stream is cut at once whatever the setting, so only requests hold a leaving worker that long; raise it for routes that run longer, and expect `server:stop` and a reload to wait as long for a request still running. Docker waits `stop_grace_period` (30 s in the project's `docker-compose.yml`) before it kills the container, so a value above about 25 needs that raised too, or the kill lands on the server's own shutdown.
- An SSE stream is cancelled at once: it would never end by itself.

A connection that reaches a worker as it leaves can still get an empty reply. That happens inside Swoole, and the client should retry it as any dropped connection.
