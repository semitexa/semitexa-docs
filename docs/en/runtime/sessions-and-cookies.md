---
id: runtime/sessions-and-cookies
section: runtime
slug: sessions-and-cookies
title: Sessions and Cookies
summary: The session contract, where sessions are kept and what a request saves, typed session segments, flash messages, and reading and writing cookies.
order: 20
locale: en
status: canonical
verified_against: 2026.09.19.1020
keywords:
  - SessionInterface
  - SessionSegment
  - flash
  - setCookie
  - Swoole Table
  - Redis
---

# Sessions and Cookies

This document describes how sessions and cookies work in Semitexa: lifecycle, storage, API, and integration with the request/response pipeline (including Swoole).

---

## Overview

- **Session**: kept on the server, in Redis or in a Swoole Table, and identified by a 32-character cookie. A request reads its session when it starts and saves what it changed when it ends.
- **Cookies**: read from the incoming request; new cookies are queued in a **CookieJar** and sent in the response as `Set-Cookie` headers.
- **Request-scoping**: each request gets its own `Session`, `CookieJar`, and `Request`. Handlers receive the **same** `CookieJar` instance that the framework uses to send cookies, so any cookie set in a handler is included in the response. **Why:** so that cookies set in a handler are actually sent to the browser without mixing state between requests or losing them due to a different jar instance.

---

## Session

### Contract and implementation

- **Interface**: `Semitexa\Core\Session\SessionInterface`
- **Implementation**: `Semitexa\Core\Session\Session` (an in-memory bag over the store)

Session methods:

| Method | Description |
|--------|-------------|
| `get($key, $default)` | Read value |
| `set($key, $value)` | Write value |
| `has($key)`, `remove($key)`, `clear()` | Key presence / removal |
| `getId()` | Session id (32 hex chars) |
| `regenerate()` | New id after login (prevents fixation); applied on `save()` |
| `flash($key, $value)` | One-time message, kept until it is read |
| `getFlash($key, $default)` | Read and consume flash message |
| `getPayload($payloadClass)` | Typed segment (see below) |
| `setPayload($payload)` | Persist typed segment |
| `save()` | Save what this request changed (called by the framework at the end of the request) |

### Lifecycle

