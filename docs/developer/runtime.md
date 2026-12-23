# Storage Runtime Behavior

## Mutation Flow

```text
mutation request
-> schema lookup
-> validation
-> access scope check when wrapped
-> transaction boundary
-> persistence adapter or in-memory mutation
-> audit emission when wrapped
-> record snapshot / fail-closed decision
```

Validation must run before mutation. Audit emission must describe the storage
mutation without leaking raw secrets or unrelated payloads.

## Fail-Closed Rules

Storage must fail closed when:

- schema is missing or invalid;
- mutation fails validation;
- access scope is denied or unavailable;
- persistence adapter cannot write safely;
- transaction boundary reports failure;
- audit-aware wrapper cannot create a safe audit descriptor.

Fail-closed behavior is expected, not a bug. A failed mutation should preserve
state and produce an inspectable decision/result.

## Persistence Boundary

`LaravelDatabaseStorageAdapter` remains the generic baseline adapter boundary.
The immutable typed-content slice additionally owns four version tables and
four migration plan/result tables. Their current table shape, install/upgrade preflight
and unused rollback are package contracts; this does not make the wider Storage
platform production-ready.

`StorageOwnedTableShapeGuard` inspects each existing owned table before DDL. It
normalizes SQLite/MySQL differences through Laravel column/index metadata and
checks exact column names, portable type family, nullability, auto increment,
MySQL length/unsigned metadata where exposed, ordered primary-key composition,
and explicit unique/secondary index names and compositions. The creation migration runs the guard before DDL
and again after creating missing tables. The following read-only migration
validates already-installed tables during declared upgrades.

Future launch records must still decide query translation, retention, cleanup,
large migrations, backup/restore and production rollout policy.

## Schema Evolution Boundary

The evolution sequence is `analyze -> plan -> explain/apply`. Direct v2+
registration fails with `storage_schema_version_requires_migration_plan`.
Plans and results are insert-only and content-addressed. Apply uses the common
lock order `schema head -> ordered record heads`, recomputes plan/source/value
hashes, then writes the target schema, record revisions, result and Security
Audit event in one database transaction. Audit failure rolls everything back.

Only optional added fields with empty constraints are accepted. Existing field
descriptors and their relative order must be unchanged. Unknown definition
keys, explicit nulls unsupported by Property, removals, reorders, required
additions and added-field constraints fail closed.

The container-local owner-policy registry is sealed at Storage provider boot.
An owner may protect its package/schema prefix and require a one-shot
capability inside the exact outer transaction and database connection. Direct
generic plan/apply, wrong actor/operation/ref/hash, forged or replayed
capabilities, expired scopes and cross-connection reuse all fail before
mutation. Storage verifies scope; the consumer owns capability issuance and
its aggregate transaction.

## Access And Audit Boundaries

Storage consumes access and audit boundaries. It does not own their policies.

- Access decides what query scope applies.
- Storage applies the scope to storage runtime behavior.
- Audit receives a safe descriptor of mutation activity.
- Audit retention, indexing and security review remain outside storage.

## A Package Asks Whether Its Record Is Archived

A read in a person's name cannot tell an archived record from one the person
may not read. Code of a package that must know (a licence server refusing an
archived client, whoever asks) uses `StoragePackageRecordStates`:

```php
$clients = app(StoragePackageRecordStates::class);
DB::transaction(function () use ($clients, $ref): void {
    $state = $clients->states('larena/server-registration', 'server_registration.client', [$ref])[$ref];
    if ($state !== StoragePackageRecordState::Active) {
        throw new ClientNotServed();
    }
    // issue the licence: nobody archives the client before this transaction ends
});
```

This is the only record read of Storage that asks no right of anybody, so:

- it answers `active`, `archived` or `missing` per owner ref, and never a value,
  an author, a time or a record id. Do not hand the answer to a person as is:
  the caller decides who may know it;
