---
id: runtime/webhooks
section: runtime
slug: webhooks
title: Webhooks
summary: Receive signed webhooks on a service route with #[AsWebhookReceiver] and a shared replay store, and send your own through a durable outbox that webhook:work signs, delivers and retries.
order: 70
locale: en
status: canonical
verified_against: 2026.10.20.0340
keywords:
  - "#[AsWebhookReceiver]"
  - WebhookAuthHandler
  - WebhookReplayStoreInterface
  - WebhookPublisherInterface
  - OutboundWebhookMessage
  - WebhookEndpointDefinition
  - webhook:work
  - X-Webhook-Signature
---

# Webhooks

`semitexa/webhooks` covers both directions:

- **Inbound** — a route that accepts a request only when its HMAC-SHA256 signature checks out, plus a replay store so the same delivery is acted on once.
- **Outbound** — `publish()` writes a row to an outbox; the `webhook:work` worker signs it, sends it through the core `HttpClientInterface`, and retries with backoff.

Everything that is not the signature check lives in the database: endpoint definitions (`webhook_endpoint_definitions`), the outbox (`webhook_outbox`), the inbox (`webhook_inbox`), an append-only audit log (`webhook_attempts`) and the default replay store's keys (`webhook_replay_keys`) (since `2026.11.24.1203`); before that, only if you chose the MySQL replay store.

## Receiving

A receiver is a service payload that also carries `#[AsWebhookReceiver]`:

```php
<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application\Payload\Request;

use Semitexa\Authorization\Attribute\AsServicePayload;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Webhooks\Auth\Attribute\AsWebhookReceiver;

#[AsServicePayload(path: '/webhooks/partner', methods: ['POST'], responseWith: ResourceResponse::class)]
#[AsWebhookReceiver(secretRef: 'env:PARTNER_WEBHOOK_SECRET', name: 'partner.events')]
final class PartnerWebhookPayload
{
}
```

`#[AsServicePayload]` makes the route accept only a service principal, so no user session can satisfy it. `#[AsWebhookReceiver]` opts it into `WebhookAuthHandler`, an auth handler at priority 5 that runs before the others:

| Parameter | Default | What it does |
|---|---|---|
| `secretRef` | required | `env:NAME` reads the secret from that environment variable; any other string **is** the secret (tests only) |
| `name` | payload class short name | the receiver's stable identity: `WebhookPrincipal::getId()`, and the service id capability grants are looked up by |
| `verificationMode` | `'hmac-sha256'` | any non-empty string verifies; `''` is refused (an unverified receiver belongs on a public payload) |
| `replayWindowSeconds` | `300` | carried on the attribute, read by nothing |

### The signature

The sender puts two headers on the request:

- `X-Webhook-Signature` — the hex HMAC-SHA256 of the signed string. A short prefix before `=` (`sha256=`, `v1=`) is ignored.
- `X-Webhook-Timestamp` — Unix seconds, required. The signed string is `{timestamp}.{raw body}`, and a timestamp more than 300 seconds from the server's clock is refused, so a captured request cannot be sent again later.

A missing, wrong or stale signature, or a `secretRef` that resolves to nothing, throws `AuthenticationException`: the client gets 401 with a plain `Webhook signature rejected.` (the reason goes to the `webhooks` log channel, not to the caller), the handler never runs, and no later auth handler gets a chance to accept the request some other way. A good one authenticates the request as a `WebhookPrincipal` with `endpointKey` (the receiver name), `eventId` (the `X-Webhook-Event-Id` header, if sent) and `tenantId` (the organization tenant resolved for the request, or null).

To sign a request by hand:

```bash
ts=$(date +%s)
body='{"type":"order.paid","id":"evt_1"}'
sig=$(printf '%s.%s' "$ts" "$body" | openssl dgst -sha256 -hmac "$PARTNER_WEBHOOK_SECRET" | sed 's/^.* //')
curl -X POST https://app.example/webhooks/partner \
  -H 'Content-Type: application/json' \
  -H "X-Webhook-Timestamp: $ts" \
  -H "X-Webhook-Signature: sha256=$sig" \
  -d "$body"
```

