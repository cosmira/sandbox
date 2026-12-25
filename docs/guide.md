# Sandbox guide

[Back to README](../README.md)

## Why

Admin panels often have a dangerous configuration page:

- pricing rules
- category trees
- feature flags
- routing tables
- terms, limits, dictionaries, and other shared reference data

If two people edit it at once, the last write wins. If a half-finished change
is saved directly to active tables, every user sees it immediately. If the
editor closes the tab, nobody knows whether the draft should be applied or
thrown away.

Sandbox gives that screen a clear lifecycle.

```text
free -> reset sandbox -> locked by Alice -> sandbox writes -> commit / rollback / save
```

Opening a free sandbox resets sandbox tables from active tables before the
user starts editing. Reopening a saved draft does not reset the sandbox; the
draft stays intact and simply becomes locked again for editing.

Finishing the session is explicit:

- `commit()` copies sandbox data into active tables and releases the lock
- `rollback()` copies active data back into sandbox tables and releases the lock
- `save()` keeps the draft and marks the sandbox as saved

## Installation

```bash
composer require cosmira/sandbox
```

For a new standalone installation, publish and run the package migrations:

```bash
php artisan vendor:publish --tag=sandbox-migrations
php artisan migrate
```

Do not publish these migrations over an existing shared legacy status schema.
For an existing status table without a primary key, set
`sandbox.status_primary_key` to `null`. The default Eloquent backend then updates
the single provisioned row under a transaction lock, retaining model casts and
events. Missing or multiple rows fail before draft initialization; the package
does not repair or seed an existing shared table. Provision that row during the
host application's installation. Keyless model updates require a transaction;
`status()`, `fresh()` and `refresh()` also reject an invalid singleton.
The default remains the package's keyed status schema (`id`).

On Oracle, unqualified tables use the session's `CURRENT_SCHEMA` for column
metadata. A qualified name such as `inventory.categories` uses its explicit
owner. The connection login does not need to own the configuration tables.

Each sandboxed model needs an active table and a sandbox table. By default the
sandbox table is the active table name plus `_sb`.

```text
categories    -> categories_sb
products      -> products_sb
feature_flags -> feature_flags_sb
```

## Quick Start

Add `HasSandbox` to your configuration models.

```php
use Cosmira\Sandbox\HasSandbox;
use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    use HasSandbox;

    protected $table = 'categories';
}
```

Register those models once, usually in an application service provider.

```php
use App\Models\Category;
use App\Models\Product;
use Cosmira\Sandbox\Facades\Sandbox;

Sandbox::models(
    Category::class,
    Product::class,
);
```

Apply `sandbox` only to configuration editor routes. Never add it globally or
to the entire `web` or `api` group. Use your application's permission to control
access to the editor. This example assumes a `manage-configuration` gate.

```php
use App\Http\Controllers\DeleteCategoryController;
use App\Http\Controllers\ListCategoryController;
use App\Http\Controllers\StoreCategoryController;
use App\Http\Controllers\UpdateCategoryController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'can:manage-configuration', 'sandbox'])->group(function (): void {
    Route::get('/categories', ListCategoryController::class);
    Route::post('/categories', StoreCategoryController::class);
    Route::put('/categories/{category}', UpdateCategoryController::class);
    Route::delete('/categories/{category}', DeleteCategoryController::class);
});
```

Keep your controllers ordinary. They still use Eloquent.

```php
Category::query()->create($request->validated());
```

When a `POST`, `PUT`, `PATCH`, or `DELETE` request hits the middleware:

- if the sandbox is free, it is reset from active data and opened
- if the draft is saved, an authenticated user can reopen it without resetting data
- if the same user owns the sandbox, registered models switch to sandbox tables
- if another user owns the sandbox, the request receives `403`
- if there is no authenticated user, the request receives `403`

Finish the session explicitly.

```php
use Cosmira\Sandbox\Facades\Sandbox;

Sandbox::me()->commit(note: 'Publish category changes');

// or
Sandbox::me()->rollback(note: 'Discard draft');

// or
Sandbox::me()->save(note: 'Continue tomorrow');
```

## Updating A Relation Across Both Copies

Use `syncAcrossCopies()` for direct relationship changes that must reach both active
and draft data without opening a draft or changing its owner:

```php
$affected = $person->statuses()->syncAcrossCopies([
    $statusId => ['note' => 'Review', 'change_date' => now()],
]);
```

