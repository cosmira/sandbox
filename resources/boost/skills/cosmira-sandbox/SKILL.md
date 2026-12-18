---
name: cosmira-sandbox
description: "Use for ordinary CRUD, filters, joins and relationships on HasSandbox models or routes wrapping SandboxMiddleware, and for cosmira/sandbox setup, jobs, locks, direct corrections to both copies, transaction events and publication."
---

# Cosmira Sandbox

## Change an existing endpoint

Trace every route that calls the action or service. Resolve middleware aliases.
A public route without editor middleware already reads published data, even
for the draft owner. The editor route selects its own copy. Share one query
between them. Never wrap a shared query in `Sandbox::read()`, `withoutSandbox()`
or `withSandbox()`. Passing null to `read()` forces guest data on both routes.
Do not branch on the URL or role, or force `active()` or
`getActiveTable()` in that query. Reserve explicit active reads for requests
that need published data **inside** the editor.

Test both URLs as the same editor with different rows in each copy.
Check a fixed filter without query parameters. Only use `when()` for an
optional condition. Keep controllers short and follow nearby Laravel code.
Use Eloquent and schema inspection APIs even for diagnostics.

Match the business noun in the request to the model and its migration.
Verify the primary key and the field to change. Reuse that mapping in every
read, edit, reset, test and explanation. A neighboring route can use a
different model with the same numeric ID. If the mapping is ambiguous, ask
before writing data.

Check the model's traits, provider registrations and a nearby action.
Keep application wrappers that coordinate authorization, transactions or listeners.

Confirm the copy is selected before route model binding. A model loaded too
early keeps its original table, including for relationship writes.
If the route already selects the copy before binding, write ordinary Laravel code.
For example, rename the bound category using validated input:

```php
$category->name = $data['name'];
$category->save();
```

### Filter the parent collection

For each list, map the requested conditions to columns and relationships.
For example, "categories with an enabled product" always excludes categories
that have only disabled products, even when the URL has no query string.

```php
return Category::query()
    ->whereRelation('products', 'enabled', true)
    ->get();
```

Use `whereHas()` for multiple conditions on the same related row. Eager loading
alone leaves every parent in the result. Test with both a match and a near
miss. Assert the exact parent IDs on both routes. Verify each condition in the
original request before finishing.

Check that a pivot is registered before changing its memberships.

Keep lifecycle calls out of routine edits. Do not add a second middleware
to a route that already selects the copy. If the route lacks a context,
check how sibling routes select one before changing the route group.
Package installation alone does not make every model a draft model.

## Join and validate in the request context

Resolve each versioned table inside the method that builds the query.
For example, start with `Category::query()` and join
`(new Product)->getTable()`. Repeat this for every nested subquery.
Use stable aliases. Leave ordinary tables in their own context.

- Prefer `withCount()` for counts on defined relationships.
- If a left join is required, put child filters in the join condition.
  Count non-null child keys. A parent without children must have a count of zero.
- For a grouped count without a suitable database builder method, stream the
  joined keys with `cursor()`. Accumulate counts by parent key in one pass.
  This transfers every matching key. Do not use `selectRaw()` for counts.
- In `whereExists()`, select a real column and correlate every key with
  `whereColumn()`. No constant expression is needed.

### Share a report between public and editor routes

Both routes call the same method. Resolve every table in the current request.
Here the report returns enabled product counts and the IDs of categories
that have at least one enabled product. Use only the query you need.

```php
use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;

class CategoryReport
{
    public function counts(): array
    {
        $rows = Category::query()
            ->from((new Category)->getTable().' as c')
            ->leftJoin((new Product)->getTable().' as p', fn (JoinClause $join) => $join
                ->on('p.category_id', '=', 'c.id')
                ->where('p.enabled', true))
            ->select('c.id', 'p.id as product_id')
            ->cursor();

        $counts = [];

        foreach ($rows as $row) {
            $counts[$row->id] ??= 0;

            if ($row->product_id !== null) {
                $counts[$row->id]++;
            }
        }

        return $counts;
    }

    public function available(): array
    {
        return Category::query()
            ->from((new Category)->getTable().' as c')
            ->whereExists(fn (Builder $query) => $query
                ->from((new Product)->getTable().' as p')
                ->select('p.id')
                ->whereColumn('p.category_id', 'c.id')
                ->where('p.enabled', true))
            ->orderBy('c.id')
            ->pluck('c.id')
            ->all();
    }
}
```

### Verify both routes with one editor

In a feature test, use a fresh database and an authorized editor. Register both
models for copying. Map each URL pair to the corresponding report method.
Only the editor URLs have editor middleware. Adapt the factory state to the app.