1. **Request start** (`Application::handleRequest`):
   - `initSessionAndCookies($request)` runs.
   - Session id is taken from cookie `SESSION_COOKIE_NAME` (default `semitexa_session`) if present and 32 chars; otherwise a new id is generated.
   - `Session` is created over the store in use (see [Storage](#storage)), and its data is read from there.
   - `Session`, `CookieJar`, and `Request` are stored in the **request-scoped container**.

2. **During request**:
   - Handlers (and other request-scoped services) receive `SessionInterface` and `CookieJarInterface` through properties marked `#[InjectAsMutable]`, never through the constructor. The container injects the **same** instances from the request-scoped cache (see [Request-scoped Session and CookieJar](#request-scoped-session-and-cookiejar)).

3. **Request end**:
   - `finalizeSessionAndCookies($request, $response)` runs: `session->save()`, then the session cookie is added to the CookieJar, and all `Set-Cookie` lines from the jar are attached to the response.
   - The Swoole server sends each `Set-Cookie` line via `rawcookie()` before other headers.

### Requests that run side by side

One browser often has several requests on their way: a page that is still loading, a form that is being saved, a live stream. Each of them saves only the keys it set or removed, over what the session holds by then, and leaves the others alone. The exception is `clear()`: the request that called it empties the whole session when it is saved, with what the others stored in the meantime.

What is under a key is not merged. Of two requests that change the same key, the later save holds, for the whole value. So a list that several requests add to loses entries; give each entry a key of its own, or keep the list in the database. A typed segment is one key too: of two requests that save the same payload, the later one holds for all its fields.

### Storage

- **Redis**, when `REDIS_HOST` is set (`Semitexa\Core\Session\RedisSessionHandler`). Several servers can share the sessions, and a restart keeps them.
- **A Swoole Table** in the server's own memory otherwise (`Semitexa\Core\Session\SwooleTableSessionHandler`). It serves one server, and a restart ends every session. The framework creates the table before the workers start.

Session data is stored as JSON, so put plain values and arrays into it.

The table has a fixed size, and so has a session in it: `SWOOLE_SESSION_TABLE_SIZE` rows of `SWOOLE_SESSION_MAX_BYTES` bytes each.

- When the table is full, a new session takes the place of those that expire soonest, and their visitors are signed out. How many rows a site needs is in [Worker recycling](worker-recycling.md).
- A session that would grow longer than its row is not stored: what the request changed in it is lost, and the session stays what it was before. The log says so, at most once a minute, with its size, the limit and its largest keys. Keep ids in a session and the records in the database.

### Typed session segments (getPayload / setPayload)

Use DTOs with `#[SessionSegment('name')]` for type-safe, key-isolated session data:

```php
use Semitexa\Core\Session\Attribute\SessionSegment;

#[SessionSegment('user_prefs')]
final readonly class UserPrefsPayload
{
    public function __construct(
        public string $theme = 'light',
        public string $locale = 'uk',
    ) {}
}
```

In a handler:

```php
$prefs = $this->session->getPayload(UserPrefsPayload::class);
$prefs->theme = 'dark';
$this->session->setPayload($prefs);
```

The segment name (`user_prefs`) is the key under which the payload is stored; other keys in the session are unaffected.

### Flash messages

- `$session->flash('message', 'Saved.')` leaves a message for a later request; the one that leaves it does not see it.
- `$session->getFlash('message')` returns the message, which goes when the request is saved. Until then it waits, however many requests come in between, and two requests that run side by side can both show it.

Use for one-time notices (e.g. “Record saved”) after redirect.

### Environment

| Variable | Default | Description |
|----------|---------|-------------|
| `SESSION_COOKIE_NAME` | `semitexa_session` | Name of the session cookie |
| `SESSION_LIFETIME` | `3600` | Session lifetime in seconds (used for cookie `Max-Age` and storage TTL) |
| `SWOOLE_SESSION_TABLE_SIZE` | `4096` | Rows of the session table, without Redis |
| `SWOOLE_SESSION_MAX_BYTES` | `65535` | The longest session a row of that table takes, in bytes of JSON |

---

## Cookies

### Reading cookies

- **Request**: `Request` has a `cookies` array (and `getCookie($key, $default)`). It is filled by `RequestFactory::fromSwoole()`:
  - Cookies are taken from `$swooleRequest->cookie` and from the `Cookie` header (parsed if present). Parsed header entries are merged with Swoole’s cookies (Swoole values take precedence).
- **CookieJar**: `CookieJarInterface::get($name, $default)` and `has($name)` read from the **incoming** request (same source as `Request::cookies`). The jar is built from `Request` in `initSessionAndCookies`.

### Writing cookies

- **CookieJar**: use the same jar to **queue** cookies for the response:
  - `set($name, $value, $options)` — options: `path`, `domain`, `maxAge`, `expires`, `secure`, `httpOnly`, `sameSite` (`lax` / `strict` / `none`).
  - `remove($name, $path = '/', $domain = null)` — sends the cookie with past expiry so the browser deletes it.
- The framework calls `getSetCookieLines()` and adds them to the response as `Set-Cookie` headers. The Swoole server sends each line via `parseSetCookieLineAndSend()` → `rawcookie()` so multiple cookies are sent correctly.

**Important**: Handlers must receive the **same** `CookieJar` instance that the framework uses when building the response. That is guaranteed by request-scoped constructor overrides (see below).

### CookieJar contract

- **Interface**: `Semitexa\Core\Cookie\CookieJarInterface`
- **Implementation**: `Semitexa\Core\Cookie\CookieJar`

Methods: `get`, `has`, `set`, `remove`, `getSetCookieLines()`.

---

## Request-scoped Session and CookieJar

Session, CookieJar, and Request are **per-request** and must be the same instances for the whole pipeline:

1. **Application** (`initSessionAndCookies`): creates `Session` and `CookieJar($request)`, puts them (and `Request`) into `RequestScopedContainer` via `set()`. When all three are set, the container’s **RequestContext** is updated so that mutable services receive them.
2. **Handlers**: handlers are **mutable** services. When the container is asked for a handler, it returns a **clone** of the handler prototype and then injects the current **RequestContext** (Request, SessionInterface, CookieJarInterface) into that clone’s matching **protected** properties. So the handler uses the same Session/CookieJar/Request that `finalizeSessionAndCookies` later uses — cookies set in the handler are included in the response. Handlers do **not** use constructor injection for these; they declare the property with `#[InjectAsMutable]`, and the container fills it from RequestContext:

   ```php
   #[InjectAsMutable]
   protected SessionInterface $session;
   ```

   The attribute is required: a bare typed property receives nothing (injection is no longer inferred from the type name), and PHPStan's `semitexa.unannotatedServiceProperty` reports it.
3. **After each request**: `RequestScopedContainer::reset()` is called (e.g. in `server.php` `finally`), clearing the cache so the next request gets new Session/CookieJar/Request.

See **src/Container/README.md** for the full DI and RequestContext behaviour.

---

## Response path: from CookieJar to browser

1. **Application**  
   `finalizeSessionAndCookies()` adds the session cookie to the CookieJar, then calls `$response->withHeaders(['Set-Cookie' => $cookieJar->getSetCookieLines()])`.

2. **Response**  
   Headers are stored as returned by `getHeaders()` (key may be `Set-Cookie` or `set-cookie`; comparison is case-insensitive where needed).

3. **server.php**  
   - Reads `Set-Cookie` from the response headers (array of lines).
   - Sends each line with `parseSetCookieLineAndSend($response, $line)`, which parses `name=value; Path=...; Max-Age=...` and calls Swoole’s `rawcookie()` so every cookie is sent separately.
   - Then sends status and other headers (skipping `Set-Cookie` to avoid duplication).

So: CookieJar → `getSetCookieLines()` → response headers → server → `rawcookie()` per line → browser.

---

## Summary: key files

| Area | File |
|------|------|
| Session interface | `src/Session/SessionInterface.php` |
| Session implementation | `src/Session/Session.php` |
| Session storage | `src/Session/RedisSessionHandler.php`, `src/Session/SwooleTableSessionHandler.php`, `src/Session/SwooleSessionTableHolder.php` |
| Session segment attribute | `src/Session/Attribute/SessionSegment.php` |
| Cookie jar interface | `src/Cookie/CookieJarInterface.php` |
| Cookie jar implementation | `src/Cookie/CookieJar.php` |
| Init/finalize session and cookies | `src/Application.php` (`initSessionAndCookies`, `finalizeSessionAndCookies`) |
| RequestContext / request-scoped values | `src/Container/RequestScopedContainer.php`, `src/Container/RequestContext.php` |
| Request cookies (parsing) | `src/RequestFactory.php` (Cookie header + Swoole cookie merge) |
| Sending Set-Cookie in Swoole | `server.php` (`parseSetCookieLineAndSend`, request callback) |
| Session table setup | `src/Server/SwooleBootstrap.php`, `src/Session/SwooleSessionTableHolder.php` (`createTable`) |