- it answers only for schemas whose `owner_package` is the package. People's
  storages (`workbench.*`, `larena/storage`) and other packages' schemas are
  refused with `storage_package_schema_owner_mismatch`. The package name is
  trusted, as in `StoragePackageSchemas::register()`: it keeps honest code to its
  own data, it is no barrier against hostile code in the same process;
- it is PHP only: no route, registry operation, command or grant. The ceiling of
  short tokens (`ShortTokenSchemas`) is not asked either.

An owner ref names one record of a schema (`storage_schema_owner_unique`). Should
the database ever answer with two, or with a head and a version that disagree,
the call fails with `storage_record_head_corrupt` instead of choosing. A failed
read, a deadlock and a lock wait that ran out are `storage_persistence_failed`,
never `missing`. After a deadlock the database has rolled the whole transaction
back: let the exception out and run the transaction again.

Locks are taken only inside a transaction of Storage's own connection
(`VersionedStorage::connection()`), opened through Laravel. The order is the one
of every record write: schema head (shared), then record heads in
`larena_storage_records` (`FOR UPDATE`) by record id, whatever order the refs are
given in. Ask for all the records of a transaction in one call: two calls make
two orders. The answer is the last committed state even when the transaction's
snapshot is older; its later plain reads still answer from that snapshot. While
the transaction runs, writes of those records and an evolution of the schema
wait, so keep it short. On MySQL's `REPEATABLE READ` a missing owner ref is held
by a gap lock, which may also hold back creating neighbouring refs. SQLite has no
row locks: there the database's own single writer is the only guard.

## Localized Reads And Scheduled Publication

A public read (`ReadContracts`) takes its locale chain from the
`LocaleFallbackResolver` port. Lang owns the order; the application binds the
port to Lang's `FallbackPolicy::chainFor()`, so a record falls back in the same
order as interface text. Without a binding, `RequestedLocaleOnly` tries the
requested locale alone and a missing translation shows the shared value.

A schedule is published by `PublicationLifecycle::sweep()`, never by a read.
`php artisan storage:publication:sweep` runs it (`--limit`, `--now`), and the
provider schedules it every minute without overlap. On ordinary hosting one cron
line starts the Laravel scheduler:

```text
* * * * * php /path/to/site/artisan schedule:run >> /dev/null 2>&1
```

Each publication made by the sweep is recorded in the record's publication
history under the actor `system:scheduler`.

A schedule on a published record keeps it published: reads, the published-key
index and the site витрина go on serving the live head until the sweep promotes
the pending revision (`scheduled_revision` on the state row, migration
`2026_10_22_000002`). Publish, unpublish and archive clear a pending schedule;
scheduling again replaces it. A schedule on a record that is not published makes
it `scheduled`, not live.

## Published Projection As A Search Source

Search indexes the published projection. Each entry carries
`projection_version`, the newest publication log id plus the newest localized
value id of the record in that locale. It only grows and moves on every
publication transition and every translation, so a derived index can use it as
its monotonic source revision. `publishedProjection(..., afterRecordId)` walks
the projection in record id order and `publishedRecord()` reads one entry. An
application-bound `PublicationObserver` hears every transition with the version
it produced; its failures are swallowed and a rebuild heals what it missed.

## Translations Pass Property Validation

`LocalizedValues::write()` validates a translation the way a shared value is
validated: the field must exist in the schema version of that record revision,
and Property's `normalizeAndValidate()` must accept the value for the field's
type, type version and constraints. The normalized value is stored. A refusal is
`LocalizedValueRejected` with `unknown_revision`, `field_unknown` or
`value_invalid`, and nothing is written. `null` is accepted only for an optional
field.

## Who May Read A Published Record