```php
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Cosmira\Sandbox\Facades\Sandbox;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_editor_sees_the_draft_report(): void
    {
        $editor = User::factory()->create(['is_admin' => true]);
        $category = Category::factory()->create();
        $product = Product::factory()->for($category)->create(['enabled' => true]);

        Sandbox::edit($editor->getKey(), function () use ($product): void {
            Product::query()->whereKey($product->getKey())->update(['enabled' => false]);
        });

        $this->actingAs($editor);

        $this->getJson('/counts')->assertOk()->assertExactJson([$category->id => 1]);
        $this->getJson('/admin/counts')->assertOk()->assertExactJson([$category->id => 0]);
        $this->getJson('/available')->assertOk()->assertExactJson([$category->id]);
        $this->getJson('/admin/available')->assertOk()->assertExactJson([]);
    }
}
```

If both URLs return the published result, inspect the middleware and remove
any explicit copy selection from the shared query. Keep the two expectations.

### Validate in the selected copy

Build validation rules after middleware selects the copy. Pass model classes
to Laravel so it resolves the table and connection. On update, ignore the bound
model to respect its primary key.

```php
use Illuminate\Validation\Rule;

$code = Rule::unique(Category::class, 'code')->where('source', 'local');
if ($category !== null) {
    $code->ignore($category);
}

return [
    'code' => ['required', 'string', $code],
    'parents' => ['required', 'array'],
    'parents.*' => ['integer', 'distinct', Rule::exists(Category::class, 'id')->where('source', 'local')],
];
```

For case-insensitive uniqueness, reuse the application's name rule or an
indexed normalized column. Verify the column's collation before relying on
equality. A pattern match can treat literal `%` and `_` as wildcards.
If neither a rule nor a case-insensitive schema is available, a small directory
can use a scoped `select('name')->cursor()` and compare both strings with
`Str::lower()` and strict equality. Exclude the current model with `whereKeyNot()`.
Explain the scan cost. For large directories, recommend an indexed normalized key.
For a custom name check that queries the database, use
`['bail', 'required', 'string', $checkName]`. Without `bail`, an array can
reach the query even after the string rule fails.

## Add a category editor

For a new installation, run the following commands. Skip the package migrations
if the application already has a shared status schema. For a keyless status
table on 4.2.0, set `sandbox.status_primary_key` to `null` and provision exactly
one row during installation. Check the installed backend before applying this
setting to other versions.

```bash
php artisan vendor:publish --tag=sandbox-migrations
php artisan migrate
```

The application creates each active table and its matching draft table.
Registration only controls copying. Use the actual Eloquent table name
(`Person` uses `people`). For existing tables, create only the missing copies.

For a new many-to-many relation, keep the same key pair in the migration and
in `SandboxTable`. Capture the suffix in the pivot closure. Each foreign key
must point to the parent in its own copy.

```php
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

foreach (['', '_sb'] as $suffix) {
    foreach (['categories', 'tags'] as $table) {
        Schema::create($table.$suffix, function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
    }

    Schema::create('category_tag'.$suffix, function (Blueprint $table) use ($suffix): void {
        $table->foreignId('category_id')->constrained('categories'.$suffix);
        $table->foreignId('tag_id')->constrained('tags'.$suffix);
        $table->primary(['category_id', 'tag_id']);
    });
}
```

Run the application migration. Drop the pivot before its parents on rollback.

Show both model definitions in full, each in its own file. The default sync
checks `change_date` on timestamped models. For standard Laravel timestamps
without `change_date`, keep timestamps enabled and override the tracking
column on **each** model. Preserve tracking if the schema uses `change_date`.

```php
namespace App\Models;

use Cosmira\Sandbox\HasSandbox;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Category extends Model
{
    use HasSandbox;

    protected static function getSandboxTrackChangeColumn(): ?string
    {
        return null;
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }
}
```

```php
namespace App\Models;

use Cosmira\Sandbox\HasSandbox;
use Illuminate\Database\Eloquent\Model;

class Tag extends Model
{
    use HasSandbox;

    protected static function getSandboxTrackChangeColumn(): ?string
    {
        return null;
    }
}
```

Register parents before dependent tables on the same connection in
`AppServiceProvider::boot()`.

```php
use App\Models\Category;
use App\Models\Tag;
use Cosmira\Sandbox\Facades\Sandbox;
use Cosmira\Sandbox\SandboxTable;

public function boot(): void
{
    Sandbox::models(Category::class, Tag::class);
    Sandbox::tables(new SandboxTable('category_tag', ['category_id', 'tag_id']));
}
```

