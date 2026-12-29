---
id: llm/skill-contract
section: llm
slug: skill-contract
title: Tool and App Contract
summary: What a class must satisfy to be discovered as a tool an agent may call, or as an app the shell opens.
order: 50
locale: en
status: canonical
verified_against: 2026.12.24.0813
keywords:
  - AsTool
  - AsApp
  - tool
  - contract
---

# Tool and App Contract

Commands and classes annotated with core's `#[AsTool]` (`Semitexa\Core\Tool`) are discoverable by the Planner and executable by the `SkillExecutor`. Users interact in prose ("create a skin about sunset at sea"), and the LLM routes to `skins:generate`. The same declaration is what an MCP client is offered on the `mcp` surface. `#[AsAiSkill]` from `semitexa/llm` still works as a deprecated shim for two releases.

## Tools shipped by platform-ui

Inspect the live registry:
```bash
bin/semitexa ai:tools --json     # every tool: surfaces, MCP hints, confirmation
bin/semitexa ai:skills --json    # what the assistant's planner is shown
```

### `skins:generate`

- **hints**: `destructive: false`
- **confirmation**: `WhenMutating` (asks before `--write`)
- **supportsDryRun**: `true`
- **exposeArguments**: `algorithm`, `hex`, `prompt`, `name`, `write`
- **operatorOnly**: `true`

### `skins:explain-prompt`

- **hints**: `destructive: false`
- **confirmation**: `Never` (writes nothing)
- **supportsDryRun**: `false`
- **exposeArguments**: `prompt` (required)
- **operatorOnly**: `true`

### `skins:refine`: not a tool

Refinement is an operator command, not a Planner route. `skins:refine` has no `#[AsTool]` attribute, so prose like "make it darker" reaches `skins:generate` (fresh regeneration from a prompt) rather than `skins:refine`. Add the attribute in a consumer project if you want LLM-driven refinement routing.

## Adding a tool to a consumer project

Any console command can become a tool. Annotate it with `#[AsTool]` and the registry picks it up.

```php
use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\ToolConfirmation;

#[AsCommand(name: 'my-app:report:generate', description: '...')]
#[AsTool(
    summary: 'Generate a PDF report for a given period.',
    useWhen: 'user asks for a report, PDF export, period summary',
    avoidWhen: 'user just wants to preview data — use my-app:report:show',
    destructive: false,
    idempotent: true,
    confirmation: ToolConfirmation::WhenMutating,
    supportsDryRun: true,
    exposeArguments: ['period', 'format', 'output'],
    // Without this the tool is CLI-only — see Surfaces below.
    surfaces: ['console', 'web'],
)]
final class GenerateReportCommand extends Command { /* ... */ }
```

A class that is not a command implements `ToolInterface::call(array $arguments, ToolCall $call): ToolResult` and gives its own `name`. It returns `ToolResult::error()` for a request it could not carry out, so the caller can tell a refusal from a success.

### The hints are MCP's, and they assume the worst

`readOnly`, `destructive`, `idempotent` and `openWorld` are the Model Context Protocol's own tool annotations. Their defaults are pessimistic, as MCP's are: a tool that says nothing is taken to change things, destroy things, do more on a second call, and reach outside the application. Say what is true:

| The tool | Declare |
|---|---|
| only reads | `readOnly: true` |
| writes, but deletes or overwrites nothing | `destructive: false` |
| a second call with the same arguments changes nothing more | `idempotent: true` |
| stays inside the application | `openWorld: false` |

## Surfaces: where a tool appears

`surfaces` says where a tool exists. It is not decoration: `SkillManifest::forChannels()`
is what a planner is shown, so a tool on the wrong surface is a tool the assistant will
never propose, and `SkillExecutor` re-checks it at run time and refuses a tool that was
not exposed there.

**The default is `['console']`, and that is the thing that catches people.** A tool that
declares nothing is a CLI tool: the OS console will not see it, and neither will a bot or an
MCP client.

| Surface | Who asks for it |
|---|---|
| `console` | the CLI assistant (`bin/semitexa ai`) |
| `web` | HTTP surfaces, and the OS console (`SkillLoopRunner` asks for `web` and its apps) |
| `telegram` | a Telegram bot |
| `mcp` | an MCP client |

A tool may declare several. `content-list` ships as
`surfaces: ['console', 'telegram', 'web']`, so the same listing answers on the CLI, in a bot
and in the OS console.

`ui` is not a surface. A window is an app, below; `#[AsTool]` refuses `ui`.

### Surfaces from the environment

`surfaces` accepts a string as well as a list, so one variable can carry the whole set,
useful when a project decides which surfaces a tool belongs on:

```php
surfaces: 'env::MY_APP_TOOL_SURFACES::console,web'
```

The string is split on commas after resolving.

**A tool must resolve to at least one surface.** An empty result is rejected rather than
accepted, because a tool on no surface sits in the registry and can never be offered,
invisible everywhere, and an unset variable with no default is one typo away. To turn a
tool off, say so: `allowed: false`.

## Apps: a window instead of a run

`#[AsApp]` declares a window the shell opens on its `entry` route. An app runs nothing, so it
has no surfaces, hints or confirmation. `ToolRegistry` never lists it, and an MCP client never
sees it. It needs a `name`, a `title` and an `entry`. A class is a tool or an app, never both.

An app may take launch arguments, saying what to open it at:

```php
use Semitexa\Core\Tool\AsApp;

#[AsApp(
    name: 'Content',
    title: 'Content',
    entry: '/os/app/cms',
    icon: 'file-pen',
    exposeArguments: ['name', 'ref'],
    argumentHints: [
        'name' => 'The page as the person named it, in their own words.',
        'ref' => 'Exact ref, e.g. "regmus:page:7" — only when you already have one.',
    ],
    summary: 'Open a page of the site for editing.',
)]
final class ContentEditorSkill {}
```

A launch argument is a lowercase word; a hint for an argument the app does not take is
refused. The OS dialog hands the window a `ref` (and a Files `path`) on its entry URL as a
query parameter.

### The page in the window

The entry page is your own. Extend the OS's layout for windows, and it has the look of the OS around
it, in light and in dark:

```twig
{% extends '@project-layouts-Os/layouts/window.html.twig' %}

{% block title %}Orders{% endblock %}
{% block main %}{{ component('platform.grid', {endpoint: '/os/app/orders/rows'}) }}{% endblock %}
```