Secrets are resolved through `WebhookSecretResolverInterface::resolve(string $secretRef, ?string $tenantId)`. The default `EnvWebhookSecretResolver` ignores the tenant. For per-tenant secrets, bind your own implementation; the verifier passes it the tenant of the request.

### Replay protection

A valid signature proves who sent the request, not that it is the first time you see it: a sender's retry, or a captured request sent again, verifies just as well. The handler claims a key in `WebhookReplayStoreInterface` and acts only if the claim is the first:

```php
<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application\Handler\PayloadHandler;

use App\Modules\Billing\Application\Payload\Request\PartnerWebhookPayload;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Auth\AuthContextInterface;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Exception\ConflictException;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Lifecycle\CurrentRequestStore;
use Semitexa\Webhooks\Application\Service\Auth\WebhookReplayKeyFactory;
use Semitexa\Webhooks\Auth\Contract\WebhookReplayStoreInterface;
use Semitexa\Webhooks\Auth\WebhookPrincipal;

#[AsPayloadHandler(payload: PartnerWebhookPayload::class, resource: ResourceResponse::class)]
final class PartnerWebhookHandler implements TypedHandlerInterface
{
    #[InjectAsReadonly]
    protected WebhookReplayStoreInterface $replay;

    #[InjectAsMutable]
    protected AuthContextInterface $auth;

    public function handle(PartnerWebhookPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $request = CurrentRequestStore::get();
        $body = (string) $request?->getContent();
        $principal = $this->auth->getUser();
        $tenantId = $principal instanceof WebhookPrincipal ? $principal->tenantId : null;

        // Key on exactly what the signature covers.
        $signed = hash('sha256', $request?->getHeader('X-Webhook-Timestamp') . '.' . $body);
        $key = WebhookReplayKeyFactory::compose('partner.events', $signed, $tenantId);

        if (!$this->replay->markIfFirstSeen($key, 86400)) {
            throw new ConflictException('Duplicate webhook delivery.');
        }

        $event = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        // act on $event

        return $resource
            ->setHeader('Content-Type', 'application/json')
            ->setContent('{"accepted":true}');
    }
}
```

`markIfFirstSeen($key, $ttlSeconds)` is the atomic check-and-claim; never build it from `seen()` followed by `markSeen()`, which two coroutines can both pass. The claim comes before the action and a failure does not undo it: if the action throws or the worker stops, a retry of the same signed bytes is answered 409 for as long as its signature still verifies (300 s either way of its timestamp); after that it fails authentication (401) before the handler runs. A retry signed again with a later timestamp is new bytes and is not affected; one signed again within the same second, with the same body, is the same bytes. The key itself outlives that: the TTL (86400 s here), and in the database store until `webhook:cleanup` deletes the expired row. When the processing has to survive a failure, use the inbox below: it stores the delivery before it processes it, and runs it again on the provider's retry or with `webhook:replay:inbound`. `WebhookReplayKeyFactory::compose($namespace, $eventId, $tenantId)` returns `tenant:{id}:{namespace}:{eventId}`, or `{namespace}:{eventId}` without a tenant, so two tenants never share a key. `ConflictException` answers 409.

Four stores ship:

| Store | Shared across workers | Expiry |
|---|---|---|
| `DatabaseWebhookReplayStore` (bound by default) | yes — `MySqlWebhookReplayStore` over the ORM's database | as `MySqlWebhookReplayStore` |
| `MySqlWebhookReplayStore` | yes — an insert on the `webhook_replay_keys` primary key: `INSERT IGNORE` on MySQL; `INSERT ... ON CONFLICT DO NOTHING` elsewhere (since `2026.11.24.1203`) | an expired key **keeps blocking** until `cleanupExpired()` deletes it |
| `RedisWebhookReplayStore` | yes — `SET NX EX` | by Redis; a null TTL means one year |
| `InMemoryWebhookReplayStore` (for tests) | no — a static array per worker process | lazy, on the next touch of the key |