The method accepts an ID list or an ID-to-pivot-attributes map, like Eloquent's
`sync()`. A closure may instead build that payload after both parent copies have
been locked; it is evaluated exactly once inside the transaction:

```php
$affected = $person->statuses()->syncAcrossCopies(
    fn () => [$statusId => ['change_date' => now()]],
);
```

Both models must use `HasSandbox`, the pivot must be registered with
`Sandbox::tables()`, and both models and the pivot must use the same connection.

The removal set comes from the relation's currently selected copy. The same
removals and requested assignments are then applied to both copies. Assignments
that exist only in the other copy are preserved unless explicitly removed by
that delta. An empty payload therefore clears the selected relation, not every
assignment in both copies. Related records missing from a copy are skipped;
missing parents are never created. Identity comparisons use raw database keys,
so related-model casts and accessors cannot alter them. Eloquent global scopes
still apply to the source relation and to related-record existence checks.

The operation uses a transaction, locks parents in active-then-draft order, and
locks requested related records before writing. Failure rolls back both copies;
an enclosing host transaction can still roll back the operation. Sandbox state,
ownership and the current table selection are unchanged. This is an explicit
cross-copy write capability: the host must authorize it separately from ordinary
draft editing and coordinate it with lifecycle operations when necessary.

The result is a list of affected parent models, pinned to their own physical
tables. A copy is affected when it has valid requested assignments or receives a
nonempty removal delta, even if the SQL values do not change. A missing parent
may be returned with `exists === false` when removals apply. The method does not
touch parents or related models; timestamps, projections and audit belong to the
host application and can be handled using this result within its transaction.

Ordinary uniform pivot payloads use a batch upsert only when schema metadata
confirms that the relation-key pair is the primary and sole unique identity.
Other schemas (including auto-ID pivots without a unique pair) use Laravel's
individual attachment/update methods. This also preserves additional uniqueness
constraints rather than letting an upsert target another assignment. Custom
Pivot classes retain Laravel casts and events; heterogeneous payloads and ID-only
lists also use individual writes. Automatic pivot timestamps are
supported and existing creation dates are preserved.

Relation metadata (including custom Pivot classes, timestamp columns and runtime
`using()`/`withTimestamps()` configuration) is retained for both copies. Relations
with additional predicates or altered query shape (including `wherePivot*`,
`withPivotValue`, related-query `where`, `select`, `limit`, joins or grouping)
are rejected before writes. Ordering alone is allowed. A batch upsert must
not overwrite assignments outside a filter or silently discard its constraints.
Pivot attributes cannot override either identity column. Only integer/string IDs
and array attribute maps are supported; collection/model inputs are not accepted
by this method.

## The Configuration Workflow

The package is designed around a single global configuration lock.

1. A user opens the configuration editor.
2. The first unsafe request through `sandbox` opens the sandbox if it is free.
3. Opening from `Free` resets sandbox tables from active tables.
4. Opening from `Saved` keeps the existing draft and locks it again.
5. The status row stores the owner.
6. Registered models switch to sandbox tables during the request.
7. The owner reads and writes the draft through normal Eloquent code.
8. Other users can see that configuration is locked by the owner.
9. Other users cannot send mutating requests to the configuration routes.
10. The owner explicitly commits, rolls back, or saves the draft.

Safe requests use draft tables only for the owner of a Locked draft or for an
authenticated reader of a Saved draft. Guests always read active tables.

Middleware restores the previous table context through `finally`, including
exceptions and nested contexts. Sequential requests in one process are covered;
concurrent coroutine runtimes are not supported. A hydrated model retains its
original physical table even after the context ends. New queries use the current
context, so do not carry hydrated draft models across authorization boundaries.

With the default Eloquent backend, an edit includes the lock, opening and writes
in one database transaction.
Exceptions and HTTP responses with status >= 400 roll back that transaction.
Completed lifecycle events run after commit. A failed listener cannot undo an
already committed transition; the host must handle notifications and retries
without claiming that committed data was rolled back.

## When The Configuration Is Locked

The sandbox lock is global. Once a user owns it, every request that passes
through the `sandbox` middleware makes a simple decision:

```mermaid
flowchart TD
    Request["Request through sandbox middleware"]
    Method{"Safe request?"}
    Active{"Locked owner or authenticated Saved reader?"}
    Auth{"Authenticated user?"}
    Status{"Sandbox status"}
    Open["Open sandbox for current user"]
    Reopen["Reopen saved draft"]
    DraftRead["Read through sandbox tables"]
    ActiveRead["Read through active tables"]
    DraftWrite["Write through sandbox tables"]
    Reject["403 before controller"]

    Request --> Method
    Method -- "GET / HEAD" --> Active
    Active -- yes --> DraftRead
    Active -- no --> ActiveRead
    Method -- "POST / PUT / PATCH / DELETE" --> Auth
    Auth -- no --> Reject
    Auth -- yes --> Status
    Status -- free --> Open --> DraftWrite
    Status -- "saved draft" --> Reopen --> DraftWrite
    Status -- "owned by current user" --> DraftWrite
    Status -- "owned by another user" --> Reject
```

| Request | Owner | What happens |
| --- | --- | --- |
| `GET` / `HEAD` | Locked owner | Read draft |
| `GET` / `HEAD` | Other user or guest during Locked | Read active |
| `GET` / `HEAD` | Authenticated user during Saved | Read draft |
| `GET` / `HEAD` | Guest, or anyone during Free | Read active |
| `POST` / `PUT` / `PATCH` / `DELETE` | Sandbox owner | Allowed; writes go to sandbox tables |
| `POST` / `PUT` / `PATCH` / `DELETE` | Authenticated user during Saved | Draft is reopened for sandbox writes |
| `POST` / `PUT` / `PATCH` / `DELETE` | Another user | The request is rejected with `403` |
| `POST` / `PUT` / `PATCH` / `DELETE` | Guest | The request is rejected with `403` |

That means a locked configuration has two separate concerns:

- reads can show the current draft state for routes protected by `sandbox`
- writes are only accepted from the user that owns the lock

If another user opens a configuration screen while Alice owns the sandbox, the
application should show that Alice is editing. The package stores Alice's user
identifier on the status row. Your application can resolve that identifier to
a display name.

```php
use Cosmira\Sandbox\Facades\Sandbox;

$status = Sandbox::me()->status();

if ($status?->isLocked() && ! $status->isLockedBy(auth()->id())) {
    // Show a read-only screen: "Alice is editing configuration."
}
```

Reads are intentionally not rejected. Configuration screens often need to show
the draft, the lock owner, and disabled controls. If a route must always read
from active tables even while a sandbox is active, use the model helper:

```php
Category::withoutSandbox(function (): void {
    $activeCategories = Category::query()->orderBy('name')->get();
});
```

Writes are different. A non-owner cannot mutate the configuration while the
sandbox is locked.

```php
// Alice owns the sandbox.
// Bob submits POST /categories through the sandbox middleware.
// The middleware returns 403 before the controller writes anything.
```

The lock is released only by an explicit lifecycle decision:

```php
Sandbox::for($ownerId)->commit();   // publish draft and unlock
Sandbox::for($ownerId)->rollback(); // discard draft and unlock
```

`save()` pauses editing. The draft stays in sandbox tables and can be reopened
later by an authenticated user allowed to edit by the host application.

```php
Sandbox::for($ownerId)->save(); // keep the draft for later
```

For operational recovery, an administrator can force ownership:

```php
Sandbox::for($adminId)->takeOver(note: 'Taking over abandoned draft');
```

Authorize `takeOver()` in the host application before calling it.
It preserves the existing draft and changes its owner.

## Lifecycle API

The facade returns a user-scoped builder.

```php
use Cosmira\Sandbox\Facades\Sandbox;

Sandbox::for($userId)->open(note: 'Editing configuration');
Sandbox::for($userId)->commit(note: 'Apply configuration');
```

For the authenticated user:

```php
Sandbox::me()->open();
Sandbox::me()->rollback();
```

Builder methods:

| Method | Description |
| --- | --- |
| `open(note: null)` | Refreshes and locks a free sandbox, or reopens a saved draft |
| `commit(note: null)` | Applies sandbox data to active tables |
| `rollback(note: null)` | Resets sandbox data from active tables |
| `save(note: null)` | Keeps the draft and releases the editing lock |
| `reset($modelOrClass)` | Refreshes one model or record from active data |
| `takeOver(note: null)` | Takes ownership without discarding draft changes |
| `status()` | Returns the current status row |

`takeOver()` lets an operator take ownership from another user. Use it for
admin recovery flows, not for regular editing. The application must authorize
this operation before calling it. `commit`, `rollback`, `save` and `reset`
require a Locked draft owned by the caller. Open a Saved draft first. Rolling
back someone else's Locked draft requires an explicitly authorized takeover.
Opening an already Locked draft as its owner is a no-op, without another event.