### Restrict draft access to the configuration editor

Apply `sandbox` only to the editor's routes. Never attach it globally or to the
entire `web`, `api` or admin group. Preserve existing dashboard middleware.
Nest a new group for editor endpoints only. A public endpoint must read active data even when
the caller owns a draft. Using the same model does not grant draft access.

Require the application's editor permission for both reads and writes.
Authentication alone lets any signed-in user read a saved draft through
`sandbox`. The lock controls ownership only. In this example the application
defines the `manage-configuration` gate. Reuse the host's actual permission.

```php
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\DraftController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->middleware(['auth', 'can:manage-configuration'])->group(function (): void {
    Route::view('/', 'dashboard');

    Route::middleware('sandbox')->group(function (): void {
        Route::resource('categories', CategoryController::class);
        Route::post('pause', [DraftController::class, 'pause']);
        Route::post('publish', [DraftController::class, 'publish']);
        Route::post('discard', [DraftController::class, 'discard']);
    });
});
```

Keep all three POST actions inside the editor middleware. It resumes a saved
draft before the controller calls `Sandbox::me()->commit()` or `rollback()`.
The controller only needs the corresponding facade call and a response.
Test pause followed directly by publish, then repeat with discard. Use a
second authorized editor. An intervening update would hide a missing resume.

Check the installed provider. The alias alone does not set priority.
In 4.2.0, configure the application to run `SandboxMiddleware` after authentication
and before `SubstituteBindings`. Skip this step if the installed provider already
sets that priority. If the route uses a wrapper, order the wrapper instead.
Verify that the same user sees the draft in the editor and active data outside it.

Use ordinary Eloquent queries in the controller. A raw `DB::table('categories')`
query always targets active data. The middleware opens the draft on the first
unsafe request. Do not call `open()` or `commit()` on each update.

With the default Eloquent backend, an exception or an HTTP response with status
400 or higher rolls back the request's writes and lock changes. A previously
locked draft keeps its owner and earlier edits. A free sandbox stays free.
A write followed by a 422 in the same PATCH is one failed request. None of
that request's writes survive.

To compare active and draft data as the owner, use `Category::active()->get()`
for the active rows. The next `Category::all()` still reads the draft.

## Finish one editing session

One lock covers all registered tables. Publication affects the whole draft.
Pausing does not schedule publication. Choose one action per authorized request.
Import `Cosmira\Sandbox\Facades\Sandbox` in each file that uses the facade.

| User intent | Call | Result |
| --- | --- | --- |
| Publish | `Sandbox::me()->commit()` | Copy draft to active and unlock |
| Discard | `Sandbox::me()->rollback()` | Restore draft from active and unlock |
| Continue later | `Sandbox::me()->save()` | Keep the draft and unlock without publishing |

Within the editor, only the owner reads a locked draft. Other users read active data.
The middleware returns HTTP 403 for another user's write even if a policy allows it.
While saved, all authenticated readers admitted to the editor see the draft. Only users with the
application's edit permission may resume it. The next authorized edit
resumes it without copying active data again. Everyone reads active data when
the sandbox is free. Guests always read active data.

Only the lock owner can commit, discard, pause or reset. To restore one row
and keep all other edits, call `Sandbox::me()->reset(Product::active()->findOrFail($id))`.
This example requires an existing active row. A missing row stops at `findOrFail()`.
Passing `Product::class` resets every product. Reset copies active data into the
draft. It cannot publish a single record.

## React to lifecycle events

Register listeners in a provider. The default backend emits these events
in `Cosmira\Sandbox\Events`:

| Action | Inside the transaction, in order | After the outermost commit |
| --- | --- | --- |
| Open a free draft | `SandboxResetting`, copy data, `SandboxInitialized` | `SandboxOpened` |
| Resume a saved draft | No event | `SandboxOpened` |
| Open again as the lock owner | No event | No event |
| Take over another user's lock | `SandboxResetting` | `SandboxOpened` |
| Pause editing | No event | `SandboxSaved` |
| Reset one record | No event | No event |
| Publish the draft | `SandboxCommitting` | `SandboxCommitted` |
| Discard the draft | `SandboxRollingBack`, `SandboxResetting` | `SandboxRolledBack` |

For work immediately after the initial copy, listen to `SandboxInitialized`
and use `$event->connection`. An exception here rolls back the opening.
A single-record `reset()` does not dispatch `SandboxResetting`.
Use `SandboxCommitted` and `SandboxRolledBack` for external effects.
An outer rollback cancels after-commit callbacks. A listener failure after
commit cannot undo the operation.