The database store is the default since `2026.11.24.1203`. Before that the in-memory store was, and with several Swoole workers it missed every duplicate that landed on another worker. `DatabaseWebhookReplayStore` is `MySqlWebhookReplayStore` over the ORM's database, the one the inbox lives in, built by the container. The store itself takes its `OrmManager` by constructor, so code that wires `new MySqlWebhookReplayStore($orm)` by hand keeps working. Its table, `webhook_replay_keys`, is an ORM resource that `orm:sync` creates together with `webhook_inbox`. Run `bin/semitexa contracts:list` to see which store is active: a class from one of your own modules that satisfies `WebhookReplayStoreInterface` wins over the package's default. A wrapper of that kind over `MySqlWebhookReplayStore`, as earlier versions of this page showed, still works, and the default now does the same. Redis's store takes a `RedisConnectionPool` by constructor, which the container does not build, so a Redis binding is a class of your own that builds it. The in-memory store is for tests. A project that binds it gets a boot diagnostic in `APP_ENV=prod`, and the receiver checks no replays with it.

The database store implements `ExpiringWebhookReplayStoreInterface`, so `webhook:cleanup` deletes its expired keys; schedule that command. A wrapper written before 2026-10-21 implements only `WebhookReplayStoreInterface` with `cleanupExpired(?int $limit)`: `webhook:cleanup` skips it until it implements `ExpiringWebhookReplayStoreInterface` with the signatures of `MySqlWebhookReplayStore`.

### The inbox

The package also has a persistent inbox: `InboundWebhookReceiver::receive(InboundWebhookEnvelope $envelope, ?WebhookInboundProcessorInterface $processor)` looks up an endpoint definition by key — it must be `inbound` and name a `verificationMode`, or `receive()` throws (an outbound row verifies nothing) — verifies the signature against that definition's `secretRef` and `verificationMode`, writes a `webhook_inbox` row under a dedupe key, and runs the processor, recording each transition in `webhook_attempts`. The dedupe key is `[tenant:{id}:]provider:{providerKey}:endpoint:{endpointKey}:event:{sha256 of the event id and the body hash}` when the request carries `X-Webhook-Event-Id` (or one of a few common provider event-id headers), and otherwise `…:hash:{sha256 of the body}`. The id is not signed, so it is bound to the body: a provider's retry of the same event with the same body bytes matches, a captured request re-sent under another event's id does not take that event's key. A retry whose body differs by a byte, the same JSON serialized again with other whitespace for one, has another key and is processed again. When the bound `WebhookReplayStoreInterface` is shared between workers (`isShared()`: the default database store, or Redis; not the in-memory one), the exact signed bytes (timestamp and body) of every newly stored delivery are also remembered for 661 seconds (since `2026.11.24.1203`; 600 before), and the same bytes arriving under another event id are stored as `duplicate_ignored` and not processed; `webhook:replay:inbound` refuses such a row. When that check itself fails (the store down, or its table missing), the delivery is stored as `failed` and the error surfaces. The provider's retry is then processed while its signature still verifies, signed afresh or sent within 300 seconds of its timestamp (later, it fails the signature check and is stored as `rejected_signature`, and the processor does not run): it makes the claim, or finds that the claim already names it, because the claim records the delivery that made it (since `2026.11.24.1203`). A store that cannot record that (one of your own without `OwnedClaimStoreInterface`, or the database store before `orm:sync` adds its `owner` column) falls back to two keys, which a store error between them can open to a replay, and the receiver warns once. A request whose signature fails keeps only the first 4 KiB of its body, as text: a byte that is no part of a UTF-8 character becomes U+FFFD. A body whose signature is right and that is no UTF-8 text, an XML in windows-1251 for one, stands in the row in base64, and the processor gets the bytes that were signed, on arrival and on a replay; an older version of the package reads the base64 itself, so after going back to one do not replay such a row. Rows stored before this change keyed on the id alone, so the first repeat of such a delivery after upgrading is processed again. Inbox statuses: `received`, `verified`, `rejected_signature`, `processing`, `processed`, `failed`, and `duplicate_ignored` (rows written before 2026-10-21, and copies of another delivery's signed bytes). A request whose signature fails is stored under a key of its own, so a forged request naming a real event id cannot make the genuine delivery look like its duplicate. When the same delivery arrives again, its row counts it (`duplicate_count`, `last_received_at`) and keeps its status, and `receive()` returns it marked `duplicate_ignored`. A repeat of a delivery that `failed` is claimed by one arrival (back to `received`) and, when a processor is passed, processed again, as a provider's retry should be. So is a repeat of one left `received` for 15 minutes: the request that stored it died before even recording its signature. A delivery received without a processor rests in `verified`, and a repeat of it stays a duplicate.

