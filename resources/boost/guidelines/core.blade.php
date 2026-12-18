# Cosmira Sandbox

Load the `cosmira-sandbox` skill for configuration editing, publication and
changes to both copies. For ordinary Laravel tasks, check model traits, pivot
registrations and middleware aliases. Load the same skill if you find
`HasSandbox`, a registered pivot or a wrapper around `SandboxMiddleware`.

- Match the requested entity to its route, model, key and column before coding.
  Use that model for reads, writes and resets, including in jobs. Check that
  a different model with the same ID stays unchanged.
- Apply `sandbox` only to authorized configuration editor routes. Never add it
  globally or to the whole `web` or `api` group. Keep public routes on active data.
  Check the installed provider and any wrapper for priority after authentication
  and before `SubstituteBindings`. Reuse the application's access checks.
- Trace every route to a shared action. The public route already reads published
  data. Let the editor middleware select its copy. Use `Model::query()` and
  `(new Model)->getTable()` for each join and subquery. Never force `active()`
  or `getActiveTable()` in a shared list. Apply fixed filters on every request.
- For CLI publication of a saved draft, pass the authorized publisher's ID to
  both `sandbox:open` and `sandbox:commit`. The previous editor may be someone else.
- Follow nearby Laravel code. Prefer direct Eloquent expressions and existing
  relationships. Avoid redundant wrappers and comments that repeat the code.
- Use Laravel APIs throughout, including diagnostics. Do not write SQL fragments or call raw methods,
  including in aggregates, subqueries and validation. Reuse application rules.
- In an existing editor, let middleware select the copy. Never open or publish
  a draft during an ordinary update. For a job, load and change the record
  inside `Sandbox::edit($userId, $callback)`.
- For an authorized change to both copies, distinguish a relationship
  (`syncAcrossCopies`) from a record (two scoped saves in one transaction).
  Throw if either save returns false.
- For a full replacement of memberships, validate the ID list with
  `present|array` unless the contract requires at least one ID. Pass `[]`
  through to clear the set. Reject a missing field.
- Check the skill's event table before choosing or explaining a listener.
  Resetting one record emits no sandbox lifecycle event.
- For new models, check the schema and timestamp tracking on **each** model.
  Include both ends of a relationship and the pivot table in the setup.

Verify unfamiliar package calls against the installed version. Before answering,
check that each example defines its variables and captures closure inputs.
For setup requests, show every requested model in full. Omit optional examples
that do not serve the requested workflow.
