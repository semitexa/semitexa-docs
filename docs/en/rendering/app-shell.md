---
id: rendering/app-shell
section: rendering
slug: app-shell
title: App Shell
summary: A multi-page admin feels like one application: mark which regions change per page, and the framework derives the chrome-less variant and its client.
order: 120
locale: en
status: published
verified_against: 2026.09.19.1020
keywords:
  - shell_region()
  - X-Semitexa-Shell
  - SemitexaNavigation
  - registerRegion()
  - data-nav="off"
  - semitexa:navigation:swapped
  - semitexa:navigation:committed
---
# App Shell

Mark the region that changes per page. The framework sends only that region on a navigation, and ships the client that asks for it.

## The problem

Every console reinvents the same thing: a chrome-less variant of its own layout, a router to fetch it, and the arbitration between "re-render this region" and "replace the working area". Measured on a real console before this existed, `/app/calendar` was 102413 bytes as a document and 7374 as a fragment — **93% of every navigation was the same sidebar being sent to replace itself.**

The fix people reach for is a branch in the layout, which is a second copy of the page's structure. A second copy drifts, silently, in whichever shape gets exercised less.

## How it works

A layout marks its per-page regions on the elements it already has:

```twig
<nav class="sidebar">…</nav>

<main class="content"{{ shell_region('main') }}>
    {{ content|raw }}
</main>
```

That is the whole consumer-facing surface. A request carrying `X-Semitexa-Shell: 2` gets a JSON envelope of those regions plus the title and the page's assets; a request without it, or with a lower number, gets the document it always got — unless it asks for `Accept: application/json`, which selects that page's JSON representation, a third body described below.

**One renderer, two shapes.** The chrome-less variant is *read back out of* the rendered document, never rendered its own way. A direct hit, a bookmark, a crawler and a visitor with no JavaScript get exactly what they got before — from the same route, handler and template — and parity is structural rather than something a test has to keep proving.

## The client

`platform-ui/navigation` ships with the framework and activates itself on any page that marks a region. It intercepts plain same-origin link clicks, fetches the chrome-less shape, and:

- moves `pushState` and the DOM **in one synchronous block**, so the address bar and the markup never disagree;
- judges a history step against the URL it last **committed to**, not against what is on screen — back pressed before a page has landed would otherwise compare the new URL to the page still showing, decide nothing changed, and leave the console under a foreign address;
- takes scroll restoration off the browser, which otherwise restores an offset that belonged to the previous page;
- moves focus into the swapped region and announces the new title through a polite live region — a reload does both for free and a swap does neither;
- re-creates any `<script>` inside arriving markup with **this** document's nonce, because a script parsed out of a fragment is inert until re-created and carries the wrong nonce if it is not;
- loads the scripts the arriving page adds outside its regions, and waits up to a second for the stylesheets it adds to the tab, before it swaps anything;
- hands the URL back to the browser on any failure. A navigation that cannot be completed as a swap becomes an ordinary one.
- hands it back as well when a script or a stylesheet the tab has comes with another version (`?v=…`) in the arriving page. That is how the client tells a page of another release, and it is all it looks at: a release that shares no address with the tab goes unnoticed. A tab keeps the import map and the modules it was opened with, so the page's new scripts would run on the old ones and its components could stay empty. The number in the header says that the client compares: `2` does, and a tab opened before a site had this client sends `1` and gets the document.
- cross-fades the old region into the new with a **view transition** when the app opted in (`<body data-app-view-transitions>`, which the app-shell layout sets from `appViewTransitions`), the browser has one, and motion is not reduced. The synchronous commit — history and DOM together — runs inside the transition's update callback, and the navigation token is checked again there. An app that did not opt in keeps the immediate swap.

`data-nav="off"` on a link is the escape hatch: a sign-out, a download, a different app.

### What the page does after a swap

A swap replaces regions, and what lives outside them stays: a component in the sidebar, a feed in the top bar. The arriving page still gets its own session and stream. The envelope carries the page's `semitexa-ui-sse-session` and `semitexa-ui-transport-mode` metas, and the client moves everything over:

- deferred slots of the arriving page fill as on a full load, and the old page's stream closes;
- a feed outside the regions moves to the new session. On a page with no session it pauses, a grid fetching its rows once, and the next live page resumes it with the current view. A feed first opened on a page with no session stays on pull;
- a component outside the regions keeps the context it was drawn with, which names the first page's session. The client says which session it listens on, and the answer to that component's event comes back in the response instead of over a stream that is gone. When that context expires, the component's next event renews it, as on any page: it is drawn again, or its events are signed again. One that cannot be renewed says that it is out of date ([A page left open](ui-events.md#a-page-left-open)).

Two events tell your own script where a swap has got to:

| Event | When | Use it for |
|---|---|---|
| `semitexa:navigation:swapped` | The regions, title and metas are in place, before the region's scripts run | Anything that has to follow the page's session: a stream, a subscription |
| `semitexa:navigation:committed` | The region's external scripts and its classic inline ones have run; an inline module may still be pending | Anything that needs those scripts: reading what they drew, analytics |

