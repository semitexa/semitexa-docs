---
id: data/orm-guide
section: data
slug: orm-guide
title: ORM Working Guide
summary: Declaring a resource, querying it, relations and write policies, optimistic locking, transactions, wiring a store, and the gotchas.
order: 100
locale: en
status: canonical
verified_against: 2026.09.19.1020
keywords:
  - ORM
  - optimistic locking
  - transaction
  - fail-closed tenancy
  - aggregation
  - seed data
  - Seedable
  - HasCopyWith
---

# ORM Working Guide

The practical manual for the package: how to declare resources, query,
load relations, write aggregates, and wire a store. The structural rules
live in [Module structure](../get-started/module-structure.md); this file is about
using the ORM day to day.

## Concepts in one paragraph

A **resource model** is a `final readonly` class mapped to ONE table via
attributes (`#[FromTable]`, `#[Column]`, `#[PrimaryKey]`). A **domain
model** is your business object; an `#[AsMapper]` class converts between
the two, and `MapperRegistry` routes those conversions. A
`DomainRepository` gives you reads (`findById`, `findBy`, `query()`) and
writes (`insert`/`update`/`delete`) in domain-model terms. The ORM is
deliberately **single-table**: no JOINs — relations load as separate
batched queries, and anything genuinely multi-table is a hand-written
SQL decision, not an accident.

## Declaring a resource

```php
#[FromTable(name: 'orders')]
#[TenantScoped(strategy: 'same_storage', column: 'tenantId')]
#[SoftDelete(column: 'deletedAt')]
final readonly class OrderResource
{
    use HasColumnReferences;
    use HasRelationReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'uuid')]              // string UUID PK; for AUTO_INCREMENT use strategy: 'auto' with `public int $id` + MySqlType::Int
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,

        #[Column(type: MySqlType::Varchar, length: 64)]
        public string $tenantId,

        #[Column(type: MySqlType::Varchar, length: 32)]
        public string $status,

        #[Column(type: MySqlType::Int)]
        public int $amount,

        #[Version]                                    // optimistic locking (see Writes)
        #[Column(type: MySqlType::Int)]
        public int $version = 1,

        #[Column(type: MySqlType::Datetime, nullable: true)]
        public ?DateTimeImmutable $deletedAt = null,

        #[HasMany(target: OrderItemResource::class, foreignKey: 'orderId',
                  writePolicy: RelationWritePolicy::CascadeOwned)]
        public ?RelationState $items = null,
    ) {}
}
```

`bin/semitexa orm:sync` creates/alters the table from this declaration
(FKs, indexes, two-phase destructive ops behind `--allow-destructive`).

### The rows a table starts with: `defaults()` and `Seedable`

A static `defaults()` on the resource returns the rows its table should have:
the plans on offer, the built-in roles. The `Seedable` trait adds `create()`,
which builds such a row from named arguments:

```php
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Trait\Seedable;

#[FromTable(name: 'plans')]
final readonly class PlanResource
{
    use Seedable;

    public function __construct(
        #[PrimaryKey(strategy: 'manual')]             // the code gives the key, not the database
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,

        #[Column(type: MySqlType::Varchar, length: 64)]
        public string $name,

        #[Column(type: MySqlType::Int)]
        public int $seats = 1,
    ) {}

    /** @return list<self> */
    public static function defaults(): array
    {
        return [
            self::create(id: 'free', name: 'Free'),
            self::create(id: 'team', name: 'Team', seats: 10),
        ];
    }
}
```

`bin/semitexa orm:seed` writes them, and so do `orm:fresh --seed` and
`preview:database`. `orm:sync` does not: it makes the table and leaves it
empty. The seed looks for `defaults()`, not for the trait, and `new self(...)`
works there too; `create()` names the argument that is missing or unknown.

`orm:fresh --seed` and `preview:database` drop every table first, so the
listed rows are all that is there afterwards. `orm:seed` works on the tables
as they are and puts the listed rows back as the code has them, on MySQL and
SQLite alike:

- A row is found by its primary key, so give each one a fixed key. A row whose
  key is null is skipped, with no message.
- A listed row that a person changed gets the values of the code again, in
  every column but `created_at`. One that was deleted, softly or for good,
  comes back.
- After `orm:seed`, rows that are not in the list are as they were, and so is
  a row you took out of the list.
- If another row already holds a listed row's values under an
  `#[Index(unique: true)]`, the seed stops with an error that names both, and
  writes nothing to that table.
- Only resources of the default connection are seeded.

Take it for rows that the code owns. Do not take it for rows people edit or
delete, such as settings: the next seed undoes their work. For the rows of a
test, use a [model factory](../testing/factories.md).

### A changed copy of a row: `HasCopyWith`

A readonly resource cannot be changed, only built again. The `HasCopyWith`
trait gives it `copyWith()`, which takes an array of property names and new
values and passes everything else on as it was:

```php
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Metadata\HasCopyWith;

#[FromTable(name: 'invoices')]
final readonly class InvoiceResource
{
    use HasCopyWith;

    public function __construct(
        #[PrimaryKey(strategy: 'uuid')]
        #[Column(type: MySqlType::Varchar, length: 36)]
        public string $id,

        #[Column(type: MySqlType::Varchar, length: 32)]
        public string $status,

        #[Column(type: MySqlType::Datetime)]
        public \DateTimeImmutable $updated_at,
    ) {}
}

$draft = new InvoiceResource('0190a5f2-7c1e-7000-8000-000000000001', 'draft', new \DateTimeImmutable('2026-01-01'));
$sent  = $draft->copyWith(['status' => 'sent']);

// $draft->status is still 'draft'; $sent has the same id, status 'sent' and updated_at = now
```

- It writes nothing to the database.
- A property named `updated_at` is set to the current time unless you pass it.
  No other name is, `updatedAt` included.
- Every property has to be a constructor parameter of the same name. A name the
  constructor does not know is an `Error`.

Take it in persistence code that holds a resource and needs it with a few
columns changed. Do not take it for a change that means something to the
business: that is a method of the domain model, saved with the repository's
`update()`. For one or two columns, a `new self(...)` is just as clear.

## Queries

`$repository->query()` returns a `ResourceModelQuery`. Column and
relation references are TYPED — `ColumnRef::for(Class, 'prop')` /
`RelationRef::for(Class, 'prop')` throw on unknown members, and using a
ref from another class in a query is rejected.

```php
$orders = $repo->query()
    ->where(ColumnRef::for(OrderResource::class, 'status'), Operator::Equals, 'open')
    ->whereIn(ColumnRef::for(OrderResource::class, 'tenantId'), $ids)
    ->orderBy(ColumnRef::for(OrderResource::class, 'amount'), Direction::Desc)
    ->limit(50)
    ->fetchAllAs(OrderDomain::class);           // mapper registry defaults to the repo's
```

Available:
- `where` (eq/neq/gt/gte/lt/lte/like/notlike) and `orWhere`;
- `whereIn`, `whereNotIn`;
- `whereNull`/`whereNotNull` and `orWhereNull`/`orWhereNotNull`;
- `whereBetween`, `whereLike`/`whereNotLike`;
- `whereAnyLike` (one OR-group over several columns);
- `whereRaw` (placeholder-scanned escape hatch);
- `withRelation`, `forUpdate`;
- `count()` and `exists()`;
- offset pagination (`paginate`, and `paginateAs` to map the page) and keyset cursors (through the collection feed compiler).

The tenant and soft-delete scope comes first, joined by `AND`. Your conditions follow, joined in the order you call them. When any of them is an `orWhere*`, they are wrapped in one pair of parentheses, and SQL precedence applies inside: `->where(a)->where(b)->orWhere(c)` becomes `AND (a AND b OR c)`, which reads as `(a AND b) OR c`. There is no grouping call. For `a AND (b OR c)`, put `b OR c` in a `whereAnyLike` (a LIKE over several columns) or a `whereRaw`. Each of those is wrapped in its own parentheses.