- A grid or a form alone in `main`
  [fills the window](../rendering/components.md#a-place-that-a-grid-or-a-form-fills): the filters and
  the pages of the one, the title and the buttons of the other stay at its edges, and only rows or
  fields scroll. Beside its own button such a form has Reset and Cancel.
- The blocks `top` and `bottom` are for content of your own that stays in place while `main` scrolls.
- A link with `?ref=` or `?window=` on the address of an app opens in a window of its own.

A window that holds changes nobody saved asks before it closes: by its cross, by Cancel, or together
with the window it was opened from. A
[`platform.form`](../rendering/ui-forms.md#changes-nobody-saved) says that it holds some; a page with a
form of another kind sets `data-unsaved` on `<html>` while it does, and takes it away. In a window of
its own the browser asks, in its own words. Closed from another tab or by the assistant, a window goes
without a question.

### `#[AppWindow]`: a window that behaves otherwise

It stands on the app's class, once for each window that needs it:

```php
use Semitexa\Core\Tool\AppWindow;
use Semitexa\Core\Tool\AsApp;

#[AsApp(name: 'Orders', title: 'Orders', entry: '/os/app/orders')]
#[AppWindow('record', askUnsaved: false)]
#[AppWindow('quick', buttons: ['save'])]
final class OrdersApp {}
```

Without a name it is the app's main window. With one it is another, and `/os/app/orders?window=quick`
opens it, so two windows over one page can behave differently. `buttons` says which of `save`, `reset`
and `cancel` a form in the window has. A window with no attribute of its own is as the main one, and
that asks and has all three unless it says otherwise.

## Whose launcher a tool or app is in

On an install with several sites, a site's admin is offered only part of the manifest. A tool or app
from a project module reaches the tenants that module is mapped to with `TENANT_*_MODULES`, and
no one else but the operator. One shipped in a `semitexa/*` package and mapped to no tenant
reaches every admin, because those act on the console and the session, not on one site's
content; mapped, it reaches only the tenants it is mapped to. Any other package, such as a
project's own `packages/acme-admin` or `vendor/acme/admin`, counts as project code: unmapped, it is
the operator's only. The rule is core's `ToolTenantScope`, and the MCP endpoint below applies it too.
A site's own word goes before it: an application can be [on, off or restricted on one site](../platform/app-access.md).

A packaged tool or app that reads or acts across sites, such as the OS Terminal, Updates and
Queues apps or `skins:generate`, says so with `operatorOnly: true`: it then stays out of every
tenant admin's launcher and planner, a dialog for it is refused, and only the operator (the Owner,
or anyone with OS sign-in switched off) can open or run it from the OS. A request straight to the
tool's or app's entry URL or command does not pass through the manifest, so the entry must still refuse a
caller it is not for: an OS window does it by implementing `OsOperatorSurfaceInterface`, and the
console then answers a tenant admin with 403.

## Serving tools over HTTP: `POST /mcp`

`semitexa/mcp` serves the tools on the `mcp` surface to an MCP client over HTTP, at
`POST /mcp`. It is off until the project turns it on, for all its sites or for some:

```dotenv
# every site of the app
MCP_ENDPOINT=on
# or these two, by tenant id; the root site is `default`
MCP_ENDPOINT=cloud,museum
```

On a site where it is off, `/mcp` answers 404 to everyone.

**Who may call it.** Whoever sends a Bearer token of one of three kinds, all kept by `semitexa/api`:

| Token | Who makes it | It works as |
|---|---|---|
| a machine credential with the `mcp` scope | you, with `api:credential:issue` | the operator's agent, on one site or on all |
| an access token | a person, in **Settings** of Semitexa OS | that person, on their site |
| a connected application | a person, who [signs in and allows it](#let-a-person-connect-their-own-agent) | that person, on their site |

A project can let in fewer of them: bind an `McpCallerResolverInterface` of its own, which gets the
checked credential and answers `null` to refuse it with 403. It cannot let in anybody who does not
hold the `mcp` scope. For those it lets in, it makes the `McpCaller` itself, with the tenant and the
account of the credential. Leave out neither: a caller without both is the operator, who sees every tool.

A session never grants access, and a client must not send a session cookie: a signed-in session is
resolved before the Bearer token, and the route then refuses it with 401 even when the Bearer token
is valid. A machine credential is sent as `Authorization: Bearer <id>:<secret>`:

```bash
# one site's agent
bin/semitexa api:credential:issue acme-agent --scope=mcp --tenant=acme --expires-in=90d
# the operator's agent, on every site
bin/semitexa api:credential:issue ops-agent --scope=mcp --all-tenants --expires-in=90d
```

A request without a credential, with a wrong secret, or with a tenant credential sent to
another tenant's host is answered 401. A credential without the `mcp` scope is answered 403, and so
is a request from a page on another site. Name a browser client of yours in `CORS_ALLOW_ORIGIN`, and
add `MCP-Protocol-Version` to `CORS_ALLOW_HEADERS` beside `Content-Type` and `Authorization`.

**What it lists.** Whose tools a caller is shown comes from the credential, never from an
argument. Which site a call acts on is the host the request was sent to: an `--all-tenants`
credential does not pick a site, it is accepted on every one.

- an operator credential (`--all-tenants`) sees every tool on the `mcp` surface, including
  `operatorOnly` ones;
- a tenant credential sees what [the rule above](#whose-launcher-a-tool-or-app-is-in) gives
  that tenant: tools of modules mapped to it, and tools of `semitexa/*` packages that are mapped
  to no tenant. It never sees an `operatorOnly` tool. A `semitexa/*` package that is mapped
  with `TENANT_*_MODULES` reaches only the tenants it is mapped to.

- an access token or a connected application sees, of those tools, only the ones that say
  `audience: ToolAudience::Members`. The default is `ToolAudience::Staff`, so a tool nobody thought
  about is never handed to a person's agent, not even when that person is the site's admin. A tool of
  an app the site gives only to some people needs the grant too.

A tool the caller is not shown cannot be called by guessing its name either.

**Which tools it serves.** Only a class that implements `Semitexa\Core\Tool\ToolInterface`.
A tool that is a console command (`#[AsTool]` on an `#[AsCommand]`) is not run over HTTP.

The tool is built by the container, so its injections work. It is called with a `ToolCall`
whose `surface` is `mcp`, whose `tenantId` is the tenant the request resolved to, the same tenant
its tenant-aware stores use, and whose `actorId` is the person's account id, or the credential's id
when no person is behind the call. An operator credential changes what is listed, never whose data a
call touches.

**The wire.** Stateless Streamable HTTP: one JSON-RPC 2.0 message per request, JSON back.

| Request | Answer |
|---|---|
| a request (`initialize`, `tools/list`, `tools/call`, …) | 200 with a JSON-RPC response, `Cache-Control: no-store` |
| a notification, or the client's response to a request | 202, empty |
| a body that is not JSON | JSON-RPC error -32700 |
| JSON that is not one message object (`{}`, a list, a batch) | JSON-RPC error -32600 |
| a body over 1 MiB | 413 |

When a tool throws, the caller reads `"<tool>" failed (ref …)` and never the exception's text.
The log keeps that text under the same ref.

**What it is called.** On connecting (`initialize`) an agent reads the server's name, version and
instructions. The name is `semitexa` and there are no instructions, until the project says otherwise:

```php
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Mcp\Domain\Contract\McpIntroductionInterface;
use Semitexa\Mcp\Domain\Model\McpIntroduction;

#[SatisfiesServiceContract(of: McpIntroductionInterface::class)]
final class ShopIntroduction implements McpIntroductionInterface
{
    public function introduce(string $tenantId): ?McpIntroduction
    {
        return $tenantId === 'shop'
            ? new McpIntroduction('Acme shop', 'Call find_product first; place_order needs the id it returns.')
            : null; // the other sites keep the default
    }
}
```

Everybody who may connect reads the answer, so it says nothing about one person. When it throws, the
error is logged and the agent gets the default.

### Let a person connect their own agent

A person gives Claude, ChatGPT or another MCP client one address, `https://<site>/mcp`, and no token.
They sign in on the site and allow it there (OAuth 2.1). The site needs `semitexa/mcp`,
`semitexa/api` and `semitexa/os`, and three settings:

```dotenv
APP_URL=https://example.com
MCP_ENDPOINT=on
OAUTH_SERVER=on
```

`APP_URL` is the site's own https address with no path, and a request that came to any other host is
offered no sign-in. Plain `http` works for `localhost`, `*.localhost` and `*.test`, to try it on your
machine.

On an install with several sites, name the ones that have it by tenant id, in both settings, and give
each its own address:

```dotenv
MCP_ENDPOINT=cloud,museum
OAUTH_SERVER=cloud,museum
TENANT_CLOUD_PUBLIC_DOMAIN=cloud.example.com
TENANT_MUSEUM_PUBLIC_DOMAIN=museum.example
```

The root site is `default`; its address is `APP_URL`, or `TENANT_DEFAULT_PUBLIC_DOMAIN` without one. Any
other site without a public domain is at `APP_URL` only when that host is among its own
`TENANT_<ID>_DOMAINS`. A site that states no address has no sign-in for agents.

For Claude Code:

```bash
claude mcp add --transport http my-site https://example.com/mcp
```

Then type `/mcp` in a session, choose the server and sign in. What the person sees:

1. The browser opens the site's desktop. If they are not signed in, they sign in first; the request
   waits ten minutes.
2. A dialog names the application, their account, and the address the answer goes to. Any program
   may register, under any name, so the dialog says when the site does not know the application. It
   knows Claude and ChatGPT by the address their answers go to. Claude Code takes its answer on your
   own computer, as any program there could, so it is always one the site does not know: allow it
   when you have just started the connection yourself.
3. They press **Allow**, and the agent works as them at `/mcp`, and nowhere else on the site. The
   dialog comes with every new connection: an earlier yes is not taken for this one.

A connection renews itself, and ends 30 days after its last renewal. The person sees theirs in
**Settings**, under **Connected applications**, and ends one there. A password reset from an email
link ends all of them, and so does disabling or deleting the account. An account that is enabled
again gets none of them back: the person connects their agent anew.

Some people cannot allow a connection:

- the owner of the install, whose account belongs to no site. Signed in as a user, the owner makes an
  access token in that user's Settings instead, for 7, 30 or 90 days;
- someone who still has the password an administrator gave them. They choose their own first;
- someone whose account belongs to another site, or is not let into this site's desktop.

## Internal LLM consumption (not tool-based)

When a platform-ui command needs to call the LLM **inside** its own logic (not via Planner), it depends on `LlmProviderInterface` directly:

```php
public function __construct(private readonly LlmProviderInterface $provider) {
    parent::__construct();
}
```

`PromptResolver` in platform-ui uses exactly this pattern — the `--prompt` mode of `skin:generate` is a normal CLI invocation that reaches into the LLM internally, not a Planner decision.

## Reproducibility guarantee

Every LLM-generated skin includes its full provenance in `skin.json`:

```json
{
  "source": "prompt",
  "prompt": "...",
  "llm": {
    "skill": "platform-ui.skin.resolve-prompt",
    "skill_version": "1.0",
    "model": "gemma4:e2b",
    "attempts": 1,
    "rationale": "..."
  },
  "algorithm": "brutalist",
  "seed": "#d93025",
  "knobs": { "shadow_offset": "pronounced", "contrast_boost": "high", "shadow_color_mode": "brand" },
  "mode": "light",
  "tokens": { /* ... */ }
}
```

Any LLM-generated skin can be re-generated offline via `skin:generate <algorithm> "<resolved.seed>" --knob=…` without touching an LLM. The LLM is a UX layer, never a load-bearing dependency. `history[]` on the manifest records every generate + refine event on the skin — see [skin refinement](../platform/skin-refinement.md).
