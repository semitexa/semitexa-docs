---
id: platform/tenancy-resolution
section: platform
slug: tenancy-resolution
title: Tenant Context Resolution
summary: See how Semitexa resolves the active tenant from the host of a request before the rest of the platform runs, and how a project takes it from elsewhere.
order: 10
locale: en
status: canonical
verified_against: 2026.12.29.1016
keywords:
  - TENANCY_ENABLED
  - TENANTS
  - TENANCY_BASE_DOMAIN
  - AsTenancyLayersProvider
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
node: signal | Request signal | The host, or what your provider reads | 0 | 0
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

The tenant comes from the host of the request. These are asked in order, and the first answer is the tenant for the rest of the execution:

1. the hosts a tenant states: `TENANT_<ID>_DOMAIN`, `TENANT_<ID>_DOMAINS`, `TENANT_<ID>_PUBLIC_DOMAIN` and `TENANT_<ID>_PUBLIC_DOMAINS`;
2. a subdomain of `TENANCY_BASE_DOMAIN`: `acme.semitexa.test` is `acme`.

A project that keeps its tenants in its own repository can answer for the host itself, with `TenantHostLookupInterface`. Then that alone decides: a tenant found by these two, or by a provider of your own (below), does not count.

`TENANCY_STRATEGY` does not change this. This page once offered `header`, `path` and `query` as its values; they have no effect. When one of them is set, each worker says so in the log at its first request.

## Turn tenancy on

Tenancy is off until `.env` says otherwise. For tenants on subdomains of a local domain:

```dotenv
TENANCY_ENABLED=true
TENANCY_REQUIRED=false
TENANCY_BASE_DOMAIN=semitexa.test
TENANTS=acme:Acme Corp:active,globex:Globex Inc:active
```

- `TENANTS` lists the tenants as `id:name:status`, comma-separated:
  - A missing name is the id.
  - A missing status is `active`.
  - The statuses are `active`, `suspended` and `deleted`. Any other value is not served, and the log says so.
- The base domain itself (`semitexa.test`) resolves to no tenant. So does a host that is not one subdomain of it.
  - With `TENANCY_REQUIRED=false`, such a request is served without a tenant.
  - With `TENANCY_REQUIRED=true`, it gets a 400.
- A subdomain that is not an active tenant in `TENANTS` gets a 404.

The app reads these from `.env` at start: run `bin/semitexa server:restart` after a change. Each tenant host also has to reach the app: see [Local domain](../get-started/local-domain.md) for `local-domain:add`.

## Take the tenant from a header, a path or a query

Write a provider of your own. It is asked before the framework's, and the first that names a tenant decides. Where yours names none, the host does:

```php
use Semitexa\Core\Tenant\Layer\OrganizationLayer;
use Semitexa\Tenancy\Application\Service\LayerStrategy\OrganizationStrategy;
use Semitexa\Tenancy\Application\Service\Resolver\Strategy\HeaderStrategy;
use Semitexa\Tenancy\Attribute\AsTenancyLayersProvider;
use Semitexa\Tenancy\Domain\Model\LayerDefinition;

#[AsTenancyLayersProvider]
final class GatewayTenants
{
    /** @return list<LayerDefinition> */
    public function layers(): array
    {
        return [new LayerDefinition(new OrganizationLayer(), new OrganizationStrategy(new HeaderStrategy('X-Tenant-ID')))];
    }
}
```

- `HeaderStrategy` reads the header only when the request comes from a trusted proxy: loopback, or a peer listed in `TRUSTED_PROXIES`, the same rule as `X-Forwarded-Proto`. Any client can send a header, so it is meant for a gateway in front of the app that authenticates the caller and sets the header itself. The gateway replaces the header and does not add to it: a request whose header names two tenants is refused, as for a tenant that does not exist.
- `PathStrategy` takes the first segment of the path, and `QueryParamStrategy` the parameter `tenant`. Give `PathStrategy` the segments that are tenants, `new PathStrategy(prefixes: ['acme', 'globex'])`: without them it takes every first segment for one, and `/login` is answered 404. Both hold on every host, also on that of another tenant. They suit an API. They do not suit pages with components: a form, a live table and a stream call `/__semitexa_hug` and `/__semitexa_kiss`, and those addresses name no tenant. Such a call gets the tenant of the host, or none, and is refused where that is not the tenant of the page.

## Why this matters

If tenant resolution is ambiguous, every "isolated" layer above it becomes unreliable. That is why this boundary deserves explicit design -- the resolver chain makes the decision visible and deterministic instead of relying on implicit state.