### Ordering by listed values

`orderByValues()` orders rows by where a column's value stands in a list:
the first place's rows first, rows whose value is not listed after every
place (`Direction::Desc` reverses both). A place is a value or a list of
values that share it, and an `orderBy()` after it breaks the ties: "un-worked
first, then newest" needs no raw SQL.

```php
$leads = $repo->query()
    ->orderByValues(ColumnRef::for(LeadResource::class, 'status'), ['new', ['contacted', 'called']], Direction::Asc)
    ->orderBy(ColumnRef::for(LeadResource::class, 'createdAt'), Direction::Desc)
    ->paginate($page, 25);
```

The values are bound like a `where()`'s (an enum case or a date is converted
the same way), and `count()`, `exists()`, the count of `paginate()` and the
aggregates leave the ordering out. An empty list and a `null` are refused:
`CASE … WHEN NULL` never matches, so a null would rank nothing; rows with a
NULL value come with the unlisted ones.

### Aggregations (single-table)

```php
$total   = $q->sum(ColumnRef::for(OrderResource::class, 'amount'));   // 0 on empty
$mean    = $q->avg(...);                                              // null on empty
$oldest  = $q->min(...);  $newest = $q->max(...);                     // null on empty
$byState = $q->countBy(ColumnRef::for(OrderResource::class, 'status'));
// ['open' => 12, 'done' => 30] — same WHERE/tenant/soft-delete state as fetchAll()
```

Grouped and distinct reads are on `aggregate()`, which reads the query's
WHERE, tenant and soft-delete state as it stands (never its ORDER BY, LIMIT
or OFFSET):

```php
$region  = ColumnRef::for(OrderResource::class, 'region');
$amount  = ColumnRef::for(OrderResource::class, 'amount');
$sums    = $q->aggregate()->sumBy($region, $amount);   // ['north' => 115, 'south' => 45]
$biggest = $q->aggregate()->maxBy($region, $amount);   // the driver's raw value per group
$states  = $q->aggregate()->distinctValues(ColumnRef::for(OrderResource::class, 'status'));
// ['done', 'open', null] — ascending, NULL last on every driver
```

`sumBy()` and `maxBy()` come biggest first, ties by group, as `countBy()`
does. A group whose values are all NULL sums to 0; its `maxBy()` value is
null, and it comes after the other groups on MySQL and SQLite.

As with `countBy()`, a NULL group comes back under the `''` key, so a NULL
group and an empty-string group share one array key and the second
overwrites the first. When both can occur, query them apart:
`whereNull($group)` for the one, `where($group, Operator::Equals, '')` for
the other.

### Text on MySQL and on SQLite

`orm:sync` gives a MySQL table the collation `utf8mb4_unicode_ci`: to it
`Музей` and `музей` are one word, `é` is `e`, `ґ` is `г`, and `ї` comes after
`і`. SQLite compares bytes, and its own `LIKE` ignores the case of A to Z
alone. For search and order the ORM gives SQLite the answers MySQL has.
Everything else on SQLite compares bytes, and stays so by decision: a unique
key by letters needs a collation of its own in the file, and the `sqlite3`
shell and other programs, which do not have it, could no longer write to that
table. `=`, groups and distinct values go with the keys.

| What you write | On MySQL | On SQLite |
|---|---|---|
| `whereLike()`, `whereNotLike()`, `whereAnyLike()`, for `deleteWhere()` too | by the collation | the same |
| The order of `orderBy()`, of pages by number and by cursor, of the values from `distinctValues()`, and of the groups that `countBy()`, `sumBy()` and `maxBy()` give with one and the same number | by the collation | the same; a text primary key by bytes |
| `Operator::Equals`, `whereIn()`, `<`, `>`, `whereBetween()`, `min()` and `max()` of a text | by the collation | by bytes: `музей` does not find `Музей` |
| `#[Index(unique: true)]` | refuses `код` beside `Код` | keeps both |
| Which rows make one group or one distinct value | all spellings together | each spelling apart |
| `LIKE` in raw SQL | by the collation | the case of A to Z alone; see below |
| `ORDER BY name` in raw SQL | by the collation | by bytes; see below |