## Publish a saved draft from the CLI

Identify who will publish. Check that person's permission before running
Artisan. Set `PUBLISHER_ID` to that person's ID, even if another editor saved
the draft. Run the second command only if the first succeeds.

```bash
php artisan sandbox:open "$PUBLISHER_ID" && php artisan sandbox:commit "$PUBLISHER_ID"
```

Check the owner after opening and the published rows after committing.
A successful exit alone cannot confirm the actor. Never use `--force` to
resume a saved draft.

## Edit from a job

Pass the authorized user's ID and the record ID to the job. Fetch the record
inside the callback so that Eloquent selects the draft table. In PHP closures,
capture every local input with `use (...)`, even in short examples.

```php
use App\Models\Category;
use Cosmira\Sandbox\Facades\Sandbox;

Sandbox::edit($userId, function () use ($categoryId, $name): void {
    $category = Category::query()->findOrFail($categoryId);
    $category->name = $name;
    $category->save();
});
```

The model's `save()` writes one row. The draft stays locked.
If the user owns the lock, publish with `Sandbox::for($userId)->commit()`.
To publish a saved draft outside middleware, reopen it first.

```php
Sandbox::for($userId)->open()->commit();
```

For a scoped read, use `Sandbox::read($userId, fn (bool $draft) => Category::all())`.
Pass `null` as the user ID for a guest.

## Choose the entry point for direct writes

When a correction must leave the lock unchanged, check the entire call path.
An unsafe request through `SandboxMiddleware` opens the draft **before**
the controller runs. Use a separately authorized action outside that middleware
and outside `Sandbox::edit()`. Keep authentication and permission checks.
If visibility determines the selected copy, load the parent inside
`Sandbox::read($userId, $callback)`. Coordinate direct writes with publication.

## Update a many-to-many relation

For a full replacement, distinguish a missing field from an empty list.
Unless the contract requires a nonempty set, validate the list and each ID:

```php
use App\Models\Tag;
use Illuminate\Validation\Rule;

$data = $request->validate([
    'tag_ids' => ['present', 'array'],
    'tag_ids.*' => ['integer', 'distinct', Rule::exists(Tag::class, 'id')],
]);
$ids = $data['tag_ids'];
```

A missing list must fail validation. An explicit `[]` removes all selected
memberships. Pass it to the sync method. Do not skip the call for an empty
array or default a missing field to `[]`. Test both inputs.

For ordinary draft edits, load the category inside the edit and call
`$category->tags()->sync($ids)`. An unregistered pivot still targets active data.

Only for a separately authorized change to both copies, use
`$category->tags()->syncAcrossCopies($ids)`. This leaves the lock unchanged.
The selected copy determines which IDs to remove. Apply those removals and the
requested assignments to both copies. Never copy extra IDs back to the selected side.
For example, syncing `[5]` from selected `[4, 5]` and other `[4, 6]` gives
selected `[5]` and other `[5, 6]` when all related records exist.
Check the related table in each copy. An ID missing from the pivot can still
refer to an existing related row. If the parent or related row is missing, skip that attachment in that copy.
When only memberships are given, state any assumption about which records exist.

## Correct one record in both copies

Use this only when the application explicitly authorizes a direct correction
and coordinates it with publication. Keep the editor lock and other edits intact.
Run both writes in one transaction on the model's connection. Load or create
the record separately inside each callback using the same trusted key.
Set creation-only fields on new records. Never publish the entire draft to
propagate a single correction.

```php
(new Category)->getConnection()->transaction(function () use ($id, $name): void {
    $write = function () use ($id, $name): void {
        $category = Category::query()->find($id) ?? new Category;
        $category->setAttribute($category->getKeyName(), $id);
        $category->name = $name;
        throw_unless($category->save(), \RuntimeException::class, 'Category save rejected.');
    };

    Category::withoutSandbox($write);
    Category::withSandbox($write);
});
```

A model listener can cancel a save by returning `false`. Throw inside the
transaction so the first write rolls back if the second save is cancelled.

## Verify the workflow

- Open a fresh draft with all registered models. Check both ends of every pivot.
- For a direct correction, test a missing row in either copy. Cancel the second
  save from a model listener and check that the first write rolls back.
- Edit as the owner. Check that only `categories_sb` changed.
- Read as another user while locked. Expect active data. Expect HTTP 403 on edit.
- Pause and resume. Check that the edit survives.
- Publish and check the active row. In a separate test, discard and check that
  the active row retains its original value.