Callback API (facade or injected `Sandbox`):

```php

Sandbox::read($userId, fn (bool $draft) => Product::query()->get());
Sandbox::read(null, fn (bool $draft) => Product::query()->get()); // guest: active
Sandbox::edit($userId, fn () => Product::query()->create($attributes));
Sandbox::reset($userId, Product::class);
```

Bind `Cosmira\Sandbox\Contracts\SandboxBackend` to customize the complete
lifecycle, including `reset`. Facade and builder operations delegate to that
backend. The application owns permissions, native procedure selection,
notifications and external updater execution. A backend must use the selected
connection. Its `edit($userId, $callback)` method owns opening the draft and
executing the callback once. The package scopes draft tables to that callback
and restores the previous table scope when it returns or throws.

The default Eloquent backend opens and edits in one transaction, rolling back
both if the callback fails. It rejects registered models on a different
connection. Custom backends own their transaction policy and must document
any weaker guarantees required by native operations that commit internally.
Put custom opening logic in the backend: `Sandbox::edit()` does not call
`Sandbox::open()` overrides.

## Model Registration

`Sandbox::models()` is the canonical place to register configuration models.
Register models in the order they should be synchronized. Reference tables
usually come before dependent tables.

```php
use App\Models\Category;
use App\Models\Product;
use App\Models\Term;
use Cosmira\Sandbox\Facades\Sandbox;

Sandbox::models(
    Category::class,
    Product::class,
    Term::class,
);
```

That one list powers the full workflow:

- middleware switches registered models to sandbox tables
- `commit()` calls `applySandbox()` for registered models
- `rollback()` calls `resetSandbox()` for registered models
- `commit()` and `rollback()` restore switched models to active tables
- `save()` keeps the draft saved in sandbox tables

For rare request-specific cases, listen to `SandboxResolvingModels` and add
extra models dynamically.

```php
use App\Models\TemporaryFlag;
use Cosmira\Sandbox\Events\SandboxResolvingModels;
use Illuminate\Support\Facades\Event;

Event::listen(SandboxResolvingModels::class, function (SandboxResolvingModels $event): void {
    $event->models(TemporaryFlag::class);
});
```

Do not register the same static model list in events. Use `Sandbox::models()`
for that.

### Defer Registration on Public Routes

If only a few routes use the editor, you can defer the whole registration
block in your service provider. Laravel runs it when the application first
resolves the registry, including when a relation needs a pivot table.

```php
use App\Models\Group;
use App\Models\Person;
use Cosmira\Sandbox\SandboxTable;
use Cosmira\Sandbox\Support\SandboxModelRegistry;
use Illuminate\Support\Facades\DB;

public function boot(): void
{
    $this->callAfterResolving(SandboxModelRegistry::class, static function (SandboxModelRegistry $registry) {
        $registry->register(Person::class, Group::class);
        $registry->registerTables(
            DB::connection('mysql'),
            new SandboxTable('person_group', ['person_id', 'group_id']),
        );
    });
}
```

Use the same named connection as the sandbox backend. Omit
`registerTables()` if you only register models. This replaces the eager
registration block. An ordinary model query can now run without loading
the other registered classes. Registration errors surface when the
registry is resolved.

### Pivot Tables Without Model Classes

Use `Sandbox::tables()` for a configuration table that has no model behavior
of its own. Supply its active name and the complete, non-null primary key:

```php
use Cosmira\Sandbox\SandboxTable;

Sandbox::models(Person::class, Group::class);
Sandbox::tables(
    new SandboxTable(
        'person_group',
        ['person_id', 'group_id'],
    ),
);
```

The draft table defaults to the active name plus `_sb`. Pass `sandboxTable:`
for a custom draft name. Both tables must already exist. The
package copies all columns through its existing table synchronizer; no
`change_date` column is required. Registrations use the sandbox backend's
connection. Conflicting standalone definitions fail at registration.
Repeating an identical definition is harmless.

Registering models and tables during application boot creates no instances
of the registered models. Sandbox checks for overlapping model and table
names on first use, before running a read callback, resolving a registered
pivot or synchronizing data. Adding models or tables schedules another
check. Models added inside an edit still need an immediate connection check.

Keep standard Eloquent relationship definitions on models using `HasSandbox`:

```php
public function groups(): BelongsToMany
{
    return $this->belongsToMany(Group::class, 'person_group', 'person_id', 'group_id');
}
```

`belongsToMany` resolves a registered pivot table before constructing joins
and constraints. Reading, eager loading, existence queries, `attach()`,
`updateExistingPivot()`, `sync()` and `detach()` use the parent's selected
layer. A hydrated draft parent retains draft relationships after context
exit; a hydrated active parent remains active inside a draft context. A
related model using `HasSandbox` follows the same layer. Custom Pivot classes
remain supported when they supply real behavior such as casts or events.
Unregistered pivot tables are left unchanged.

Registered tables participate in open, commit and rollback alongside models,
in the order of registration across `models()` and `tables()` calls. This
does not solve cyclic foreign-key dependencies. `save()` preserves the draft.
Table registrations do not appear in the model registry's `all()` result.

For a self-referencing tree with a single primary key, pass
`parentColumn: 'parent_id'` to `SandboxTable`. The synchronizer inserts parents before their
children and before reparenting existing rows, including across insert chunks.
Unresolved parents or cycles among missing rows reject the copy and roll back
the transaction. This option does not resolve cycles between different tables.

Applications sharing a draft with another writer can describe the rows and
columns they own without implementing a copying algorithm:

```php
new SandboxTable(
    'contacts',
    ['id'],
    reset: new SandboxCopyRules(
        updateColumns: ['label', 'note'],
        inserts: fn (Builder $query) => $query->where('source', 'local'),
        deletes: fn (Builder $query) => $query->where('source', 'local'),
    ),
);
```

Import `Cosmira\Sandbox\SandboxCopyRules` and `Illuminate\Database\Query\Builder`.
Insert/delete filters receive queries over the respective unaliased table.
The optional `updates` filter receives a joined query with `source` and `target`
aliases. `updateColumns: null` copies all columns; `[]` preserves matched rows.
Inserted rows still copy all columns. These rules apply to reset only; apply
continues to copy the complete draft. Filters are trusted application query
configuration and must not replace the table, selected columns or key predicates.

An application integrating a shared configuration outside its model registry
may extend `EloquentSandboxBackend` and override `protected initializeDraft(): void`.
That method replaces default initialization only when opening a Free draft,
inside the locked transaction. The application can iterate its ordered
`SandboxTable` definitions and call `resetSandbox($this->connection())`.
Opening, owner checks, Saved continuation, status persistence and success events
remain in the package. Acquire any host-specific locks before calling `parent::open()`
and preserve the host's established lock order. Initializers must not commit or
perform DDL. Completion behavior is a separate host integration decision.

Registered pivot switching covers `belongsToMany`, not polymorphic many-to-many
relationships. Raw `DB::table()` calls and literal
table-qualified column names are not rewritten. Individual `reset()` still
accepts models; registered tables are reset by the complete sandbox lifecycle.

### Views Without Row Copying

Register a view pair when a relationship needs a derived pivot. Both views must
already exist and reflect their corresponding active or draft source tables:

```php
Sandbox::tables(SandboxTable::view('group_paths'));
Sandbox::tables(SandboxTable::view('group_links', sandboxTable: 'draft_group_links'));
```

Views use the same query selection as registered tables. They are excluded from
open, commit and rollback copying. Calling `resetSandbox()` or `applySandbox()`
on a view definition throws before synchronization. `syncAcrossCopies()` also
rejects a registered view pivot before reading or writing assignments.

A view with its own model uses `HasSandbox` and disables synchronization:

```php
class GroupPath extends Model
{
    use HasSandbox;

    protected $table = 'group_paths';

    public static function supportsSandboxSync(): bool
    {
        return false;
    }
}

Sandbox::models(GroupPath::class);
```

Register each pair either through its model or through `SandboxTable::view()`.
The model participates in query selection, but the lifecycle never copies its
rows. Direct model reset, apply and single-record reset are rejected as well.
These settings control package synchronization. They do not make an Eloquent
model or an updatable database view immutable. Database permissions and the
application's write API still govern ordinary writes.

Standard relations such as `hasMany` and `belongsTo` inherit the parent instance's
active or draft selection when the related model uses `HasSandbox`. This also
applies to eager loading, existence queries and relation counts. Explicit
`active()` and `sandbox()` scopes take precedence over the global selection;
hydrated parents retain that choice after the surrounding context changes.
Relations to ordinary models keep their normal tables and explicit connections.