- Where the case of a value must not matter, store it in lower case, as for an
  email, and put the unique index on that. This settles the case alone: `rene`
  and `rené`, `гава` and `ґава`, `a` and `a` with a space after it are still
  one key on MySQL and two on SQLite. A key that must be the same on both is
  made of a to z, digits and hyphens, as a slug is, or is a hash of the value.
- Take a `LikePattern` for what a visitor typed. In a pattern written by hand a
  backslash makes `%` and `_` literal on MySQL alone, and SQLite takes no
  pattern longer than 10,000 characters.
- In raw SQL ask the dialect what to search and sort a text column by:
  `$dialect->textLike('name', ':word')` for a condition and
  `'ORDER BY ' . $dialect->textOrder('name')`, where `$dialect` is
  `DialectResolver::for($adapter)`. On MySQL that is `LIKE` and the column
  itself, on SQLite a function of the ORM's connection.
- Nothing of this is in the SQLite file: no collation, no index on a function.
  The `sqlite3` shell and other programs open it and write to it.
- On SQLite an order by text reads every row the query matches, since an index
  holds the order of bytes. The first page of 5,000 rows took 30 ms, of 50,000
  rows 230 ms. An order by a number, a date or the primary key can use an index
  on that column, and so can `Operator::Equals`; a column without an index is
  read whole on either database.

### Tenancy is fail-closed

`#[TenantScoped]` has one strategy: the rows of every tenant share the table and are filtered on the tenant column it names (`column`, a property or column the model declares). `strategy` takes `'same_storage'` (the default) or its other name `'column'`; anything else (`'separate_db'`, `'separate_schema'`, `'connection_switch'`) is refused when the model is read, because a database or schema per tenant is the connection's job (the pool switches on `TenantResolved`), not a model's. Those values used to be accepted and ignored.

A query on a `#[TenantScoped]` resource without tenant context throws a
`LogicException`. Call `forTenant($value)`, or opt out explicitly with
`withoutTenantScope(SystemScopeToken)` — there is no silent global read.

## Relations

Relation properties are typed `?RelationState` and hydrate to an
UNLOADED state; loading is always explicit and always batched (one
`IN (...)` query per relation — no lazy N+1):

```php
$orders = $repo->findBy([...], relations: [
    RelationRef::for(OrderResource::class, 'items'),
    RelationRef::path(OrderResource::class, 'items.product'),   // nested: dot paths
]);
```

Dot paths recurse level by level and stay batched: `items.product` is
exactly two queries regardless of row counts. Every segment is validated
at construction.

### Write policies

Each relation declares who owns the rows on write:

| Policy | Meaning on insert/update/delete |
|---|---|
| `CascadeOwned` | Children are part of the aggregate: written/replaced/deleted with the root |
| `SyncPivotOnly` | Only the pivot table is synced (delete + chunked batch insert); related rows untouched |
| `ReferenceOnly` | Never written; the FK column must already agree with the referenced object (validated) |

**An owned relation must be able to say "not loaded".** `CascadeOwned` and `SyncPivotOnly`
relations are written from the property, so the property's type must admit `RelationState`:

```php
#[ManyToMany(target: TagResource::class, pivotTable: 'article_tags', foreignKey: 'article_id', relatedKey: 'tag_id', writePolicy: RelationWritePolicy::SyncPivotOnly)]
public array|RelationState $tags = [],
```

A model read without the relation then carries it as `RelationState::notLoaded()`, and saving it
leaves the children or pivot rows alone. A plain list (or a loaded `RelationState`) replaces them,
and `[]` clears them. A plain `array $tags = []` is refused when the model's metadata is built:
"not loaded" read as "none", and saving the model deleted every row. A mapper whose domain object
does not carry the relation passes `RelationState::notLoaded()`.