The read operations (`storage.read.*`) and the application's REST site boundary
ask the `PublishedReadVisibility` port for the caller's filter and pass it to
`ReadContracts`. A hidden record is the same miss as an absent one, and
`projectionExplain()` reports it only as `filtered_record_count`. The default
binding, `PublishedRecordsArePublic`, lets everyone read every published record:
the reads return public fields of published heads only. Access has no row scope
yet; a composition with record-level rules binds its own implementation.

## Publication Audit

`DatabasePublicationLifecycle` audits every transition itself, inside the
transaction that writes the state and log rows: `storage.publication.published`,
`.unpublished`, `.scheduled`, `.archived` and `.swept`, with actor, scope,
locale, revisions and correlation id, never a field value. The operation path,
`storage:publication:sweep` and direct calls are audited alike. A call without a
correlation id gets a fresh one, and one sweep shares one id across its
publications. If the audit event cannot be written, the transition is rolled
back.

`composer test:mysql-publication` proves restart readback on MySQL: it creates
a disposable database on the local server named in the root's ignored
`.env.auth-mfa-mysql-test`, publishes, withdraws, schedules and sweeps, reads
heads, history and revisions back through a new connection, and drops the
database.

## Keys Stay Unique On Publish

A key such as a page slug belongs to whoever routes by it, so the application
declares it: bind `PublishedKeyPolicy` and return the key field of a structure
in a scope. Storage's `PublishedKeyUniqueness` then refuses to publish a
revision whose key, as that revision shows it in the locale, another published
record of the same structure, scope and locale already holds
(`PublicationRejected` with `key_conflict`). The sweep keeps such a schedule
scheduled and lists it under `refused`. Without a binding, `NoPublishedKeys`
declares no key and only `resolveKey` refuses a duplicate, as `ambiguous_key`.

The declared key is indexed. `PublishedKeyIndex` keeps
`larena_storage_published_keys` (unique per structure, scope, locale, key
field and key) inside every publication transition and every translation of a
published revision, and `larena_storage_published_key_sets` says, per
structure, scope, locale and key field, whether the table is complete
(`ready`) and along which locale chain it was built. A key lookup reads the
table when its set is ready for the current chain and checks that the holder
is still published with that key; otherwise it reads every published record
of the scope and locale page by page, each page in a constant number of
queries, and past `DatabaseReadContracts::KEY_SCAN_LIMIT` (50,000) refuses
with `key_scan_limit_exceeded` rather than miss a key. A new set is built in
its first publish when the scope and locale hold at most 500 other published
records; otherwise, after the migration, after a change of the locale
fallback, or after a conflict, run `larena:storage:published-keys:rebuild`
(chunked, resumable, idempotent). A publication through a lifecycle built
without the index is seen only after that rebuild.

Site reads are batched: a projection page reads its versions, localized values
and projection versions with one `whereIn` per chunk of 500 records, never one
query per record.

With the site витрина (`PublishedSiteViewReader`, bound by the provider), a
ready slot answers `publishedProjection`, `publishedRecord`,
`projectionExplain` and the key lookup the published-key table cannot answer.
A slot answers only when its registration and itself are ready, its public
fields hash is current and it was built along the reader's locale chain; a
page then costs three queries (the slot state, the rows, and one check of
their record ids and revisions against the publication states), a key goes
through the key field's column with no scan limit, and an explain counts the
slot exactly. A check that fails is read again in one snapshot; if it still
fails the slot is silenced, its rebuild queued, and the request answered by
the exact path. Both paths return the same values byte for byte.

## Localized Fields Live In The Schema

A storage schema field declares `localized: true`, and a schema may declare
`partial_locales: true`; both are kept only when true, so definitions stored
before them hash exactly as before. `LocalizedValues::write()` takes from the
schema version of the revision which fields are localized, which of them are
required and whether a secondary locale may leave a required one out. Only a
schema version that declares no localized field at all still takes these from
the caller. The primary locale, the application's `app.locale`, is the language
of the shared values, so a value written for it only overrides and may be
partial. Every write is audited as `storage.locale.written` with the field keys,
never the values, and is rolled back if the audit fails.

