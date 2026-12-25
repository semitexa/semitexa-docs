---
id: platform/tenancy-resolution
section: platform
slug: tenancy-resolution
title: Tenant Context Resolution
summary: See how Semitexa resolves the active tenant from subdomain, header, path, or query input before the rest of the platform runs.
order: 10
locale: en
status: canonical
verified_against: 2026.09.19.1020
keywords:
  - TENANCY_ENABLED
  - TENANTS
  - HeaderStrategy
  - SubdomainStrategy
  - PathStrategy
  - QueryParamStrategy
  - resolver chain
---
# Tenant Context Resolution

Semitexa decides the active tenant before configuration, data access, queues, and rendering continue downstream.

```semitexa-diagram
title: Tenant context propagation
node: signal | Request signal | Host, header, path, query | 0 | 0
node: resolver | Resolver chain | First matching strategy wins | 1 | 0
node: tenant | Tenant identity | Stable active tenant id | 2 | 0
node: context | Execution context | Carries tenant downstream | 3 | 0
node: layers | Isolated layers | Config, data, jobs, UI | 4 | 0
edge: signal -> resolver | inspect
edge: resolver -> tenant | resolve
edge: tenant -> context | activate
edge: context -> layers | scope
```

## How it works

The resolver chain tries the configured strategies in priority order. Each strategy inspects one transport signal -- subdomain, request header, path segment, or query parameter. The first match wins and becomes the tenant context for the rest of the execution.

The header strategy (`X-Tenant-ID`, or `TENANCY_HEADER_NAME`) is honoured only when the request comes from a trusted proxy: loopback, or a peer listed in `TRUSTED_PROXIES`, the same rule as `X-Forwarded-Proto`. Any client can send a header, so it is meant for a gateway in front of the app that authenticates the caller and sets the header itself. From any other peer the header is ignored and the next strategy in the chain decides. The gateway replaces the header and does not add to it. Where the header is asked and names two tenants, the caller's own and the gateway's, the strategies after it are not asked, and the request is refused as for a tenant that does not exist.

## Turn tenancy on

Tenancy is off until `.env` says otherwise. For tenants on subdomains of a local domain:

```dotenv
TENANCY_ENABLED=true
TENANCY_REQUIRED=false
TENANCY_STRATEGY=subdomain
TENANCY_BASE_DOMAIN=semitexa.test
TENANTS=acme:Acme Corp:active,globex:Globex Inc:active
```

- `TENANCY_STRATEGY` names the strategies in the order they are tried, comma-separated: `subdomain`, `header`, `path`, `query`. It defaults to `header`.
- `TENANTS` lists the tenants as `id:name:status`, comma-separated:
  - A missing name is the id.
  - A missing status is `active`.
  - The statuses are `active`, `suspended` and `deleted`. Any other value is not served, and the log says so.
- The base domain itself (`semitexa.test`) resolves to no tenant. So does a host that is not one subdomain of it.
  - With `TENANCY_REQUIRED=false`, such a request is served without a tenant.
  - With `TENANCY_REQUIRED=true`, it gets a 400.
- A subdomain that is not an active tenant in `TENANTS` gets a 404.

The app reads these from `.env` at start: run `bin/semitexa server:restart` after a change. Each tenant host also has to reach the app: see [Local domain](../get-started/local-domain.md) for `local-domain:add`.

## Why this matters

If tenant resolution is ambiguous, every "isolated" layer above it becomes unreliable. That is why this boundary deserves explicit design -- the resolver chain makes the decision visible and deterministic instead of relying on implicit state.
