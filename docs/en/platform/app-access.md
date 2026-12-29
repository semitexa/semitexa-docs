---
id: platform/app-access
section: platform
slug: app-access
title: App Access per Site
summary: Turn an application on, off or restricted on one site, grant it to an account or a group from the CLI, and make every part of your own application follow that.
order: 95
locale: en
status: canonical
verified_against: 2026.12.29.1016
keywords:
  - app:site
  - app:grant
  - app:access
  - PartOfApp
  - AsApp
  - AppAccessRule
---

# App Access per Site

An application is a class with core's `#[AsApp]` ([Tool and App Contract](../llm/skill-contract.md)). `semitexa/platform-user` keeps what each site says about it and to whom the site granted it. Nothing has to be set up: a site that says nothing works as it did before.

## What a site can say

| State | Who opens the application on that site |
|---|---|
| nothing | whom [the module rule](../llm/skill-contract.md#whose-launcher-a-tool-or-app-is-in) offers it to |
| `on` | everyone of the site, also when its module is mapped to no site |
| `off` | nobody; its data stays |
| `restricted` | the site's admins, and the accounts and groups it is granted to |

- **The owner** opens every application this install allows, on every site, whatever the site says. A console that asks for no sign-in takes whoever is at it for the owner.
- **The role stays the limit.** `on` and a grant lift nobody: a member is offered only applications for members, an editor only those for content. A grant of an application for staff to a member is refused.
- **Not managed by any site:** an application with `operatorOnly: true` (the owner's), with `essential: true` (Settings, so that nobody is shut out of it), or one that `allowed` turns off in this install.
- **A lost site refuses.** In an install with tenancy, a request whose site is not known opens no managed application, except for the owner.

## Set it from the CLI

```bash
bin/semitexa app:list                                             # every application and its limits
bin/semitexa app:list --tenant=acme                               # and what this site says about each
bin/semitexa app:site --tenant=acme --app=Notes --state=restricted
bin/semitexa app:grant --tenant=acme --app=Notes --user=ada@example.com
bin/semitexa app:grant --tenant=acme --app=Notes --role=sales     # a group is a stored role
bin/semitexa app:access --tenant=acme --app=Notes --user=ada@example.com --events=20
bin/semitexa app:revoke --tenant=acme --app=Notes --role=sales
bin/semitexa app:site --tenant=acme --app=Notes --clear           # back to the module rule
```

- `--app` is the application's `name`, as `app:list` prints it.
- `--tenant` is required when tenancy is on (only `app:list` goes without), and left out in an install with one site. A site the install does not know is refused without `--unknown-tenant`. The root site of an install with tenancy cannot be named here.
- `--role` takes a [stored role](../auth/rbac.md#stored-roles) of that site, or a shared one of that name (`--shared` when both exist). The grant holds on the named site only, for a shared role too.
- Grants are kept whatever the state is, and count while the site is `restricted`.
- `app:access` says what the rule answers the account of `--user`, and lists the last changes with `--events`. Every change is recorded with who made it: `cli`, or `cli:<label>` with `--by=<label>`.
- `--json` prints one object. The exit code is 0 when it is done, 1 when it was refused or an option is wrong, 2 when it failed.

Your own code changes the same through `AppAccessStore`. It checks who asks: the owner sets a site's state, the owner or an admin of that site grants and revokes.

## What closes with an application

A change counts from the next request; nothing is remembered between requests.

- **Its routes** answer 403 with the header `X-Os-App-Closed`, for a guest too. It holds the name, percent-encoded, or `-` when the application cannot be named. An SSE stream of the application ends at its next tick.
- **The OS console** leaves it out of the launcher, and the assistant does not offer or open it. An open window closes when one of the application's routes next refuses it.
- **Its MCP tools** are neither listed nor callable by name. A personal token is an ordinary account, an admin's or the owner's too: it needs the grant and reaches only the tools for members. A credential of the site passes `restricted`.
- **Its CRUD screens** are left out of `crud_nav()`, the command palette and the [dashboard](../rendering/dashboards.md).

## Make your own application follow it

A route belongs to the application whose `entry` it is or starts under (an `entry` of `/` is that one route only). Say it with `#[PartOfApp]` on every part that does not:

```php
use App\Modules\Notes\Application\Service\NotesApp;
use Semitexa\Authorization\Attribute\AsProtectedPayload;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Tool\PartOfApp;

#[PartOfApp(NotesApp::class)]                 // the class that carries #[AsApp]
#[AsProtectedPayload(path: '/notes/export', methods: ['GET'], responseWith: ResourceResponse::class)]
final class NotesExportPayload {}
```

- **A payload** whose path is outside the entry path.
- **A tool** (`#[AsTool]`) of the application.
- **A form's submit action, a grid's action, a component and the handler of its event.** What a page sends through platform-ui comes by one route that is part of no application, so a window opened before the site turned the application off could still write. With the attribute the action does not run: the form or the grid says that the application is not open to the visitor, and a component's event is answered 403 `app_closed`.

`#[PartOfApp(null)]` says the opposite: a class under the entry path that is part of no application, such as the images of a published page.

`bin/semitexa app:list` also names what is wrong in the code: two applications of one name, or a `#[PartOfApp]` that names a class without `#[AsApp]`. Such parts are refused to everyone, the owner included. Two applications on one entry path are named too: a route under it is refused until it carries `#[PartOfApp]`. The command exits with 1 then, and for a wrong `#[AppWindow]`, which closes nothing.

## When the answer cannot be read

- Before `bin/semitexa orm:sync` made the tables, every site keeps the module rule. The log says so at most once a minute.
- After that, a failed read refuses the application to everyone but the owner. When only the grants cannot be read, the site's admins still open a restricted one. A site that restricted an application does not open it to all because its database was down.

## What it is not

App access is about the application: its windows, routes and tools. It does not hide a module's public pages outside the entry path, and it is no permission inside the application. Who may do what there stays with [roles and permissions](../auth/rbac.md).