Published reads mark each value in `value_sources`: `exact` for a translation in
the requested locale, `fallback:<locale>` for one found along Lang's chain and
`shared` for the revision's own value. `storage.locale.fallback_resolve` takes
one `locale` and Lang's chain from `LocaleFallbackResolver`.

## Relations Are Checked Before They Are Written

`DatabaseRecordRelations` asks `RelationTargets` what the linked records are
before writing an edge: the source must belong to the schema, the target must
exist and be of the declared structure (`target_schema_id`) or role
(`target_role_code`), and a tree parent must share the schema and, when both
records carry `larena_scope_ref`, the scope. A schema definition may declare its
`relations` with kind, delete policy and target; a schema version that does is
followed exactly (`relation_undeclared`, `relation_descriptor_mismatch`).

The delete policy applies everywhere a record leaves a tree:
`storage.relation.delete_record`, and a purge of records, which applies it to
every edge reaching the purged set from outside — restrict refuses, cascade
removes the edge and its subtree's edges, detach turns a child into a root and
rewrites its subtree. Define, move and delete are audited; a move is one
`storage.tree.moved` event naming every moved record. The tree operations apply
the caller's `RecordReadVisibility` and count what they hide.

## Workbench Lists Answer From The Витрина

`DatabaseStorageWorkbench::listRecords` reads every list (filters, search, sort,
counts, keyset pages) from the storage's витрина and hydrates only the page's
records by id; it never scans the current versions. A витрина that is not ready
for the structure's current schema version, or still filling what the query
reads, is built in the request when the storage holds at most
`INLINE_VIEW_BUILD_LIMIT` (5000) records; above it the list is refused with
`storage_view_not_ready` while the queued `storage.view.rebuild` builds it.
Consumers show «Список готовится» for that reason and try again later. A sort by
a `choices` field is refused with `storage_workbench_record_query_unsupported`;
a host without the витрина machinery gets `storage_view_unavailable`. Incoming
`record@1` references checked by a purge come from the referencing storage's
витрина the same way.

## A Storage Leaves The Site As A SitePack

