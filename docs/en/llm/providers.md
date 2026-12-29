---
id: llm/providers
section: llm
slug: providers
title: Providers & Backends
summary: Provider contracts, backend resolution, reserve models that answer when the first one fails, named routes that put several models to work at once, a provider connected in the OS instead of the .env, a model for each task, a provider of your own, and the environment knobs that shape them.
order: 20
locale: en
status: canonical
verified_against: 2026.09.19.1020
keywords:
  - LlmProviderInterface
  - LlmProviderResolver
  - FailoverProvider
  - LLM_FALLBACK
  - LLM_ROUTE
  - local Ollama
  - remote Ollama
  - AI providers
  - OpenAI-compatible
  - AsksLlmRoute
  - LlmConnectionSourceInterface
---
# Providers & Backends

The provider layer isolates the assistant from any one backend. `semitexa/llm` talks to an `LlmProviderInterface`; `LlmProviderResolver` decides which backend answers: local Ollama, remote Ollama, Gemini, Claude, or any service [with the chat API of OpenAI](#a-service-with-the-chat-api-of-openai). One application can use several of them at once, each feature on the models it needs, with reserve models behind them that answer when the first one cannot.

## How it works

Inject `LlmProviderResolver` and ask it for a provider:

```php
$this->llm->provider()->complete(new LlmRequest($system, $message));
```

| Call | Answers with |
|---|---|
| `provider()` | `LLM_BACKEND`, one model |
| `provider(LlmBackend::Anthropic)`, `provider('acme')` | that backend, one model; for a site with [a connection of its own](#a-provider-connected-in-the-os), that connection, whatever is named |
| `deciderProvider()` | the same on its decider model |
| `route('chat')` | the models of route `chat`, best first, each a reserve for the one before |
| `deciderRoute('chat')` | route `chat` on its decider models |

`provider()` stays one model on purpose: its callers tune it by its class (`withLimits()` on a `GeminiProvider`, tools only when it is one). Reserves come with a route.

The **decider** is the cheaper model that silently picks a tool or classifies; the provider's own model writes the reply. Its model is `LLM_DECIDER_MODEL_<BACKEND>` (`LLM_DECIDER_MODEL_ANTHROPIC=claude-haiku-5-5`), which also wins over a model a route names for that backend. The plain `LLM_DECIDER_MODEL` applies to the `LLM_BACKEND` provider only, since it names a model of that provider. Gemini, Claude and a service with OpenAI's API can switch models. An Ollama of `.env` always uses its own, so a model named for it in a route is ignored; through [a connection](#a-provider-connected-in-the-os) a remote one switches among the models that connection lists.

Every provider speaks HTTP through the framework's client (`HttpClientInterface`): a failed connection or a timeout, a 429, a 500, 502, 503, 504 or 529 (overloaded) is tried again up to the provider's retry count (`LLM_RETRIES`, `LLM_REMOTE_OLLAMA_RETRIES`, `GEMINI_RETRIES`, `ANTHROPIC_RETRIES`, `OPENAI_COMPATIBLE_RETRIES`), 0.5 s, 1 s, 1.5 s apart, a `Retry-After` honoured up to 5 s; any other 4xx, a TLS failure and any other status are not. A timeout of `0` means one hour, not none. The connect timeout (`*_CONNECT_TIMEOUT`, 5 s by default) is kept apart from the generation timeout, so an endpoint that has gone away costs seconds, not minutes.

### Several models at once, with reserves: routes

A route is a name a feature asks for; the operator decides what serves it.

```dotenv
LLM_ROUTE_CHAT=anthropic:claude-opus-5-5,gemini
LLM_DECIDER_MODEL_ANTHROPIC=claude-haiku-5-5
```

```php
$reply = $this->llm->route('chat')->complete($request);           // Opus, then Gemini
$pick  = $this->llm->deciderRoute('chat')->complete($decision);   // Haiku, then Gemini's decider
```

Each member is `<backend>` or `<backend>:<model>`; a name no installed provider has is left out, not read as `local`, and logged as `llm.route_unknown_backend` (once per worker). One model at one address is asked once, also when it is named twice or as `gemini` beside `gemini:<its default model>`. A route nobody configured is `LLM_BACKEND` with the `LLM_FALLBACK` reserves behind it:

```dotenv
LLM_BACKEND=anthropic
LLM_FALLBACK=gemini,local
```

so a feature can ask for its route before anyone sets one, and gets Claude, then Gemini, then local Ollama. Every member but the last gives up at its first failure instead of retrying, so the next one is asked at once.

A conversation turn that asks twice (the decider, then the reply) reads the route once and builds both from it, so a setting changed mid-turn cannot split the turn across two sets of models:

```php
$specs    = $this->llm->routeSpecs('chat');                  // ['anthropic', 'gemini']
$decider  = $this->llm->fromMembers($specs, decider: true);
$narrator = $this->llm->fromMembers($specs);
$tools    = $this->llm->membersSupportTools($specs);
```

To decide a route while the application runs (an administrator's setting rather than the env), bind an `LlmRouteOverrideInterface`:

```php
#[SatisfiesServiceContract(of: LlmRouteOverrideInterface::class)]
final class BrainSetting implements LlmRouteOverrideInterface
{
    public function members(string $route): ?array
    {
        return $route === 'chat' && $this->chosen() === 'claude' ? ['anthropic', 'gemini'] : null;
    }
}
```

It is asked on every `route()`, `deciderRoute()` and `routeSpecs()` call, before `LLM_ROUTE_<NAME>`; `null` leaves the route to its env, and so does an exception (logged as `llm.route_override_failed`): a setting that cannot be read does not silence the feature. Keep it cheap.

### What a failover does

- **The answer names who gave it.** `LlmResponse::$servedBy` is `<provider>:<model>` (`anthropic:claude-opus-5-5`); `name()` and `model()` of a route name its first choice. A route of one model is that provider itself, which sets no `servedBy`: log `$response->servedBy ?? $provider->name() . ':' . $provider->model()`.
- **Failures have a kind.** `LlmResponse::$failure` is an `LlmFailure`: `Unconfigured`, `Unauthorized`, `NoCredit`, `RateLimited`, `QuotaExhausted` (a daily quota), `Timeout`, `Network`, `ServerError`, `BadRequest`, `Refused` or `Malformed`. The HTTP status decides first. Only a 400 or 403 is read further, from the API's own error fields, and a 429: one whose fields name a daily quota is `QuotaExhausted`, one whose fields name a spending cap that is reached or a prepayment that is spent is `NoCredit`, and any other is `RateLimited`. Every failure moves on to the next model, a refusal too: a model that declined is not asked to decide for the others. When all fail, the last failure comes back, its `error` listing every model's reason.
- **What will repeat is set aside.** No key, a refused key, no credit, a reached spend cap or a used-up daily quota (`LlmFailure::isLasting()`) sets that model aside for `LLM_BENCH_SECONDS` (300 by default, `0` never). A model that does not answer at all (a timeout, an unreachable host) is set aside for `LLM_BENCH_TRANSIENT_SECONDS` (30 by default), so the next calls do not each wait out the same timeout; a timeout under a caller's own `withLimits()` sets nothing aside, since it was that caller's budget. Gemini's `FAILED_PRECONDITION` (billing not enabled, a region not served) counts as `Unconfigured`, and so does a remote Ollama with no `LLM_REMOTE_OLLAMA_URL`. A member that throws instead of answering counts as `Malformed`, and the next one is asked. While a worker drains, a call that got no answer (a timeout, a network failure) is returned as it is: the drain cancelled it, so nothing is set aside and no reserve is asked. A 429 per minute or a 5xx is not set aside: the next call may pass. A provider of your own that sets no `failure` is never set aside.
- **One list for every worker.** Under the server the set-aside list is shared; `LlmProviderResolver::resetBenches()` called in a request (after a key or credit is fixed) asks every model again in every worker. Called from a console command it clears only that command's process.
- **When every model is set aside, all are asked anyway**, in order.
- **A request with tools goes only to models that take tools** (Gemini, Claude, a service with OpenAI's API): a text-only model would answer with text the caller reads as a tool call. `routeSupportsTools('chat')` is true only when every model of the route takes tools; otherwise ask for JSON in text, and every reserve can answer.
- **Each failure is logged** as `llm.failover` (from, failure, error, seconds set aside); an answer after a failover as `llm.failover.served`.
- **The time adds up.** A reserve is asked only after the model before it gave up, its timeout included. For a live chat, keep the first model's timeout short.

A `FailoverProvider` can also be built by hand: `new FailoverProvider([$claude, $gemini], $health, $logger)`. Its `withLimits()` reaches every member that takes limits, with the retries given to the last member only, so the others still hand over at their first failure; its `withModel()` switches the first choice only.

### A service with the chat API of OpenAI

Many services and servers answer as OpenAI's Chat Completions API does: OpenRouter, Groq, Mistral, DeepSeek, Together, a vLLM or llama.cpp of one's own. One backend, `openai_compatible`, talks to all of them:

```dotenv
LLM_BACKEND=openai_compatible
OPENAI_COMPATIBLE_BASE_URL=https://openrouter.ai/api/v1
OPENAI_COMPATIBLE_MODEL=mistralai/mistral-small
OPENAI_COMPATIBLE_API_KEY=...
```

The address is what stands before `/chat/completions`. The key may stay empty where the service asks for none, as a vLLM or an Ollama on the same network. What is sent is what all of them take: the messages, the tools, and `max_tokens` when the caller sets a cap. OpenAI itself is not among them: its reasoning models refuse `max_tokens`.

### A provider connected in the OS

With `semitexa/os` installed, a key does not have to stand in `.env`. The server's owner opens the window **AI providers** and adds a connection: the provider (Gemini, Claude, an Ollama server or a service with the chat API of OpenAI), its address when that is not the provider's own, the key, when the provider takes one, and the models.

The models are chosen from the provider's own list, which the window asks for once the key is entered, or the address where no key is needed: mark one or several, and say which is the main one. The names can be typed too, one a line with the main one first, since not every service gives a list. Where none comes, the window says why. A key that was typed for one provider or address is not sent to another by itself: after a change of either, press **Ask for the models**.

A provider that works from `.env` has a row of its own there, "From the server's settings", with its models and whether it is used. Its key is not shown. Where the provider can be connected here, **Replace with my own** opens the form of a new connection to it.

What answers is decided at every call:

1. the site's own connection, when it has one;
2. else the platform's, the one put to use in the window;
3. else `.env`, as described above.

A site with a connection of its own is served by that alone. When its key is refused, the caller gets the refusal: nothing goes on with the platform's key by itself. The window stores connections of the platform. `LLM_ROUTE_<NAME>` and `LLM_FALLBACK` count for the platform's connection as they do for `.env`, and for no site's own.

- **Tried before it is stored.** The provider is asked about the key and each of the models, one free request a model. When it refuses, or does not answer, nothing is stored, and the connection that was there goes on working. What is left on the account this cannot tell. A service with the chat API of OpenAI is asked one short question a model instead: its free requests are answered without looking at the key.
- **The key goes in and never comes out.** It is stored encrypted with `APP_SECRET`. The window, the logs and the journal say only that it is set, when and by whom, and it is taken out of an error in which the provider quotes it. It is sent to the provider and the address it was given for and nowhere else: a connection that gets another address asks for the key again. Over plain `http` a key goes only to a loopback or private address, or to a name that no public DNS has: one without a dot, or under `.internal`, `.local`, `.lan`, `.test` or `.localhost`.
- **In use everywhere within two seconds.** No worker has to be restarted. When the stored connections cannot be read, because the database is away, no model is asked, not the one of `.env` either: it could be the wrong key. Only a table that is not there yet, before the first `orm:sync`, counts as none.
- **For the server's owner alone.** No other role opens the window, nor does an owner who works as somebody else or a machine token. The assistant can open it for the owner, as any app; no skill or MCP tool reads or changes a connection. Each change is in the owner's security activity in Settings, with the connection's name and provider. A desktop install without sign-in asks nobody: there the person at the machine is the owner.

#### A model for each task

A connection with two models or more can give a task a model of its own: a strong one for the chat, a cheap one for the texts for search engines. The window lists the tasks; one that was given nothing is served as before, by the model of `LLM_ROUTE_<NAME>` where `.env` has it (the window then says so), else by the main one. Only the models of that connection can be chosen, so each was tried before it was stored. The choice is in use within two seconds. It takes the place of the whole `LLM_ROUTE_<NAME>`, the reserves named there included; behind it stand those of `LLM_FALLBACK`, as they do behind the main model, for the chat too. An `LlmRouteOverrideInterface` of the application comes before all of it: while it names a model for the task, the window says that the choice made there is not used.

A task is a route that a class says it asks by:

```php
#[AsService]
#[AsksLlmRoute('letters', title: 'Answers to letters')]
final class LetterWriter
{
    private const SYSTEM = 'Answer the letter in two friendly sentences.';

    #[InjectAsReadonly]
    protected LlmProviderResolver $llm;

    public function answer(string $letter): string
    {
        return $this->llm->route('letters')->complete(new LlmRequest(self::SYSTEM, $letter))->content;
    }
}
```

`title` is in English; in another language the window shows the text `os.providers.task.<route>` of the site's `os` translations, where there is one. The packages of the framework ask by `chat` (the assistant's own turns, the summary of a long conversation, `os:design-skin`), `workspace` (what was said goes to the workspace graph) and, with `semitexa/cms`, `seo`. Without a connection the same names work in `.env`: `LLM_ROUTE_SEO=gemini:gemini-2.5-flash-lite`.

After [a rotation of `APP_SECRET`](../auth/encryption-and-signed-urls.md) keep the former secret in `APP_SECRET_PREVIOUS` until the check `os.model-keys` of `bin/semitexa system:doctor` passes: it warns while a key still needs that secret, and also when it could not read the connections. A key is encrypted anew at its next use, the platform's also when the window is opened. The check fails when a key does not open at all, and names the connection; that key has to be pasted again. Until then a call through that connection ends in an error, also where the service would answer without a key.

A package that keeps connections of its own binds `LlmConnectionSourceInterface`; the README of `semitexa/llm` describes it under "Stored connections".

### A provider of your own

One class adds a provider, in the project (`App\...`) or in a package (`Semitexa\...`; the framework looks for classes in these two namespaces only). The attribute gives it a name and makes it a container service. The name then works wherever `gemini` does: `LLM_BACKEND=acme`, `LLM_ROUTE_CHAT=acme:large,gemini`, `$resolver->provider('acme')`. Before you put back a release without the provider, take the name out of these settings and put another connection into use: code that does not know the name asks the next one on a route, and answers nobody through a connection of that kind.

```php
#[AsLlmProvider('acme')]
final class AcmeProvider implements LlmProviderInterface, SupportsConnectionsInterface
{
    use UsesConnection;

    #[Config(env: 'ACME_URL', default: 'https://api.acme.example/v1')]
    protected string $baseUrl;

    #[Config(env: 'ACME_MODEL', default: 'medium')]
    protected string $model;

    #[Config(env: 'ACME_API_KEY', default: '')]
    protected string $apiKey;

    #[InjectAsReadonly]
    protected HttpClientInterface $http;

    /** How a connection to it is offered: the attribute's name, a title, the address and a model to begin with. */
    public static function type(): LlmProviderType
    {
        return new LlmProviderType('acme', 'Acme AI', 'https://api.acme.example/v1', 'medium', needsKey: true);
    }

    /** Asked before a connection is stored: does the provider take the key, and does it know the model? */
    public function refusal(?string $model = null): ?LlmFailure
    {
        $url = $this->baseUrl . '/models/' . rawurlencode($model ?? $this->model);

        return ProviderHttp::probe($this->http, $url, $this->headers(), 'id')['failure'];
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['Authorization' => 'Bearer ' . $this->keyOr($this->apiKey)];
    }

    // name(), baseUrl(), model(), complete()
}
```

- **Without `SupportsConnectionsInterface`** it works from `.env` alone. With it, the window **AI providers** offers it as the others. The trait `UsesConnection` puts the address and the first model of a connection into `$baseUrl` and `$model`.
- **Send the key as `$this->keyOr($this->apiKey)`:** the connection's when there is one, so that the key of `.env` never goes to an address a connection names. `ProviderHttp` sends the request; a provider quotes keys in its errors, so return `ProviderHttp::errorWithoutKey($response, $key)` from `complete()`.
- **`refusal()` has to be free and quick:** it is also asked before a turn of the chat. A provider that can tell only by asking the model something implements `TriesModelsInterface` too; its `trial($model)` is called once for each model before a connection is stored.
- **It can offer its models.** With `ListsModelsInterface`, `models()` returns an `LlmModelList` of the models it has for the key, or the kind of failure, and the window shows them to choose from. `ProviderHttp::models()` reads such a list from JSON. Without the interface the names are typed.
- **More it can do, it says itself.** `withModel(string $model): static` lets a route and a decider name one of its models (ask the trait's `mayAsk($model)` there: through a connection only the models it lists are asked), `withoutRetries(): static` lets it hand over to a reserve at the first failure, and `SupportsToolCallingInterface` says that it takes tools.
- **A name is a lower-case letter, then lower-case letters, digits and `_`, 32 at most.** When two classes claim one name, neither is asked: a call to it fails and names them. The same goes for a class whose `type()` gives another name than the attribute. `bin/semitexa system:doctor` (`llm.providers`) says both, and also names a class that does not load, which is otherwise just not there.

### Configuration

| Key | Default | Meaning |
|---|---|---|
| `LLM_BACKEND` | `local` | `local`, `remote_ollama`, `gemini`, `anthropic`, `openai_compatible`, or [one a package adds](#a-provider-of-your-own); an unknown name is read as `local`, and said in the log and by `system:doctor` |
| `LLM_FALLBACK` | empty | reserves behind `LLM_BACKEND` on a route nobody configured, in order |
| `LLM_ROUTE_<NAME>` | `LLM_BACKEND` + reserves | the models of route `<name>`, best first |
| `LLM_DECIDER_MODEL_<BACKEND>` | the backend's model | the decider model of that backend |
| `LLM_DECIDER_MODEL` | none | the decider model of `LLM_BACKEND` |
| `LLM_BENCH_SECONDS` | `300` | how long a model that will keep failing is set aside |
| `LLM_BENCH_TRANSIENT_SECONDS` | `30` | how long a model that did not answer at all is set aside |
| `OPENAI_COMPATIBLE_BASE_URL`, `OPENAI_COMPATIBLE_MODEL` | empty | the address and the model of `openai_compatible`; without them it fails as `Unconfigured` |
| `OPENAI_COMPATIBLE_API_KEY` | empty | its key, where the service asks for one |
| `GEMINI_API_KEY`, `ANTHROPIC_API_KEY` | empty | the key of that backend, unless a connection is stored; with neither, it fails as `Unconfigured` and is set aside |

### Testing

`LlmProviderResolver::withProvider($scripted)` answers every `provider()`, `route()`, `fromMembers()` and decider call with one provider, so no test reaches a network. `ScriptedProvider` takes replies as text, or as `LlmResponse` objects to script a failure (`LlmResponse::failed('HTTP 402', LlmFailure::NoCredit)`) or a tool call, and can be given a name and model to stand in for one member of a route.

## Why this matters

This keeps the assistant runtime swappable without changing the planner or executor, and it keeps an assistant answering when one vendor is down or out of credit. The command surface does not need to care which backend actually answered: the response says so.
