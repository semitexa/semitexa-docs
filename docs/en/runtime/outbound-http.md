---
id: runtime/outbound-http
section: runtime
slug: outbound-http
title: Outbound HTTP
summary: Call other services through HttpClientInterface — timeouts, opt-in retries with Retry-After, coroutine-friendly under Swoole — and assert what was sent with FakeHttpClient.
order: 50
locale: en
status: canonical
verified_against: 2026.10.20.0340
keywords:
  - HttpClientInterface
  - CurlHttpClient
  - FakeHttpClient
  - RetryPolicy
  - HttpTransportException
---

# Outbound HTTP

Inject `HttpClientInterface` and call:

```php
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Http\Client\HttpCallOptions;
use Semitexa\Core\Http\Client\HttpClientInterface;
use Semitexa\Core\Http\Client\RetryPolicy;

#[InjectAsReadonly]
protected HttpClientInterface $http;

$response = $this->http->get('https://api.example.com/rates', ['Accept' => 'application/json'],
    new HttpCallOptions(timeout: 10, retry: RetryPolicy::idempotent(3)));

if (!$response->isSuccessful()) {
    // a 4xx or 5xx is a response: decide here
}
$rates = $response->json();
```

`send(HttpRequest)` takes any method; `get()`, `postJson()` and `postForm()` build the common ones. Under the Swoole server the call yields its worker to other requests while it waits (curl is hooked); in a console command it blocks, as a command expects. It needs the `curl` extension, which the Semitexa image has; `semitexa/core` only suggests it, so an install without it works until the first outbound call, which throws a `LogicException` saying so.

## What can go wrong

- **A status:** every status comes back as an `HttpResponse`, 404 and 503 included. Nothing is thrown for it.
- **No response:** `HttpTransportException`, with a `kind` — `connect`, `dns`, `timeout`, `tls`, `too_large`, `protocol` — and the number of `attempts`. Its message names the method and `scheme://host/path` only: no query string, header or body, which is where keys and tokens travel.

## Options

`HttpCallOptions` holds what a call may do. The defaults are meant for a call nobody tuned:

| Option | Default | |
|---|---|---|
| `timeout` | 30 s | the whole attempt |
| `connectTimeout` | 5 s | |
| `maxResponseBytes` | 16 MiB | counted as the body arrives; a body the server compresses anyway is inflated no further than this, so a gzip bomb is `too_large`, not a full memory |
| `truncateOversized` | off | keep the first `maxResponseBytes` of a larger body and succeed — for a body you only log. A compressed body is inflated up to `maxResponseBytes` and cut there |
| `decodeContent` | on | off returns an encoded body as sent, for a store that keeps an object's own `Content-Encoding` |
| `followRedirects` | off | when on, at most 5 hops; a hop to another origin keeps only `Accept`, `Accept-Language` and `User-Agent` — never `Authorization`, cookies or API keys. Refused together with `pinnedResolve` |
| `noProxy` | off | go directly, whatever [proxy](#through-a-proxy) the environment names |
| `pinnedResolve` | none | `host:port:ip`: connect to the address you already checked; never through a proxy, which would look the name up by itself |
| `httpOnly` | on | only `http://` and `https://` |
| `retry` | `RetryPolicy::none()` | see below |
| `onChunk` | none | a successful body goes to the callback (an error body stays on the response, and a stream that started is never retried) |

## Through a proxy

Where a proxy is the only way out, name it in the environment of the application. Calls go through it in the server and in the console alike:

```dotenv
HTTPS_PROXY=http://proxy.internal:3128
http_proxy=http://proxy.internal:3128
NO_PROXY=localhost,127.0.0.1,minio,ollama
```

- `HTTPS_PROXY` is for `https://` addresses and `http_proxy` for `http://` ones. `ALL_PROXY` is for both, where the other is not set. A name in lower case comes before the same one in capitals. `HTTP_PROXY` in capitals is not read: a web server may have made it of a visitor's `Proxy` header.
- **Name in `NO_PROXY` every host inside your network that the application calls**, such as an S3 store or a local model, and this machine too. A name covers all below it. A network such as `10.0.0.0/8` covers addresses written in numbers, not names that lead there. `*` turns the proxy off.
- Give the port: without one it is 1080.
- A SOCKS proxy is named by `socks5h://`. With `socks5://` the console looks the name of the other side up by itself, which fails where only the proxy can do that.
- Inside the server not every proxy that the console takes can be used: only one spoken to by `http://`, `socks5://` or `socks5h://`, at a name or an IPv4 address, with a user and a password or neither, 255 bytes at most together. With another one the call fails and says why; it never goes directly instead. The same goes for a call to an `http://` address with the `Host` header of another site.

## Retries

None unless asked: resending a request is a decision about the other side, and a resent POST can charge a card twice.

- `RetryPolicy::idempotent(3)` — up to 3 attempts for GET, HEAD, PUT, DELETE and OPTIONS. The wait grows exponentially with full jitter (a random wait up to 200 ms·2ⁿ, capped at 5 s), so many clients do not retry in step.
- `RetryPolicy::linear(3, 500)` — three attempts in all, 0.5 s and then 1 s apart.
- `->allowingNonIdempotent()` — POST and PATCH too, for an API known to tolerate a repeat.

A retry follows a transport failure worth another try (not `tls`, `too_large` or `protocol`) and the statuses 429, 500, 502, 503, 504 and 529 (overloaded). A `Retry-After` header, in seconds or as a date, sets the wait: never shorter than the policy's own backoff, and one longer than the cap is not waited for at all — the response, with its `Retry-After` header, is returned to you. `$response->attempts` says how many it took.

## In tests

`FakeHttpClient` answers in the process and records every request:

```php
use Semitexa\Core\Http\Client\FakeHttpClient;
use Semitexa\Core\Http\Client\HttpRequest;
use Semitexa\Core\Http\Client\HttpResponse;

$http = (new FakeHttpClient())
    ->when('POST', '#/v1/messages$#', HttpResponse::make(200, '{"id":"m1"}'))
    ->queue(HttpResponse::make(503), HttpResponse::make(200));

// inject $http where the service expects HttpClientInterface, run the code, then:
$http->assertSentCount(3);
$http->assertSent(fn (HttpRequest $r) => $r->header('x-api-key') === 'test-key');
```

`when()` routes answer first, then `queue()` in order. A request nothing answers throws, so a test never passes on a response it did not set up. Queue an `HttpTransportException` to test a timeout path. The fake does not retry: it shows what your code sent, and `recordedOptions()` shows the `RetryPolicy` it asked for.

## Under Swoole

Curl is hooked by the server (`SWOOLE_HOOK_ALL`). The hook speaks HTTP/1.1 only and refuses curl options it does not implement, so the client uses only options the hook accepts; `CurlHttpClientCoroutineTest` runs it against a Swoole server to keep it that way. Calling `curl_*` yourself works too, with traps the client already avoids: the hook offers gzip unless told otherwise and, from Swoole 6.2.4 on, inflates the whole answer in memory before a `CURLOPT_WRITEFUNCTION` sees a byte (a 4,881-byte gzip answer arrives as 5,000,000 bytes in one call), so a size cap kept in the callback bounds nothing; the client turns the hook's `body_decompression` off and inflates under its own cap. The callback is also called before the header callback has seen the status. So under the server `onChunk` receives the body in one piece once the call succeeds; in the CLI it receives it as it arrives. A header value with a line break is refused when the request is built.

The hook also checks no certificate unless told to, and ignores `CURLOPT_SSL_VERIFYHOST`: an HTTPS call through bare `curl_*` inside the server takes a self-signed, expired or wrong-host certificate. The client turns both checks on for every call, peer and host name; `CurlHttpClientTlsTest` shows it three certificates to keep it that way. Code that calls `curl_*` itself inside the server must set `CURLOPT_SSL_VERIFYPEER` and still gets no host-name check: use the client.

## In a trace

With semitexa/dev installed, every call the container's client makes is a `http.client` span in a dev trace (`?__trace=1`, then `/__trace` or `ai:observe show --id=<process>`): the method and the URL cut to its host and first path segment (`https://api.anthropic.com/v1/…`) — a webhook or bot URL carries its secret further down the path, and a trace is written to disk and rendered — then the status, the attempts and the bytes received (`streamed` for an `onChunk` call), or the transport failure's kind. A client built with `new` is not traced. A call made in a coroutine that outlives its request shows as never closed: the trace ended first.