```js
document.addEventListener('semitexa:navigation:swapped', (event) => {
    console.log('now on', event.detail.url);
});
```

`committed` also carries `title` and `regions`. It can come late, because it waits for external scripts in the region, and it does not come at all when one of them fails to load, takes more than a second, or is a module that does not run (an import it cannot resolve, an error as it starts): the URL then goes back to the browser. A classic script that loads and then throws does not stop it.

Register these listeners in an external script outside the regions, which runs once. A script inside a region runs after `swapped` has fired, so it would miss the swap that brought it, and a classic one runs again each time its region comes back, adding one more listener to `document` every time; an external module runs only once. A region script does its setup where it stands, when it runs. An inline script outside the regions of the arriving page does not run at all: of what stands there, only external files are loaded. Those load before the swap, whatever their place in the document, so one that needs a script in a region or its markup belongs in the region too. When one of those scripts is missing, takes more than a second, or is a module that does not run, nothing is swapped and the browser loads the page.

## One authority, not two negotiating

A console ends up with two swap layers — one that re-renders a region (a filter, a sort, a page of results) and one that replaces the working area. Left to themselves, both push history, both listen to `popstate`, and **listener order decides correctness**.

A region layer registers with the authority instead of owning history for itself:

```js
window.SemitexaNavigation.registerRegion({
    matches: (url) => url.includes('filter='),
    apply: async (url) => { /* re-render the region */ return true; },
});
```

A region move **wins** over a page move for the same click, because it is the cheaper move. The same authority routes history steps, so the layer needs no `popstate` listener of its own.

## The one thing to get right on the server

One URL now answers THREE bodies — the document, the shell envelope on `X-Semitexa-Shell`, and that page's JSON representation on `Accept: application/json` — so the framework declares `Vary: X-Semitexa-Shell, Accept`. It sets it on every shape, including the document, which is the response that gets cached and the one a cache would otherwise hand the chrome-less JSON to. Naming only one of the two knobs tells a shared cache that the other's variants are interchangeable.

That third body is also why `Accept: application/json` is not how you ask for the shell: on a page route it already means "give me that page's JSON representation", which is a different resource. The shell header alone selects the shape, and the shipped client does not ask for `application/json` — it leaves `Accept` unset, so `fetch` sends its default `*/*` rather than the header that would select the other resource.

## Why this matters

Without this, "make the admin feel like one app" is a project-sized decision: a second layout, a router, a history contract, and a list of traps that each cost a round of debugging — the same list in every project. Marking a region is a declaration. Everything above it is the framework's problem.

## The sidebar shell layout

Platform UI ships a complete application layout: a top bar, a sidebar, and the working area.

```twig
{# your module's layouts/app.html.twig #}
{% extends '@platform-ui/layouts/app-shell.html.twig' %}
{% set appName = 'Admin' %}
{% set appNav = [
    {label: 'Content', items: [
        {label: 'Articles', href: '/admin/articles', icon: 'file-text', match: 'prefix'},
        {label: 'Media', href: '/admin/media', icon: 'image', permission: 'media.read'},
        {label: 'Settings', href: '/admin/settings', icon: 'settings', permission: null},
    ]},
] %}
```

An item with a `permission` is listed only for a visitor who holds it ([`can()`](../auth/requires-permission.md)).
`permission: null` means signed in. A group left with no items is not listed.

Pages extend that layout and fill `title` and `main`. Other blocks:

- `brand`, `topbar_end` — the top bar;
- `sidebar`, `sidebar_footer` — the sidebar;
- `breadcrumbs`, `footer` — the working area;
- `head_extra` — the document head.

| Concern | What the layout does |
|---|---|
| **Navigation** | Groups are `<details name="app-nav">`, so one group is open at a time. The group holding the current page opens, and the current link gets `aria-current="page"`. The server decides which page is current: an exact path, or `match: 'prefix'`. |
| **Width** | A container query on the shell, not a viewport media query. Below 56rem of shell width the sidebar becomes a drawer. |
| **Drawer** | The same `<nav>` is a native `popover`: the menu button opens it with `popovertarget`, and Esc or an outside click closes it, as does choosing a link. On a wide shell the popover attribute is overridden and the nav is a static column. |
| **Rail** | The collapse button turns the sidebar into an icon rail. Every item stays reachable, and the labels stay for assistive technology. The choice is kept in `localStorage` and applied before paint. |
| **Search** | The top bar carries the Ctrl+K command palette (`appPalette: false` removes it). |
| **Motion** | `appViewTransitions: true` cross-fades navigations between the app's pages (`@view-transition`), while the top bar and sidebar stay put. Use it only when every page under `appHome` uses this layout, because both documents must opt in. A link out of the app skips the transition, so the destination does not log a skipped-transition error. The auth layout reads the same variable, so sign-in and the app cross-fade too. Reduced motion turns it off. |
| **Styles** | Tokens only, `@scope ([ui-app-shell])`, light and dark. |
| **Region swaps** | `appShellSwap: true` marks `<main>` as the app-shell region, so navigation swaps only it (see above). The sidebar then re-marks the current page after each swap. |

A skip link ("Skip to content") is the first focusable element.