The receiver, `InboundWebhookService` and `InboundDedupeKeyFactory` are services: inject `InboundWebhookReceiver` and call `receive()` from your own route. `webhook:replay:inbound <id>` runs a stored delivery again through the processor its endpoint names in `handler_class` (a container service implementing `WebhookInboundProcessorInterface`), without checking its signature again: only a delivery that was verified when it arrived can be replayed. A delivery a request or replay is on right now is refused (a `received` or `verified` one until it has not moved for 15 minutes; one stuck in `processing` for 15 minutes is taken over with `--force`), one already processed needs `--force`, a disabled endpoint is refused, and a delivery bound to a tenant replays only under that tenant (`bin/semitexa tenant:run <tenant> webhook:replay:inbound <id>`). The command exits non-zero when the processor fails.

## Sending

### Register an endpoint

Outbound targets are rows in `webhook_endpoint_definitions`. No command creates them; save one through the repository from your own code:

```php
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Webhooks\Domain\Contract\WebhookEndpointDefinitionRepositoryInterface;
use Semitexa\Webhooks\Domain\Enum\WebhookDirection;
use Semitexa\Webhooks\Domain\Model\WebhookEndpointDefinition;

#[InjectAsReadonly]
protected WebhookEndpointDefinitionRepositoryInterface $endpoints;

$now = new \DateTimeImmutable();
$this->endpoints->save(new WebhookEndpointDefinition(
    id: Uuid7::generate(),
    endpointKey: 'partner.orders',
    direction: WebhookDirection::Outbound,
    providerKey: 'partner',
    enabled: true,
    tenantId: null,
    verificationMode: null,
    signingMode: 'hmac-sha256',
    secretRef: 'env:PARTNER_OUTBOUND_SECRET',
    targetUrl: 'https://hooks.partner.example/orders',
    timeoutSeconds: 10,
    maxAttempts: 8,
    initialBackoffSeconds: 30,
    maxBackoffSeconds: 3600,
    dedupeWindowSeconds: null,
    handlerClass: null,
    defaultHeaders: ['User-Agent' => 'my-app-webhooks/1'],
    metadata: null,
    createdAt: $now,
    updatedAt: $now,
));
```

`endpoint_key` is unique across the whole table (both directions, all tenants), so look a key up with `findByEndpointKey()` before saving it again under a new id. `timeoutSeconds`, `maxAttempts` and both backoff values are taken from this row; a `timeoutSeconds` of 0 or less falls back to `WEBHOOK_TIMEOUT_SECONDS`. `webhook:show endpoints` lists what is registered. `WebhookEndpointRegistryInterface` is a separate in-memory list that neither the publisher nor the worker reads.

### Publish

```php
use Semitexa\Webhooks\Domain\Contract\WebhookPublisherInterface;
use Semitexa\Webhooks\Domain\Model\OutboundWebhookMessage;

#[InjectAsReadonly]
protected WebhookPublisherInterface $webhooks;

$this->webhooks->publish(new OutboundWebhookMessage(
    endpointKey: 'partner.orders',
    eventType: 'order.paid',
    payload: ['order_id' => $orderId, 'total' => $total],
    headers: ['X-Webhook-Event-Id' => "order-paid-{$orderId}", 'X-Webhook-Event-Type' => 'order.paid'],
    idempotencyKey: "order-paid-{$orderId}",
));
```

