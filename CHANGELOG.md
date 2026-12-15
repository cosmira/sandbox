# Changelog

## 4.2.0 - 2026-12-15

### Changed

- Restored the requirement for exactly one row in a keyless status table.
  Reading or opening an empty sandbox now raises `SandboxException`.
  Applications upgrading from 4.1.x must provision the initial free row
  before first use. Preserve existing rows and their owners.
- Removed the locking logic for creating a missing row. Existing draft
  transactions and row locks are unchanged.

## 4.0.1 - 2026-11-03

### Fixed

- Discover Oracle copy columns in the session's current schema when the login
  owns a different schema. Explicit table owners still take precedence.
- Copy rows with database-side inserts and updates, preserving binary LOB types
  instead of rebinding BLOB data as text through PHP.

## 4.0.0 - 2026-11-03

### Changed

- Use Laravel's `DB::transaction()` for application operations. Removed
  `Sandbox::transaction()` and the `SandboxChanged` event.
- Keep application-owned preparation inside the transaction callback. Sandbox
  continues to own draft selection, editing locks, and its lifecycle events.

### Migration

Replace `Sandbox::transaction(Model::class, $callback)` with a Laravel transaction
on the models' connection. Move required `SandboxChanged` listeners into the
application action, before its transaction callback returns. Model refreshes
needed by HTTP responses belong in the action as well.

## 3.0.0 - 2026-11-03

### Changed

- Use `takeOver()` to take ownership without discarding an existing draft.
  `open()` always respects another user's lock and no longer accepts `force`.
- `SandboxOpened::$force` reports whether an existing editing lock was overridden.
- `reset()` is the only API for copying active data into a draft. Removed the
  `SandboxBuilder::apply()` and `Sandbox::resetSandboxData()` aliases.
- The installation command follows the current release; `save()` documentation
  now states that it releases the editing lock while keeping the draft.

### Migration

```php
// Before
Sandbox::for($userId)->open(force: true, note: 'Recover abandoned draft');
Sandbox::for($userId)->apply(Product::class);
Sandbox::resetSandboxData($userId, $product);

// After
Sandbox::for($userId)->takeOver(note: 'Recover abandoned draft');
Sandbox::for($userId)->reset(Product::class);
Sandbox::reset($userId, $product);
```

Custom backends implement `open(int|string $userId, ?string $note = null)` and
`takeOver(int|string $userId, ?string $note = null)`. Backends extending
`EloquentSandboxBackend` inherit takeover support. Override `takeOver()` when
an application forbids administrative recovery through this backend.

## 2.1.0 - 2026-10-20

### Added

- `Sandbox::transaction()` completes model operations and synchronous
  `SandboxChanged` listeners in one transaction without changing draft ownership
  or table selection.

## 2.0.0 - 2026-10-20

### Added

- `SandboxInitialized` provides synchronous preparation on the lifecycle connection
  after a new draft is copied and before editing starts.
- Initialization contracts cover preparation failures, custom backends and
  connection isolation while preserving existing drafts on reopen and resume.

### Migration

- Custom `SandboxBackend` implementations must implement
  `edit(int|string $userId, callable $callback): mixed`. Open the owned draft,
  invoke the callback once and return its result under the backend's transaction
  policy. Backends extending `EloquentSandboxBackend` inherit the atomic default.
- `Sandbox::edit()` delegates transaction ownership to the backend and scopes
  draft tables to the callback, restoring the previous scope even on failure.
- Move custom draft-opening logic from `Sandbox::open()` overrides into the
  backend. Edits now call the backend directly; overriding `Sandbox::open()`
  affects explicit opening calls only.

### Compatibility

- `SandboxOpened` remains an after-commit transition notification.
- Initialization listeners must use transactional writes on the event connection;
  procedures that commit internally cannot participate in atomic preparation.

## 1.2.1 - 2026-10-20

### Changed

- Many-to-many relations reuse the table selection inherited by related models.
- Contract tests cover ordered relation reuse, draft-only assignments, untouched
  related timestamps, composite identities and batch eligibility.

### Fixed

- Database integration fixtures clean up their tables between tests.
- Static analysis and code quality checks use consistent source annotations and
  narrowly scoped coupling exceptions for service registration and lifecycle events.

## 1.2.0 - 2026-10-20

### Added

- `SandboxTable::view()` registers active and draft views for relation queries
  without including them in lifecycle row copying.
- Models returning `false` from `supportsSandboxSync()` retain table switching
  while rejecting direct synchronization and skipping lifecycle copies.

### Fixed

- Ordinary Eloquent relations inherit their parent's active or draft selection,
  including explicit scopes, eager loads, counts and nested self-join queries.

## 1.1.0 - 2026-10-15

### Added

- `SandboxBelongsToMany::syncAcrossCopies()` applies a selected relation delta
  to active and draft copies without changing sandbox ownership or lifecycle,
  and returns affected parent copies for host timestamps and audit.

## 1.0.0 - 2026-09-16

### Changed

- Model table selections belong to a scoped service; existing trait-only models
  and static configuration remain supported.
- Synchronization uses direct arguments; table definitions retain their simple
  constructor and `_sb` convention.
- Lifecycle operations share one backend; `me()`, boolean `force` arguments and
  existing public namespaces are preserved.
- Existing constructors, method names and synchronization arguments are preserved;
  see [compatibility notes](docs/upgrading.md).

### Added

- PHPStan and Rector run locally through `composer test:types` and
  `composer test:rector`, and in GitHub Actions.