## Working With Models

`HasSandbox` gives a model a table pair.

```mermaid
flowchart TD
    Model["Product model"]
    Normal["Default Eloquent query"]
    Middleware["sandbox middleware or withSandbox()"]
    Escape["withoutSandbox()"]
    ActiveTable[("products")]
    SandboxTable[("products_sb")]

    Model --> Normal --> ActiveTable
    Model --> Middleware --> SandboxTable
    Middleware --> Escape --> ActiveTable
```

```php
use Cosmira\Sandbox\HasSandbox;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    use HasSandbox;

    protected $table = 'products';
    protected $primaryKey = 'product_id';
}
```

Model options are method overrides; there are no mutable static configuration properties:

| Override method | Default | Description |
| --- | --- | --- |
| `getSandboxTablePostfix()` | `'_sb'` | Sandbox table suffix |
| `getSandboxPrimaryKey()` | model key | Single or composite sync key |
| `getSandboxTrackChangeColumn()` | `'change_date'` when `$timestamps` is enabled; otherwise none | Optional column validated during copying; not an equality shortcut |

Models with `public $timestamps = false` do not need a tracking-column override.
Synchronization still copies changed values. Custom column names and explicit `null`
remain supported, and `withoutTimestamps()` does not change the model's sync configuration.
To require `change_date` on a model with timestamps disabled, override
`getSandboxTrackChangeColumn()` to return it explicitly.

Use scopes for explicit one-off reads:

```php
Product::sandbox()->where('enabled', true)->get();
Product::active()->get();
```

Switch the model for a block of normal Eloquent work:

```php
Product::useSandbox();

Product::query()->update(['enabled' => true]);

Product::useActive();
```

If sandbox mode is active but a small block must hit active tables directly,
use `withoutSandbox()`.

```php
Product::withoutSandbox(function (): void {
    Product::query()->whereKey($id)->update([
        'value' => 'written-to-active',
    ]);
});
```

For the opposite case, use `withSandbox()`. Both helpers restore the previous
table state even when the callback throws.

## Synchronization

Synchronization is an exact snapshot copy by the configured key, including
composite keys. Matched rows are updated in place, preserving dependent rows;
missing rows are inserted and target-only rows are deleted. Equal timestamps
never suppress changed values. Currently even equal matched rows are updated.
Constraints remain active, and failure rolls back the copy.

Register models in dependency order and test your schema's foreign-key deletion
rules. Low-level `resetSandbox`, `applySandbox`, registry and synchronizer calls
are trusted infrastructure, not authorization APIs. Public application actions
must go through the backend lifecycle.

The lifecycle methods do this for registered models:

```mermaid
flowchart TD
    ActiveTable[("active tables")]
    SandboxTable[("sandbox tables")]
    OpenFree["open() from Free"]
    OpenSaved["open() from Saved"]
    OwnerWrites["Owner writes through Eloquent"]
    Commit["commit(): publish and unlock"]
    Rollback["rollback(): discard and unlock"]
    Save["save(): pause draft"]

    ActiveTable -- "reset sandbox" --> OpenFree --> SandboxTable
    SandboxTable -. "no reset" .-> OpenSaved
    OwnerWrites --> SandboxTable
    SandboxTable -- "sandbox to active" --> Commit --> ActiveTable
    ActiveTable -- "active to sandbox" --> Rollback --> SandboxTable
    SandboxTable -. "no synchronization" .-> Save
```

| Operation | Synchronization |
| --- | --- |
| `open()` from `Free` | active -> sandbox |
| `open()` from `Saved` | no synchronization |
| `commit()` | sandbox -> active |
| `rollback()` | active -> sandbox |
| `save()` | no synchronization |

To reset a single sandbox row from active data, pass a model instance.

```php
$product = Product::active()->findOrFail($id);

Sandbox::me()->reset($product);
```

## Status And UI

The package stores one global `SandboxStatus` row.

```php
$status = Sandbox::me()->status();

$status?->isFree();
$status?->isLocked();
$status?->isSaved();
$status?->isForUser($userId);
$status?->isLockedBy($userId);
$status?->toStatusArray();
```

The `status` column is cast to `Cosmira\Sandbox\Enums\SandboxStatus`:

- `SandboxStatus::Free`
- `SandboxStatus::Locked`
- `SandboxStatus::Saved`

A good UI usually has three states:

| State | UI |
| --- | --- |
| Free | Show an edit button |
| Locked by current user | Show apply, rollback, and save draft actions |
| Locked by another user | Disable mutating controls and show the owner |

Sandbox stores the owner identifier, not a user model. Resolve the display name
from your application.

## Events

Lifecycle events are extension points for audit logs, queues, notifications,
and external integrations.

| Event | Data |
| --- | --- |
| `SandboxInitialized` | lifecycle `connection`; synchronous preparation of a newly copied draft |
| `SandboxOpened` | `userId`, `force`, `note`; notification after commit |
| `SandboxResetting` | dispatched before sandbox data should be reset |
| `SandboxCommitting` | dispatched before sandbox data is applied |
| `SandboxCommitted` | `userId`, `committedAt`, `note` |
| `SandboxRollingBack` | dispatched before sandbox data is rolled back |
| `SandboxRolledBack` | `userId`, `rolledBackAt`, `note` |
| `SandboxSaved` | `userId`, `savedAt`, `note` |
| `SandboxResolvingModels` | request-time model switching |

`SandboxInitialized` runs after `initializeDraft()` returns, inside the opening
transaction and before the callback passed to `edit()`. It also runs when a host
backend overrides initialization. Use synchronous listeners to prepare derived
draft data on `$event->connection`; explicitly address draft tables because the
editing table scope has not started yet. Throwing aborts opening and rolls back
transactional writes. Listeners must not commit, perform DDL, or enqueue required
preparation.

Initialization occurs only when opening a Free sandbox. Reopening an owned draft,
resuming a Saved draft, and taking over an existing draft preserve its prepared
data and edits. `SandboxOpened` remains an after-commit notification of an actual
opening transition; it does not run when the current owner opens again. Use it
for notifications, not preparation required by the edit callback.

### Application transactions

Use Laravel transactions for application operations that must succeed together:

```php
use Illuminate\Support\Facades\DB;

$category = DB::transaction(function () use ($attributes, $parentIds) {
    $category = Category::create($attributes);
    $category->parents()->sync($parentIds);

    return $category;
});
```

Use the same connection as the models. Keep required application work inside the
callback so an exception rolls back the operation. Application actions own their
derived data; Sandbox does not dispatch a separate model-completion event.

`Sandbox::edit()` opens the owned draft and runs its callback under the backend's
transaction policy. Routes using the `sandbox` middleware already enter this
editing scope. A Laravel transaction alone does not open a draft or change table
selection.

## Testing

Use `SandboxTestHelpers` in application tests.

```php
use App\Models\Category;
use Cosmira\Sandbox\Testing\SandboxTestHelpers;
use PHPUnit\Framework\Attributes\Test;

class ConfigControllerTest extends TestCase
{
    use SandboxTestHelpers;

    #[Test]
    public function canEditConfiguration(): void
    {
        $this->openSandbox(userId: 1);
        $this->assertSandboxLocked(userId: 1);

        $this->useSandbox(Category::class);

        // Exercise your application code.

        $this->useActive(Category::class);
        $this->commitSandbox(userId: 1);
        $this->assertSandboxFree();
    }
}
```

Available helpers:

- `openSandbox(userId, force, note)`
- `commitSandbox(userId, note)`
- `rollbackSandbox(userId, note)`
- `saveSandbox(userId, note)`
- `assertSandboxFree()`
- `assertSandboxLocked(userId)`
- `assertSandboxSaved()`
- `getSandboxStatus()`
- `useSandbox(model)`
- `useActive(model)`
- `applySandbox(model)`

## Quality

The package test suite is intentionally strict:

```bash
composer test
composer test:coverage
composer test:mutation
```

Current targets:

- PHPUnit line, method, and class coverage: `100%`
- Infection MSI: `96%`
- Infection covered MSI: `96%`

`BenchmarkSyncCommand` is excluded from PHPUnit coverage. It is a local
performance tool, not part of the package runtime API.

## Limitations

- Sandbox manages one global configuration session per application.
- Sandbox tables must exist. The package does not create model shadow tables.
- Model table switching is static; middleware and helpers restore request-local
  state for you.
- Jobs and queues do not inherit table switching state. Pass context explicitly
  and switch models inside the job.
- Opening a free sandbox resets sandbox data from active data. Reopening a
  saved draft keeps the saved sandbox data intact.

## License

Sandbox is open-sourced software licensed under the MIT license.