`publish()` sends nothing. It inserts a `pending` outbox row due now and returns. An unknown or disabled `endpointKey` throws `RuntimeException`. With an `idempotencyKey`, a second publish with the same key for the same endpoint definition matches the existing row instead of adding one (a unique index on `(endpoint_definition_id, idempotency_key)`); without one, every call is a new delivery. `payload` is JSON-encoded as the request body. By default every attempt carries `X-Webhook-Event-Id` (the outbox id, the same on every retry, so a receiver can recognise a second copy even though each retry is signed with a new timestamp) and `X-Webhook-Event-Type` (`eventType`). The endpoint's default headers and those you pass in `headers` replace them: the example above sends `order-paid-{$orderId}`, and that is the id a receiver deduplicates on.

### Delivery: `webhook:work`

`webhook:work` claims one due row at a time, sends it, and records the outcome. In a project started with `bin/semitexa server:start` it is already running: the package declares it with `#[AsWorkerProcessSource]`, and the `worker` container runs it next to `queue:work` and the others (`bin/semitexa worker:processes` lists them; `WORKER_REPLICAS` sets how many worker containers run). Without it, published webhooks stay `pending`.

Each attempt:

1. **Claim.** One `UPDATE` sets the row to `delivering`, takes a lease of `WEBHOOK_LEASE_SECONDS` for this worker id and adds one to `attempt_count`. It picks `pending` or `retry_scheduled` rows that are due, and `delivering` rows whose lease has expired (a worker that died mid-send) while they have attempts left; one that has none is marked `failed` (logged on the `webhooks` channel, with no attempt row), so a send that kills its worker every time does not come back forever. With a very short `WEBHOOK_LEASE_SECONDS`, a slow last attempt can outlive its lease and be marked failed although it then reaches the receiver.
2. **Check the endpoint and the target.** The delivery's own endpoint definition is read by id: one that now belongs to another tenant fails permanently, and a disabled one fails and is retried, so enabling it again lets queued deliveries through — while they still have attempts left: each check of a disabled endpoint uses one. Only `http` and `https` URLs are called, and only when every address the host resolves to is public. Loopback, private, link-local (including `169.254.169.254`), multicast, reserved and site-local addresses, Azure's platform address `168.63.129.16`, every IPv4-mapped address (`::ffff:a.b.c.d`), and NAT64, 6to4, IPv4-compatible and IPv4-translated (`::ffff:0:a.b.c.d`) addresses that embed one of those are refused unless `WEBHOOK_ALLOW_PRIVATE_TARGETS=true`. The host must be a plain ASCII name: write an international name in its `xn--` form, since cURL would otherwise look the converted name up again, past the check. The refusal does not name the address it found. A refusal fails the delivery at once; a host that does not resolve is retried.
3. **Build the request.** `POST` with `Content-Type: application/json`, then the endpoint's `defaultHeaders`, then the message's `headers`, then the signature; a later header replaces an earlier one spelled the same way (the match is case-sensitive). A header containing a line break fails the delivery permanently.
4. **Sign** when the endpoint has both `signingMode` and `secretRef`: `X-Webhook-Timestamp` is the current time and `X-Webhook-Signature` is `sha256=` plus the HMAC of `{timestamp}.{body}`, the format the receiver above verifies. Every retry is signed afresh, so its timestamp is current.
5. **Send** through `HttpClientInterface` with the endpoint timeout, at most half of `WEBHOOK_LEASE_SECONDS` (connect timeout at most 10 s), no redirects, no proxy, the connection pinned to the address checked in step 2, and no retries of its own. The response body is kept for the attempt log, cut at 64 KiB.
6. **Classify.** A guarded `UPDATE` writes the result only while this worker still holds the lease:

| Result | Outcome |
|---|---|
| 2xx | `delivered` |
| 4xx other than 408 and 429 | `failed` at once |
| 408, 429, 5xx, 3xx, no response | `retry_scheduled`, or `failed` once `attempt_count` reaches `max_attempts` |

The wait before a retry is `initialBackoffSeconds × WEBHOOK_BACKOFF_MULTIPLIER^(attempt − 1)`, capped at `maxBackoffSeconds`. The ±25 % jitter then applies to the capped value, and the result stays between 1 s and `maxBackoffSeconds`: a capped wait lands between about 75 % of `maxBackoffSeconds` and `maxBackoffSeconds`. The multiplier defaults to 2 and applies to every endpoint. `Retry-After` is not read.