- Soda checks standard quality rules and multiline PHPDoc for methods, properties,
  and constants, including constructor-promoted properties.
- Dedicated mutation testing and coverage workflows retain the 96% MSI and
  covered MSI thresholds and the 80% statement coverage threshold.
- CI covers PHP 8.2–8.5 with compatible Laravel 12/13 combinations, Windows
  concurrency checks, and native PostgreSQL/MySQL contracts.
- Pint automatically commits formatting fixes on pushes and checks pull requests.

### Compatibility

- Existing 0.1.0 integrations retain their public API, including trait-only models,
  `me()`, `for()`, optional dependencies, and boolean `force` arguments.
- Requires PHP 8.2 or later and a compatible Laravel 12 or 13 release.
- No database migration is required for this release.

## 0.1.0 - 2026-09-14

Initial stable package release for Laravel 12 and 13.

### Added

- Registered tables and standard many-to-many relationships can use draft tables
  without dedicated pivot model classes.
- Self-referencing trees copy parents before children, including across chunks.
- Selective reset rules preserve externally owned rows and columns.
- Custom draft initialization and provisioned keyless status tables are supported.
- Markdown validation and ShellCheck run in GitHub Actions.

### Fixed

- Models with timestamps disabled no longer require a `change_date` column.
- Native database contract tests isolate temporary tables and secondary status
  connections; PostgreSQL tree fixtures create primary keys before foreign keys.
- Additional tests cover invalid copy definitions, registration conflicts,
  duplicate synchronization, and cross-connection contexts.
- README now provides a focused quick start with a separate detailed guide.

### Compatibility

- Requires PHP 8.2 or later and a compatible Laravel 12 or 13 release.
- Supports SQLite, PostgreSQL, and MySQL through the Eloquent backend.
- Oracle native integration and concurrent coroutine runtimes remain unsupported.
- Host applications remain responsible for authorization and integration regression
  testing before deployment. Package release does not validate a host rollout.

## 0.1.0-rc.1

This is an integration prerelease, not authorization for production rollout.
No stable release or verified Oracle integration is implied.

### Breaking Changes

- `SandboxBackend` is the complete lifecycle boundary: implement `connection`,
  `open`, `save`, `commit`, `rollback`, `reset(userId, modelOrClass)` and `status`.
  Bind an implementation instead of subclassing `Sandbox` to override storage.
- Replace `Sandbox::resetSandboxData($model)` with
  `Sandbox::reset($user, $model)` (or the explicit-owner compatibility alias).
  `Sandbox::for($user)->reset($model)` and `apply($model)` also delegate to the
  backend. Low-level model/registry synchronizers do not authorize callers.
- Replace `commit($user, $note, $asyncUpdater)` with `commit($user, $note)`.
  `SandboxCommitted` and testing helpers no longer contain `asyncUpdater`.
  The host application decides when and how to run external updaters.
- `save`, `commit`, `rollback` and `reset` require the owner of a Locked draft.
  Call `open` before changing a Saved draft. A different owner cannot roll back
  a Locked draft without an explicitly authorized `open(force: true)` first.
  Force authorization remains the application's responsibility.
- Guests read active data only. A Locked draft is readable by its owner;
  authenticated users can read Saved drafts. Host permissions still apply.
- Hydrated models retain their physical table after a context exits. Do not
  carry these instances across user authorization boundaries. New queries use
  the current context; nested contexts are restored even after exceptions.
- Synchronization updates matched rows in place, including rows with equal
  timestamps, instead of deleting/reinserting. `sandboxTrackChangeColumn` is
  validated when configured but no longer decides data equality. Matched rows
  are currently updated even when all values are equal.
- Registered models must use the backend status connection. Supply a status
  model on the desired connection to `EloquentSandboxBackend` and configure
  registered models consistently; cross-connection lifecycle writes fail.

### Transaction Contract

Opening, locking and editing share one transaction. Exceptions and middleware
responses >= 400 roll back writes and a newly acquired lock. Same-owner reopening
is a no-op. Completed transition events are dispatched after the outer commit;
a listener failure cannot roll back committed data. The caller must distinguish
post-commit failure from rejection and design external delivery accordingly.

SQLite reserves a write lock on the singleton before reading its status, including
DEFERRED transactions and PHP 8.2/8.3 where Laravel cannot select IMMEDIATE mode.
`SandboxStatusLocker` exposes the same lock primitive for custom singleton
adapters; it requires an enclosing transaction and does not authorize callers.

### Release Gates

Before creating the immutable RC tag, record successful SQLite/PostgreSQL
contracts, MySQL CI, the declared PHP/Laravel matrix, Infection with unchanged
96% thresholds, 20 fixed random-order runs, 100 repetitions of each critical
SQLite/PostgreSQL process-concurrency scenario, six seeded control defects,
and the consuming application's full regression. Unavailable gates are not
successful gates. This candidate document is not evidence that they passed.

### Limits

- Concurrent coroutine runtimes are not supported.
- Oracle native integration remains unverified. A PHP transaction cannot undo
  an internal procedure COMMIT; hierarchy refresh must remain an explicit
  refusal until a transaction-safe native path is verified.
- Existing shared singleton schemas without `id` need an adapter. Do not
  publish package status migrations into an existing legacy schema.
- Traffic Monitor completion remains in legacy `/config`, including LDAP merge,
  notifications and updater execution. Its native bidirectional integration,
  GUI database permissions and lost-response idempotency require a later
  dedicated PostgreSQL/Oracle staging gate before rollout.