## Writes

`DomainRepository::insert/update/delete` run through the
`AggregateWriteEngine`, and every call is **atomic**: root row +
cascade-owned children + pivot sync commit or roll back together
(`TransactionManager::run`; a caller already inside a transaction nests
as a savepoint). The `ResourceChangedEvent` auto-publish signal fires
strictly AFTER commit.

`$settings->upsert($setting, SettingResource::column('name'))` inserts the
model, or updates the row that already holds its key, and returns the stored
row. The key must be a declared `#[Index(unique: true)]`; on a tenant-scoped
repository the tenant column joins it. It throws a `LogicException` for:
- a model with owned relations, `#[Replicated]` or `#[SoftDelete]`;
- a key through the primary key;
- a primary key the caller assigns;
- a null key value;
- an engine with no transaction.

### Deleting by criteria

`deleteWhere()` removes every row a query selects, in one statement, and
returns how many went. The closure shapes the repository's own `query()`,
so its tenant scope applies (fail-closed, as for reads):

```php
$deleted = $sessions->forTenant($tenantId)->deleteWhere(fn (ResourceModelQuery $q) => $q
    ->where(SessionResource::column('expiresAt'), Operator::LessThan, $now)
    ->limit(500));
```

- The rows are the ones the query would read. A `#[SoftDelete]` model is
  soft-deleted (the timestamp is set and a `#[Version]` is bumped), and
  `onlySoftDeleted()->deleteWhere(...)` purges rows that are already deleted.
- `limit()` deletes in batches. Which matching rows go first is the
  database's choice. Each row is checked again as it is written, so a batch
  whose rows changed under it comes back short, even empty while other rows
  still match. Repeat until a call returns 0 and `query()->exists()` with the
  same criteria answers false.
- One `ResourceChangedEvent` is sent when rows went, after commit.
- These are refused with a `LogicException` that names the alternative
  (fetch the rows and `delete()` each):
  - a query with no condition of its own;
  - `orderBy()`, `offset()`, `withRelation()` or `forUpdate()`;
  - `includeSoftDeleted()`;
  - `onlySoftDeleted()` on a model without soft delete;
  - a model with a `CascadeOwned` or `SyncPivotOnly` relation;
  - a `#[Replicated]` model.
- On MySQL, a `whereRaw()` subquery on the same table fails (error 1093).

### Optimistic locking

Declare one int column as `#[Version]`. Updates then guard on the
version the aggregate was read with and bump it in the same statement:

```php
try {
    $order = $repo->update($order);        // WHERE id = ? AND version = ?
} catch (StaleAggregateException) {
    // someone committed first — re-read, reapply, retry
}
```

`update()` returns the aggregate with the BUMPED version — reassign it if
you keep working with the object, otherwise the next update of the stale
in-memory copy will (correctly) throw. Without `#[Version]` updates behave
as before (last write wins).

## Transactions

```php
$orm->getTransactionManager()->run(function (DatabaseAdapterInterface $tx) {
    // statements here MUST use $tx — it is bound to the transaction's
    // connection; the pooled adapter would bypass the BEGIN.
});
```

Nesting creates savepoints. All transaction state is per-coroutine
(`CoroutineLocal`) — safe under Swoole concurrency.

Raw SQL in a store that may run inside someone else's `run()` belongs on
`$orm->getQueryAdapter()`: it joins the transaction open in this coroutine
and is the pooled adapter otherwise. Under Swoole's pool, `$orm->getAdapter()`
takes a connection of its own and autocommits even inside a transaction —
nothing it writes is rolled back, and every coroutine that holds a
transaction and calls it takes a second connection from the pool. In a CLI
process (one shared connection) and on SQLite it joins the transaction
instead, so it is not a way to commit on your own: a lock or lease that
other workers must see at once needs to run outside any transaction. Use
`getAdapter()` for dialect checks (`instanceof MysqlAdapter`):
`getQueryAdapter()` is a decorator.