`WEBHOOK_BACKOFF_MULTIPLIER` is read since `2026.11.25.0522`. Up to `2026.11.24.1203` the worker passed no multiplier, so the base wait doubled with each attempt, whatever the variable said.

Stopping the worker container sends SIGTERM: `webhook:work` sends and records the delivery in hand, then exits (with `pcntl`, which the scaffold image has). One cut off anyway is claimed again once its lease runs out.

When the lease has run out before the result is written, another worker may already have claimed the row; this worker discards its result and logs "lost lease". Delivery is therefore at least once: a receiver must expect the same request twice.

`bin/semitexa webhook:show attempts <outbox-id>` shows the history of one delivery; the outcomes appear as `delivery_attempt`, `retry_scheduled`, `failed_permanent_4xx`, `failed_attempts_exhausted`, `failed_blocked_target` and `replayed`.

## Commands

| Command | Arguments and options |
|---|---|
| `webhook:work` | `[worker-id]` (default `webhook-worker-{hostname}-{pid}`), `[poll-interval]` in seconds (default 5) — runs until killed; sleeps the interval only when nothing is due |
| `webhook:show` | `<type>` = `endpoints`, `inbox`, `outbox` or `attempts`; `[id]`; `--status` / `-s`; `--limit` / `-l` (default 20) |
| `webhook:replay:outbound` | `<id>` `[--force]` — resets the outbox row to `pending`, due now, `attempt_count` 0, lease cleared, and logs a `replayed` attempt. Refused while a worker holds a live lease on it, also one taken a moment after the command read the row; a `delivered` row needs `--force` |
| `webhook:replay:inbound` | `<id>` `[--force]` — runs a verified inbox row through its endpoint's `handler_class` processor again; takes a `failed` row, a `processed` one with `--force`, a `received` or `verified` one that has not moved for 15 minutes, and with `--force` one stuck in `processing` for 15 minutes (its worker died); refused for a row never verified, a duplicate, one a request or replay is on right now, a disabled endpoint or one with no `handler_class` |
| `webhook:cleanup` | `--dry-run`, `--batch-size` / `-b` (rows per table per run, default 1000, 0 = no limit), `--retention-days` (default `WEBHOOK_RETENTION_DAYS`), `--tenant` |

`webhook:show endpoints [key-or-id]` shows one endpoint in full (the secret reference masked to its last four characters). Without an id, `inbox` lists rows with status `received` and `outbox` rows with status `pending` unless `--status` names another; `attempts` requires an inbox or outbox id.

`webhook:cleanup` deletes rows older than the retention window: outbox rows that are `delivered`, `failed` or `cancelled` and hold no live lease; inbox rows that are `processed`, `failed`, `rejected_signature` or `duplicate_ignored`; and attempts. `--tenant` limits the inbox and outbox to that `tenant_id` and skips attempts, which have no tenant column. Run it from the scheduler or cron; nothing runs it for you.

## Configuration

| Key | Default | Used for |
|---|---|---|
| `WEBHOOK_TIMEOUT_SECONDS` | 30 | request timeout for an endpoint whose `timeoutSeconds` is 0 or less |
| `WEBHOOK_BACKOFF_MULTIPLIER` | 2 | the factor the base retry wait grows by with each attempt, before the cap and the jitter, for every endpoint; since `2026.11.25.0522` |
| `WEBHOOK_LEASE_SECONDS` | 120 | how long a claimed delivery belongs to one worker |
| `WEBHOOK_RETENTION_DAYS` | 30 | the default window of `webhook:cleanup` |
| `WEBHOOK_ALLOW_PRIVATE_TARGETS` | false | allow loopback, private and link-local targets (a receiver on your own network in development) |
| `WORKER_REPLICAS` | 1 | worker containers, each running its own `webhook:work` |

The variables named by your `secretRef` values hold the secrets. `WEBHOOK_MAX_ATTEMPTS`, `WEBHOOK_BACKOFF_BASE_SECONDS` and `WEBHOOK_DEDUPE_WINDOW_SECONDS` are read into `WebhookConfig` but nothing uses them: the attempts and both backoff bounds come from the endpoint row.

