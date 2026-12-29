---
id: cli/ai-tooling
section: cli
slug: ai-tooling
title: Semitexa Dev
summary: Semitexa Dev is the project-aware layer for orientation, planning, structural inspection, runtime debugging, durable work memory and precise verification.
order: 50
locale: en
status: canonical
verified_against: 2026.12.03.0000
aliases:
  - AI tooling
  - agent tooling
  - developer tools
  - observatory
keywords:
  - semitexa-dev
  - ai:orient
  - ai:task
  - ai:ask
  - ai:context
  - ai:plan
  - ai:work
  - ai:epic
  - ai:trace
  - ai:verify
  - ai:observe
  - ai:report
  - project graph
  - structured JSON
related_documents:
  - get-started/ai-console
  - project-graph/overview
  - project-graph/inspection
  - project-graph/impact
  - cli/scaffolding-generators
  - cli/runtime-maintenance
---
# Semitexa Dev

Semitexa Dev is the project-aware operating layer for people and coding agents working on a Semitexa application.

It answers six practical questions:

1. What state is this project in?
2. What kind of task is this?
3. Where does the relevant behavior live?
4. What is running right now?
5. What should be verified after the change?
6. What must survive when the current context ends?

The agent remains the reasoning system. Semitexa supplies verified project facts, execution tools, durable work state, and targeted checks. Keeping those roles separate matters: a model can propose a change, while the project can prove what routes exist, what a class affects, which process failed, and whether the edited result is valid.

```semitexa-diagram
title: Semitexa Dev operating loop
node: orient | Orient | Read current project state | 0 | 0
node: classify | Classify | Choose recipe and risk | 1 | 0
node: inspect | Inspect | Ask structure and runtime | 2 | 0
node: plan | Plan | Score the exact file set | 3 | 0
node: edit | Edit | Apply the focused change | 3 | 1
node: verify | Verify | Run relevant checks | 2 | 1
node: record | Record | Preserve decisions and next step | 1 | 1
edge: orient -> classify | intent
edge: classify -> inspect | scope
edge: inspect -> plan | evidence
edge: plan -> edit | act
edge: edit -> verify | prove
edge: verify -> record | preserve
edge: record -> orient | next session
```

## The operating loop

For a normal code change, the Semitexa Dev loop is:

```text
orient → classify → inspect → plan → edit → verify → record
```

| Stage | Primary command | Result |
|---|---|---|
| Orient | `ai:orient` | Git state, active work, recent traces, last verification, and the next useful action |
| Classify | `ai:task` | A recipe, confidence score, risk hint, and suggested generator chain |
| Inspect | `ai:ask`, `ai:context`, `ai:review-graph:*` | Runtime and structural facts scoped to the task |
| Plan | `ai:plan` | Risk assessment for the recipe and exact file set |
| Edit | `make:*` or a focused manual edit | A change that follows discovered project conventions |
| Verify | `ai:verify` | The smallest relevant syntax, lint, structure, static-analysis, and test set |
| Record | `ai:trace`, `ai:work`, `ai:epic` | Durable decisions and next steps for a later session |

This is a decision loop rather than a mandatory ceremony. A focused one-file fix can stay inline. Work that spans modules, contains branching decisions, or may outlive the current context belongs in an epic with small work items.

## Start a session with facts

Use `ai:orient` before assembling project state from unrelated Git, task, and log commands:

```semitexa-command
bin/semitexa ai:orient --json
---
JSON envelope with artifact `semitexa-dev.ai-orient/v1`, current Git and work state, and contextual `next_command` suggestions.
```

The response combines repository state with active Semitexa work artifacts. Its `next_command` entries explain useful follow-ups based on the current state.

For a new executable request, classify the intent:

```bash
bin/semitexa ai:task "add tenant-aware invoice export" --json
```

The classifier returns a recipe and a confidence level. High confidence gives a reliable starting path. Low confidence is a signal to inspect the suggested alternatives or clarify the goal before running a generator.

## Choose the narrowest inspection tool

Use `ai:ask` for project facts that Semitexa can answer directly:

```bash
bin/semitexa ai:ask project --json
bin/semitexa ai:ask module --name=Billing --json
bin/semitexa ai:ask route --path=/invoices --method=GET --json
bin/semitexa ai:ask event --name=InvoiceIssued --json
bin/semitexa ai:ask mechanisms --area=ssr --json
bin/semitexa ai:ask logs --grep=invoice --level=ERROR --lines=200 --json
```

These commands describe discovered routes, handlers, resources, templates, services, events, logs, and framework mechanisms. They are preferable to broad text searches when the question is about framework structure.

Use `ai:context` after `ai:task` chooses a recipe:

```bash
bin/semitexa ai:context add_html_page --module=Billing --json
```

It returns nearby prior art and repository conventions, so a new page follows the module that already works instead of inventing a parallel pattern.

Use Project Graph when the question is about relationships or blast radius:

```bash
bin/semitexa ai:review-graph:query \
  --usages='Semitexa\Billing\Application\Service\InvoiceExporter' \
  --json

bin/semitexa ai:review-graph:impact \
  'Semitexa\Billing\Application\Service\InvoiceExporter' \
  --json
```

Project Graph follows structural edges such as `uses`, `implements`, `handles`, and `serves_route`. Full-text search remains useful for literal strings; it should not substitute for a dependency query.

## Plan against the real file set

Before a multi-file or uncertain edit, give `ai:plan` the recipe and the files you expect to touch:

```bash
bin/semitexa ai:plan add_html_page \
  --module=Billing \
  --files=packages/semitexa-billing/src/Application/Payload/Request/InvoicePayload.php,packages/semitexa-billing/src/Application/Handler/PayloadHandler/InvoiceHandler.php \
  --json
```

The result explains why the change is low, medium, or high risk. If the reported risk is higher than expected, reduce the file set, split the work, or inspect the newly exposed dependency before editing.

## Debug the runtime through the Observatory

`ai:observe` is the first stop for runtime behavior. It reports what actually ran instead of asking you to infer behavior from source alone.

```bash
bin/semitexa ai:observe ps
bin/semitexa ai:observe tail --kind=http --follow --duration=15
bin/semitexa ai:observe show --id=p-123 --source
```

The three views serve different questions:

| View | Use it for |
|---|---|
| `ps` | Live processes, recent completions, workers, and stale activity |
| `tail` | A bounded stream of new HTTP, queue, scheduler, or SSE lifecycles |
| `show` | One process with spans, queries, payload snapshot, timing, and optional source |

A request made with `?__trace=1` records a full waterfall. The same trace is available to humans at `/__trace` and to agents through `ai:observe show`.

The Observatory also shows the code's structure: its **graph** mode browses the project graph, and links a class to the recent traces that ran it. See [Browsing the Graph](../project-graph/viewer.md).

### Who can open the Observatory

In dev mode the developer surfaces under `/__`, including the Observatory, the Explorer sandbox and the UI Workbench, answer without a sign-in. They answer only the machine the project runs on, and every other caller gets a 404:

- **Allowed:** a browser on that machine at `http://<project>.localhost:<port>`, the URL `server:start` prints, or a command run inside the app container.
- **Refused:** `http://localhost:<port>` or `http://127.0.0.1:<port>` from the host. Seen from the container, that request looks exactly like one sent by a proxy on the same machine (nginx's default `proxy_pass http://127.0.0.1:<port>`), which would let every visitor of a public server in. Use the `*.localhost` name instead.
- **Refused:** another machine on the network, a page on another site, and a visitor forwarded by a proxy that names them in `X-Forwarded-For`.

To open the Observatory from another machine on purpose, set `SEMITEXA_OBSERVATORY_TOKEN` and send it as the `X-Observatory-Token` header. On a server that runs dev mode on purpose, `SEMITEXA_DEV_SURFACES=off` closes the surfaces to every caller; the Observatory still opens with the token, the Workbench does not.

Do not serve a dev-mode project to the internet. Nothing in a request tells apart a proxy that passes the visitor's `Host` through and forwards no address.

When a recorded request needs controlled reproduction, replay it in the development sandbox:

```bash
bin/semitexa ai:observe replay --id=p-123 --mutate status='"cancelled"'
```

Replay rolls writes back and records the differences from the original process. This makes it useful for testing a hypothesis without leaving mutated application state behind.

For quick handler feedback without HTTP, auth, or middleware, use `ai:invoke`:

```bash
bin/semitexa ai:invoke \
  --route=/invoices \
  --payload='{"page":1}' \
  --json
```

The response states which pipeline layers were omitted. Treat it as a handler probe, then use an HTTP or browser check when the complete request pipeline matters.

### A page's live timeline

```bash
bin/semitexa ai:observe timeline                 # the pages seen lately
bin/semitexa ai:observe timeline --id=sse_…      # one page, in order
```

In development, every page with a live stream (its KISS session id) keeps a timeline:

- `event`: a component's UI event, with its effects and how long it took;
- `frame`: each frame its stream wrote, with id and size;
- `subscribe` / `unsubscribe`: a feed attached or detached;
- `rerun`: a feed that re-ran, why (a write or a view change), and what it sent (a keyed patch, a
  whole page, or nothing);
- `replay` / `reset`: a reconnect resumed, or could not;
- `deferred`: a deferred component rendered, and how long it took.

The same timeline is at `/__observatory/timeline` for a human, linked from the Observatory panel.
It is written one short line at a time under `var/observatory/timeline/`, stops at 1 MB a page,
and is removed after a day. Outside development nothing is recorded; a record is one null check.

## Keep review evidence private

A screenshot, a recording, a request trace or a graph export made to prove a change shows whatever was on screen or in the database. Keep it in the evidence store, not in a pull request:

```bash
bin/semitexa ai:evidence add var/tmp/cart.png --kind=screenshot --data=synthetic --note="cart after the fix"
bin/semitexa ai:evidence list
bin/semitexa ai:evidence prune --dry-run --tmp
```

Each item lives in `var/evidence/<id>/` with a passport — what it is, whether it was made from synthetic or real data, who recorded it, when it expires (14 days by default). `var/evidence/` is in the project's `.gitignore`, and `lint:var-artifacts` fails `ai:verify` when anything else under `var/` is about to be committed.

Publishing is the operator's step, in their own terminal: `ai:evidence publish <id> --to="PR acme/shop#7"` checks the item — a picture of real data never goes, text is scanned for tokens and workstation paths — then asks for the id to be typed. It refuses without a terminal, so an agent cannot approve its own upload by accident. The same check guards `review-prep`'s PR description and `pr-reply.sh`.

The Observatory's **evidence** mode (`V`) lists the store: search, filters by kind, data, visibility and day, sortable columns, pages, and a passport with a preview for each item. It is dev-only, and files are served sandboxed.

## Keep long work recoverable

Semitexa stores long-lived work in three layers:

| Artifact | Responsibility |
|---|---|
| `ai:epic` | The outcome shared by several work items |
| `ai:work` | One executable leaf task with recipe, risk, context, and next step |
| `ai:trace` | Decisions, observations, failed hypotheses, and verification events |

Create an epic when work spans several modules or will not fit safely in one sitting:

```bash
bin/semitexa ai:epic start \
  --id=ep-invoice-export \
  --title="Ship invoice export" \
  --goal="Let tenant administrators export auditable invoice data." \
  --json

bin/semitexa ai:work start \
  --id=tk-invoice-export-http \
  --epic=ep-invoice-export \
  --title="Add the export endpoint" \
  --recipe=add_html_page \
  --risk=medium \
  --context-ref=packages/semitexa-billing \
  --next-step="Inspect the invoice route and generate the smallest export page." \
  --json
```

Write notes for the next working session: record the decision that would otherwise be debated again, the hypothesis already disproved, and the exact next command that restarts the work.

When several agents share one backlog, divide it by area: a word of your own for the part of the project a task belongs to.

```bash
bin/semitexa ai:work update --id=tk-invoice-export-http --area=billing
bin/semitexa ai:work list --area=billing,shop
bin/semitexa ai:make-it --area=billing
```

`ai:make-it --area` takes the tasks of that area and those that name none, and leaves the others to whoever works there; repeat the option or give a comma list for several. `ai:work list --area` shows only the tasks that name one of the areas in its comma list. A task the session already holds stays its own whatever its area. If no task names an area you asked for, the answer's `warning` says so. `ai:work start --area` files a task with its area, and `--area=""` on `update` takes it away.

Keep what *done means* in `--spec`, not in `--next-step`. The next step is rewritten every time work stops; the spec is the text the owner approves. `ai:work:approve` stores a hash of it with the owner's words. If the spec is edited afterwards (`ai:work update --id=<task> --spec="<text>"`), `ai:work show` and `ai:work resume` mark the task `spec_changed_since_approval`, and `ai:make-it` lists it as `spec_changed` on the task it names and asks the owner before anything is built on it, until the owner approves it again or the text is put back exactly as it was approved. The spec is compared as text, with line endings normalised and leading and trailing blanks ignored, so only a real edit counts. `--spec=""` takes the spec away, which is a change too. When you approve, name the spec the owner was shown: `ai:work:approve --id=<task> --spec-hash=<spec_hash> --words="<what they said>"`, with the `spec_hash` that `ai:work show` prints (8 characters are enough). The approval is refused if the spec is another one by then. Approving a whole epic (`--epic`) never takes a changed spec on the owner's behalf: such a task stays marked and is named under `spec_changed` in the answer, and is approved with `--id`. A task approved with no spec and no scenarios, and never given either, is never marked: a scenario added later is part of what changed.

Say what *done* looks like as acceptance scenarios: `ai:work start … --accept="when <trigger> -> then <outcome>"`, repeated, numbered from 1 in the order given. They are approved with the spec and are part of its `spec_hash`, so changing one after the yes marks the task like a changed spec. An approved task, or a bug, that has scenarios is closed by answering each of them: `ai:work update --id=<task> --status=done --proves=1=phpunit:SomeTest --unproved="2=<why no test can answer it, 20 characters or more>"`. The test named must be one that passed in the `ai:verify` run that proves the task; a refusal lists the scenarios and the tests that passed. This checks that the test ran and passed, not that it tests the scenario: the owner reads the pairing. A task without scenarios is closed as before, and so is one nobody approved that is not a bug. `ai:work show` keeps the answers under `scenarios`, and a task closed again keeps the ones it has. Scenarios are not edited in the call that closes a task: `--accept` together with `--status=done` is refused. Changing the list (reordering it, editing a scenario, dropping one) drops the answers kept for the old one, and reopening the task drops them too. A task whose spec or scenarios changed after the owner's yes cannot be closed until the owner approves it again, whether or not it still has scenarios.

## Verify the change, not the whole universe

Run `ai:verify` after a coherent edit:

```bash
bin/semitexa ai:verify \
  --files=packages/semitexa-billing/src/Application/Handler/PayloadHandler/InvoiceHandler.php,packages/semitexa-billing/src/Application/Resource/Response/InvoiceResource.php \
  --json
```

Semitexa classifies the changed files and selects the relevant checks. Depending on the diff, that can include PHP syntax, handler and DI lint, template validation, module structure, static-analysis rules, generated reference drift, or focused tests.

Verification runs in a fresh CLI process and sees saved files immediately. Restart the server only before exercising the long-running HTTP worker through a browser, `curl`, or E2E test.

### What a person sees

A passing test does not see the page. When a template or a stylesheet changes, `bin/semitexa ai:verify` also opens the pages it shows on:

- **Where:** in the e2e-runner on the host, against the app that is already running. Verify never starts or restarts the app.
- **How:** in light and in dark. A colour that fails only in dark is a real bug.
- **What it checks:** axe checks contrast, labels, names, the title and the language. The page check adds what axe does not see:
  - a page that uses `--ui-*` tokens with no skin linked;
  - a form field with no edge;
  - text against the window;
  - console errors;
  - an HTTP status of 400 or more.

**Which pages.** Only public GET routes that need no parameter, produce HTML and do not act when opened (logout, a sign-in start, submit…):

- a file in a module opens that module's pages;
- a package's file opens that package's pages;
- a file with no pages of its own, such as the theme or a layout, opens the project's pages.

**A page that needs a record**, such as an article at `/news/{slug}` or an editor opened with `?ref=…`, is opened only at an address you name, since only the project knows which records it has. Name it in the project's `composer.json`:

```json
"extra": {"semitexa": {"verify": {"pages": ["/news/first", "/os/app/cms?ref=pages:home"]}}}
```

- A named address is opened when the change chooses its route, like any page of that route. Up to 8 of them are opened in a run, besides the 8 below.
- Name a record that every database of the project has. An address that no page answers at, that answers 404 or leads to another page, leaves the run incomplete until you put it right. So does one that is not a plain path of the site: `{}`, `#`, a space and `..` are refused.
- A page behind a sign-in is opened when `CMS_E2E_EMAIL` and `CMS_E2E_PASSWORD` hold an account of the site. Without them the run says that nobody saw it, and passes.
- `composer.json` is committed: put no token or other secret into an address.
- A page that renders the changed template, needs a record and has no address named is said not to have been opened. That does not stop the run.

For a template, the module is what chooses the page, not proof that the page renders that template. For a stylesheet, a page counts only when it loads the stylesheet in both modes. Make sure a page that shows your template is in the list.

The shortest paths come first, and at most **8** pages are opened. Pages past the cap are not checked. `bin/semitexa ai:verify --files=… --list-pages` prints the list. Open the rest yourself when the change reaches further.

**When it is not a pass.** A page counts as checked only when the change could show on it. A finding in either mode fails the page, even when the other mode could not be checked. Without a finding, these are reported as incomplete, never as a pass:

- a page that could not be reached;
- a page seen in one mode only;
- a page that redirected elsewhere, such as to a sign-in page;
- a page that does not load the stylesheet that changed.

What the browser saw stays under `var/run/verify-e2e/<run>/pages/`, a screenshot per page and mode included.

**The page check needs a matching `bin/semitexa`.** The launcher, not the app, opens the pages. `bin/semitexa update` replaces the launcher together with semitexa/dev. A launcher you edited is left alone: `bin/semitexa update --write-scaffold-candidates` writes the new one beside it as `bin/semitexa.new` to merge. Until you merge it, every page is reported as incomplete and the reason names what is missing.

## Report framework defects with evidence

When a project must work around a Semitexa defect, capture the defect as part of the fix:

```bash
bin/semitexa ai:report \
  --title="Route inspection omits response template" \
  --summary="The route is valid, but ai:ask route does not report its discovered Twig template." \
  --evidence="bin/semitexa ai:ask route --path=/invoices --json → template is absent" \
  --workaround="Inspected the resource attribute directly." \
  --package=semitexa-dev \
  --json
```

`ai:report` searches for duplicates and can add another sighting instead of opening a parallel issue. Review the rendered report before publication, and keep consumer configuration, credentials, and private application code out of public evidence.

## Machine-readable by design

The `ai:*` commands expose stable JSON envelopes for automation. A typical envelope contains:

- an artifact and schema version;
- the requested result;
- confidence, omissions, or risk where relevant;
- `next_command` suggestions with reasons;
- verification or trace outcomes when the command produces them.

This contract lets a human read the same facts an agent consumes. It also gives integrations a stable surface without scraping colored terminal output.

## The local assistant is a separate entrypoint

`bin/semitexa ai` starts the optional local assistant backed by registered `#[AsAiSkill]` commands:

```bash
bin/semitexa ai --dry-run
bin/semitexa ai --yes
bin/semitexa ai:skills --json
```

The assistant translates natural-language intent into declared skills. The deterministic `ai:*` commands remain available whether or not a local language model is configured.

## Command reference

Use this page to choose the right workflow. Use the generated **AI commands reference** for every argument and option supported by the installed release:

```bash
bin/semitexa help ai:orient
bin/semitexa help ai:observe
bin/semitexa help ai:verify
bin/semitexa ai:ask capabilities --json
```

The capability manifest is the authoritative inventory for the running project because it reflects the packages and commands actually installed there.