The engine's `ResourceChangedEvent` auto-publish is commit-gated: a
repository write that nests inside your `run()` buffers its signal on the
TransactionManager and it flushes after YOUR commit (and is dropped on
rollback, including a rolled-back savepoint's). If you call `bufferEvent()`
yourself, wire a dispatcher with `setEventDispatcher()` first — flushing
with no dispatcher discards silently.

The other way round, for something already done outside the database that a
rollback should take back (a file stored for a row about to be written),
`afterRollback(fn () => $storage->delete($path))` runs the work if the
transaction rolls back, or the savepoint it was asked for in, and drops it on
commit; with no transaction open it does nothing. It runs once the connection
is back in the pool. A failure in it is logged and the rollback's own exception
still reaches you. A failure of the commit itself does not run it: the commit
may have gone through, so what it would undo is kept, and a warning says so.
`semitexa/media` uses it for the original of an upload whose asset row was
rolled back.

For an effect a rollback cannot undo — a mail sent, a message published, a
call to another service — hold it back until the commit:

```php
$orm->getTransactionManager()->afterCommit(fn () => $this->notifyWarehouse($orderId));
```

Outside a transaction it runs at once. Inside, it runs once the outermost
transaction commits, after the connection is back in the pool; a rollback
(or the rolled-back savepoint it was asked for in) drops it, so a
`runWithRetry()` replay does not do it twice. A failure after the commit is
logged and does not undo the committed write; outside a transaction the
work's exception reaches you as from any call. It needs no event dispatcher. Inside a
test transaction it never runs. A coroutine started inside the transaction
(`go()`) has no transaction of its own: what it asks for runs at once, even if
the transaction then rolls back.

## Wiring a store

Use the `OrmBackedStore` trait instead of hand-rolling the ritual:

```php
#[AsService]
final class OrderStore
{
    use OrmBackedStore;

    // The injected property MUST live on the class (framework rule:
    // #[InjectAs*] is forbidden inside traits).
    #[InjectAsReadonly]
    protected OrmManager $orm;

    public function open(string $tenantId): array
    {
        return $this->domainRepository(OrderResource::class, OrderDomain::class)
            ->forTenant($tenantId)
            ->query()
            ->where(ColumnRef::for(OrderResource::class, 'status'), Operator::Equals, 'open')
            ->fetchAllAs(OrderDomain::class);
    }
}
```

`findByIdOrFail()` throws the framework `NotFoundException` (HTTP 404).

## Gotchas worth knowing

- **Never memoize what OrmManager hands out across requests** — pools
  self-heal and getters re-check; capture lazily (see the write engine's
  closure-injected dispatcher/transaction manager for the pattern).
- **CLI writes and auto-publish**: the engine resolves its event
  dispatcher per dispatch, so long-running workers keep publishing after
  late bootstrap. Don't "optimize" that closure away.
- `whereRaw` placeholders are scanned quote-aware; still, prefer typed
  refs — raw SQL bypasses column validation, not tenancy (the tenant
  gate applies regardless).
- `orm:sync` never drops without `--allow-destructive`, and drops are
  two-phase (deprecation comment first). On SQLite it drops no column,
  table or foreign key at all: what the code no longer has stays in the
  database and is named on every run ([Schema Sync](schema-sync.md)).
- **A column that had to be given may be empty once `orm:sync` finds it
  gone from the class.** The rows added since have no value there, and
  the version before, whose class demands one, fails when it reads them.
  Let the property be null one release before you remove it, or give
  those rows a value before you go back.
- `findAll()` and `findBy()` called without a limit return at most 1000
  rows (`DomainRepository::DEFAULT_LIMIT`). When that bound may have cut
  the result, they only log a warning; the caller gets no signal. Pass
  `limit:` for a page, or `null` to read every row, as an export does.