## Watch out for

- **A replay claim made before the action is not undone by a failure.** With a handler that claims and then acts, as in the example above, an action that throws blocks retries of the same signed bytes for the rest of their signature window (409, then 401). The key outlives that: its TTL, and in the database store until cleanup deletes the expired row. Use the inbox when the processing has to survive a failure.
- **The replay table comes from `orm:sync`.** The default replay store is the database one (since `2026.11.24.1203`), so `webhook_replay_keys` has to exist, as `webhook_inbox` does. Until it does, a verified delivery fails, and the provider's retry is processed once it is there. A project that binds the in-memory store instead has no replay check: the inbox checks signed bytes only with a store the workers share. Run `orm:sync` before the new code takes traffic: until the `owner` column exists the receiver falls back to two keys, and a delivery claimed that way that failed, then is retried with the same bytes after the sync, is not processed: it is stored as `duplicate_ignored`, which `webhook:replay:inbound` refuses.
- **Upgrading: wait out the signature window.** Claims made before this version are not seen after it, in two ways:
  - the inbox's claim key changes form, from the endpoint key and a hash of the timestamp and body to one hash of all three;
  - a handler that claimed through the earlier in-memory default, as in the example above, loses those claims when its worker stops, and the database store does not have them.

  Bytes claimed before the upgrade can then be processed once more while they still verify: by the inbox under another event id, by a handler under any. To close that window, stop and drain the old receivers, then wait more than 600 s before the new code takes traffic: a timestamp may run 300 s ahead of the server's clock, so also allow for clock skew, and a verifier of your own may need another wait. Run `orm:sync` in that time. The inbox on the earlier in-memory default checked no replays, so for the inbox alone there are no claims to wait out.
- **Key replay protection on signed bytes.** `X-Webhook-Event-Id` (and so `WebhookPrincipal::$eventId`) is not covered by the signature: a captured request resent with a new event id verifies and passes a key built from it. Hash the timestamp and body, as in the handler above, or use an id from inside the signed body.
- **The window is 300 seconds either side, fixed.** A signed request is accepted from 300 seconds before to 300 seconds after the server's clock, so the inbox keeps a claim on its bytes for 661 seconds (since `2026.11.24.1203`): those 600, a 60-second margin for clocks that disagree, and the boundary second; `replayWindowSeconds` changes nothing. Each worker accepts a signature by its own clock. A claim therefore covers every worker only while the clocks disagree by at most the margin:
  - with Redis, the claiming worker's clock ahead of the accepting worker's;
  - with the database store, the cleanup's clock ahead of the accepting worker's (an expired row blocks until cleanup deletes it).

  Beyond the margin, when the sender's clock runs 300 seconds ahead, a copy of the bytes sent under another event id after the claim is gone is processed. Keep the clocks in sync (NTP).
- **An empty secret refuses every request.** `PARTNER_WEBHOOK_SECRET=` (set but empty) is treated like a missing one: nothing verifies.
- **`secretRef` without `env:` is the secret.** `secretRef: 'PARTNER_WEBHOOK_SECRET'` makes the variable's name the HMAC key.
- **A missing outbound secret stops the delivery.** If the endpoint's `env:` variable is unset or empty, the attempt fails and is retried on the usual backoff until its attempts run out, so setting the secret in time lets it through. An endpoint with a `signingMode` and no `secretRef` fails at once, permanently. The outbound signer resolves `secretRef` through the bound `WebhookSecretResolverInterface` with the endpoint's tenant, as the receivers do.
- **The timeout stays under the lease.** An endpoint's timeout is cut to half of `WEBHOOK_LEASE_SECONDS`: a send that outlasts the lease (the timeout plus the DNS lookup) is reclaimed and sent again by another worker.
- **Redirects never deliver.** A 3xx is retried until attempts run out; register the final URL, `https://` included.
- **Sequential delivery.** One worker sends one request at a time, so a slow receiver delays everything behind it. Add `WORKER_REPLICAS` rather than raising timeouts.
- **Tenants share one key space.** `endpoint_key` is unique across the table and lookups by key ignore the tenant; give each tenant's endpoint its own key.