`StorageSitePack` (implemented by `SitePack\DatabaseStorageSitePack`) exports one
structure of a scope to a SitePack archive (`larena.storage.sitepack`, version 1;
`SitePack\StorageSitePackFormat` describes the artifacts): the structure, every
record with its live versions (the current one and those a publication state of
the person's site points to as published or scheduled), all locales of their
translations, the publication states, the outgoing relations, every file a live
version references (read through the `StorageSitePackFiles` port, each content
once) and the records of other storages they point at. Older revisions, logs,
audit, actor and correlation ids, the reserved fields and the витрины stay. A run
needs `storage.sitepack.export` and, in the scope, the rights to read the
structure and list its records; the run and its archive belong to the person who
started it. The person's site is larena/access's answer (`WorkingSite::siteOf()`); without
one an export and an import are refused with `storage_sitepack_site_invalid`, but in an
installation that has no site yet, where the baseline's site is taken. It is the durable queue job `storage.sitepack.export`: keyset chunks
of 500 records, each saved with its position (a chunk written but not saved is
written again at the saved offset), heartbeats between chunks, cancel and retry.
A field change running refuses the export; a structure that changes under it
fails it with the retryable `storage_sitepack_structure_changed`, and the retry
starts over. Without a file port, a storage with file values fails with
`storage_sitepack_files_unavailable`. Archives live in a private directory
(`larena-storage.sitepack.directory`, by default
`storage/app/private/larena-storage-sitepack`, 0700/0600) and
`larena:storage:sitepack:sweep` removes runs older than seven days.

## A Storage Enters The Site From A SitePack

An import is one run of `StorageSitePack`: `receive()` copies the archive into
the private directory and checks its envelope; `plan()` queues
`storage.sitepack.plan` (`SitePack\StorageSitePackPlanner`), which streams every
artifact to its end and decides, writing only the run and its id map
(`larena_storage_sitepack_ids`: structure, record, reference, user and file
rows), the structure id, each record id, each file (reuse, create, remap through
`SitePack\StorageSitePackFileImports`), each external reference and user, and
checks every version as it will be written. The plan
(`Contracts\StorageSitePackPlan`) and its digest are on the run; `apply()` with
that digest queues `storage.sitepack.import` (`SitePack\StorageSitePackImporter`).
The structure is created «importing» (`import_run_ref` on its head row): hidden
from lists, closed to the workbench, its витрина pending. Records go in 200 a
transaction with the run's position (`VersionedStorage::importRecord`), then
relations by depth, then publication states (`keep`), then one finalizing
transaction clears the importing state and audits `storage.sitepack.imported`;
the витрины are rebuilt by the queue. A cancelled import, or one that fails for
good, removes what it wrote; files it created stay and are counted. The import
needs the critical `storage.sitepack.import` and, in the scope, the rights to
create structures and records. `larena:storage:sitepack:import` runs it from the
command line.

## Structure Role Versions And Dependencies

A role row is never edited: a breaking change is a new version. Bindings stay on
the older version until they are moved. `planRoleMigration(from, to)` lists the
breaking changes and every binding still on `from`; `migrateBinding()` checks a
structure against `to` and, in one transaction, revokes the old binding and
writes the new one. A structure that does not conform is refused with
`role_migration_blocked` and the conformance report in
`StructureRoleRejected::$diagnostic`, which a refused bind carries too.

A consumer declares the roles it reads with `StructureRoleDependencies::declare()`
and gets bound structures only for those (`role_dependency_undeclared`
otherwise); `unsatisfied($scope)` names declared roles nothing satisfies.
`StarterStructureRoles::fixtures()` gives one conforming structure per starter
role. Registration, binding and migration are audited.

## A site page's own content and the page editor

A site page shows its document (`document`, `composition@1`) in a language when it has one; otherwise its own content:
«Блоки страницы» (`blocks`) or «Текст» (`body`), whichever `SitePagesStorage::contentMode()` says. The page editor reads
only the document, so a document made over the page's own content would silently take its place on the site.

`SitePage\SitePageBlocksGuard` is the one rule for both kinds:

| Where | What happens | Code |
| --- | --- | --- |
| The editor's port, save and publish | refused `invalid`, nothing written | `replaces-page-blocks`, `replaces-page-text` |
| Any publication (`SitePageRules::whyNotPublish()`, asked by the publication guard) | refused; a due schedule stays scheduled and is reported by the sweep | `site_page_document_replaces_blocks`, `site_page_document_replaces_text` |
| Any publication of an emptied document over blocks that were moved, or where the site last showed a document | refused: the old blocks would come back unasked | `site_page_document_empty_over_blocks` |
| The editor's page | a warning in place of the editor; held only in another language than the main one, a warning over the editor | — |

Not held: a page out with a document, or taken down after one; a text with nothing a visitor sees; a language that is not
out itself and only shows the main language's text, or its blocks once they are moved there; a `body` in a storage without
`content_mode`. An empty document over blocks that were never moved is no document and does not hold the page back; over a
text it is refused.

A person has two ways on, both on the editor's page: «Убрать черновик документа» and «Перевести»
(`DatabaseDocumentPorts::translateBlocks()`), which writes a draft and publishes nothing. There is no «publish and replace
the text anyway»; a person who does not need the text empties the «Текст» field in the page card.

Each language is held, moved and published apart. A move writes the language's document and nothing else: `content_mode`,
the blocks and the text stay in the record as they were, so a language with blocks of its own, or with none and the main
language's shown, keeps showing them. The site, the search and the editor take the language's document first and the
content form only without one. `SitePageBlocksGuard::moved()` remembers the move in a receipt
(`larena_storage_document_port_receipts`, intent `blocks.moved` or `text.moved`, the content's SHA-256, the language, no
client key, so the sweep keeps it). Content changed after the move is held again.

A publication from the editor takes down a live language it has no document for only when that language shows nothing of its
own: blocks or text on the site stay there at the revision they had. A SitePack
carries the moves: a page's record line has `moved: [{locale, kind, sha256}]` for the content its site lets go out under
the document, moved here or already shown with it (`SitePageBlocksGuard::marks()`). An import takes a mark over only when
the hash is that of the content the same line brings (`carried()`), and no other write sets one. A page with a document over
its own content and no such mark (a pack made before the marks, or a mark of another content) stays a draft: the plan and the
finished run name the page, the language and the reason in their warnings (`site_page_document_replaces_blocks`,
`site_page_document_replaces_text`). A database backup holds the receipts like every other table.

`SitePageBlocksTranslation` moves what the site shows of the HTML: paragraphs, headings 2–4, lists, quotes, code, tables
with a heading row or column, bold, italic, inline code, strikethrough, links and line breaks. It moves nothing at all, and
says why, for a picture, embedded code, more than words in a table cell, heading cells elsewhere in a table, a link or
marks in a code block, a part with no place in the editor, more than 200 nodes, or when the words of the result differ
from the words the site shows. Markup the site itself does not show (colours, underline, a first-level heading's level,
an address its link rule refuses) is not in the draft either; it stays in the record.

## Whose records: the site, and a package's own schemas

`Sites\SchemaSites` answers whether an actor reaches a schema's records, wherever
they are read or written (`VersionedStorage`, the record search, the schemas'
screens, the registry operations, REST):

1. a schema a package registered itself (`StoragePackageSchemas`) has no site and
   takes the rights the package names, see below;
2. a schema with a storage is of the storage's site, else of the one site its
   roles are bound in; in an installation of one site every other schema is of
   that site;
3. any other schema is for one who works in every site.

Where a person works is larena/access's answer
(`Larena\Access\Contracts\WorkingSite`, asked through `Sites\WorkingSites`).
A schema or a record of another site is refused as one that is not there.
A publication asks of both the schema and the site it is published in, also when
a package calls `PublicationLifecycle` itself; the scheduled sweep carries out
what was allowed when it was scheduled.

`Sites\OperationSites::TARGETS` lists what each registry operation names of a
site. The list is closed: an operation added to `operations.yaml` is refused, and
the test fails, until it is on the list.

A package names the rights of its own schema in its service provider:

```php
$this->callAfterResolving(
    \Larena\Storage\PackageSchemas\PackageSchemaRights::class,
    static fn ($rights) => $rights->declare(
        'larena/example',
        'example.client',
        read: 'example.clients.read',
        create: 'example.client.create',
        change: 'example.client.change',
        archive: null, // the archive and the restore: not named
    ),
);
```

Storage asks both: its own right (`storage.record.*`) and the named one. A right
that is not named leaves the action to one who works in every site; others are
refused with `storage_package_schema_rights_undeclared`, in words on the admin's
screens of the schema. The page documents
(`content.block_document`) are one schema of every site: their service asks the
site by the document.

A package that transfers records into its own schema and has some without a
`required_on_create` value names the console command that does it, by its full
name:

```php
$this->callAfterResolving(
    \Larena\Storage\PackageSchemas\PackageSchemaTransfers::class,
    static fn ($transfers) => $transfers->declare('larena/example', 'example.client', 'example:clients:transfer'),
);
```

`VersionedStorage::importRecord()` takes such a record only while that command is
the outermost one of a console process. Called from another command, a queue
worker or a request, it is refused as any other write. In a PHPUnit test Laravel
sends no command events by itself: use the trait
`Illuminate\Foundation\Testing\WithConsoleEvents`.
