# Storage Records over REST: Create, Read, Update, Patch, List, History, Archive

A developer note for a client of the record API: an outside system that keeps
its records in schemas of its own package and reaches them as an account, by a
token (the Larena registration server and its «Clients» are the first one). The
declared contract is `api.yaml`; this note says how the whole answer looks on
the wire, REST's envelope and refusals included, and what a client has to take
into account.

Read from the code: `api.yaml`, `src/Compatibility/Rest/RecordApiHandlers.php`,
`src/Runtime/RecordOperationHandlers.php`, and in `larena/rest`
`src/Http/RestEnvelopeFactory.php`, `src/Runtime/AdminApiGateway.php`,
`src/Runtime/RequestSchemaValidator.php`,
`src/Persistence/PersistentIdempotencyStore.php`. Tests:
`tests/Integration/RecordRestApiTest.php`,
`tests/Integration/RecordRestFieldClearTest.php`,
`tests/Integration/RecordRestPatchTest.php` (PATCH),
`tests/Integration/RecordRestRecordsScreenTest.php` (list, history, archive,
restore), `tests/Integration/RecordHistoryValuesTest.php` (what a history gives to
whom), `tests/Integration/RecordRestListInBodyTest.php` (the list by POST).

Addresses on the token API: `/api/v1/token/admin/storage/…` with the header
`Authorization: Bearer <token>`. The same operations answer an administrator's
session under `/api/v1/admin/storage/…`.

## What the Subject Needs

A token of the channel `rest` that lists the operations it calls, and a role in
Access with the rights each of them needs:

| Operation (token list) | Endpoint | Rights in Access |
| --- | --- | --- |
| `storage.record.create` | POST `/records` | `storage.record.create` |
| `storage.record.read` | GET `/record` | `storage.record.read` |
| `storage.record.update` | PUT `/records/{record_id}` | `storage.record.update` |
| `storage.record.update` (the same as PUT) | PATCH `/records/{record_id}` | `storage.record.update` |
| `storage.record.list` | GET `/records` | `storage.record.list` and `storage.record.read` |
| `storage.record.list` (the same as GET) | POST `/records/query` | `storage.record.list` and `storage.record.read` |
| `storage.record.history` | GET `/records/{record_id}/history` | `storage.record.history.read` |
| `storage.record.archive` | POST `/records/{record_id}/archive` | `storage.record.delete` (critical) |
| `storage.record.unarchive` | POST `/records/{record_id}/restore` | `storage.record.restore` (critical) |

Archive and restore need critical rights: a role that holds only the high ones
(create, read, update, list, history) reads the archive but cannot move a
record into it or out of it. The right is one for all the records of the site; narrowing it to a
package's schemas is a later block. The subject is a service one
(`service:<name>`) or a person; Audit names the token's subject.

## The Envelope of Every Answer

Every answer, a success and a refusal alike, is an object of three parts:

```json
{"data": {}, "error": null,
 "meta": {"request_id": "…", "operation": "storage.record.create",
          "rate_limit_remaining": 118, "rate_limit_reset_at": "…",
          "idempotent_replay": false}}
```

- Success: the payload is in `data` (the record is `data.record`), `error` is
  null.
- Refusal: `data` is null, `error` is `{code, message, details}`; `details` is
  an object (an empty `{}` or `{"violations": […]}`).
- `meta.idempotent_replay` is there only in a successful answer: `true` says the
  answer repeats an earlier one under the same key, and nothing was written a
  second time.
- The response header `Cache-Control: no-store, private`; with a 429, also
  `Retry-After` (seconds).

### Refusals of the Token Check Have Another Shape

The refusals of the token check itself — 401 `token_required`, 401
`token_invalid`, 403 `token_scope_denied`, 403 `token_operation_not_allowed`,
403 `token_assurance_insufficient` — come from `larena/auth` in another shape,
`{"status": "error", "error": {"code": "…", "message": "…"}}`, without `data`
and `meta`, with the header `WWW-Authenticate: Bearer`. A client has to read
both shapes.

> This shape will be brought to the common envelope by a separate change of
> `larena/auth`.

## Idempotency (Create, Update, Archive, Restore)

- The header `Idempotency-Key` is required for POST, PUT and PATCH (but not for
  the list by POST `/records/query`, which is a read): 8–200 characters,
  the first a letter or a digit, then letters, digits and `. _ : -`.
- No header, or one out of form: 422 `request_validation_failed`, with
  `idempotency_key_required` or `idempotency_key_invalid` at the path
  `headers.Idempotency-Key` in `error.details.violations`.
- A key lives 24 hours (86400 s) within «subject + operation + key».
- The same key and the same request: the same answer, `meta.idempotent_replay:
  true`, no second record and no second Audit event.
- The same key and another request: 409 `idempotency_key_conflict`.
- The same key while the first request still runs: 409
  `idempotency_request_in_progress` (repeat later).
- The outcome of the first request could not be confirmed: 409
  `idempotency_outcome_unknown` (an operator has to reconcile; do not repeat
  blindly under a new key).
- A read (GET, POST `/records/query`) needs no key.

## Create — POST /api/v1/token/admin/storage/records → 201

```json
{"schema_id": "server_registration.client", "owner_ref": "client:cli_1",
 "values": [{"key": "name", "value": "Acme"}, {"key": "email", "value": "office@acme.test"}],
 "reason": "Signed the contract"}
```

```json
{"data": {"record": {"schema_id": "server_registration.client", "record_id": "record-<32 hex>",
  "revision": 1, "owner_ref": "client:cli_1", "updated_at": "2026-12-08T10:15:00+00:00"}},
 "error": null, "meta": {}}
```

`schema_version` is optional (the schema's current version without it). `reason`
(1–500 characters) is optional at a create even in a schema whose changes need a
reason.

## Read — GET /api/v1/token/admin/storage/record → 200

`?schema_id=…&owner_ref=…` or `?schema_id=…&record_id=…`: exactly one of the two
names the record.

```json
{"data": {"record": {"schema_id": "server_registration.client", "schema_version": 1,
  "record_id": "record-…", "revision": 1, "owner_ref": "client:cli_1", "archived": false,
  "updated_at": "2026-12-08T10:15:00+00:00", "updated_by": "service:registration",
  "values": [{"key": "email", "value": "office@acme.test"}, {"key": "name", "value": "Acme"}]}},
 "error": null, "meta": {}}
```

`values` are ordered by key and hold only the fields that have a value (an
empty list for a record without values); an encrypted field is there as its
sign, never as ciphertext (see «Encrypted Fields»).
`updated_at` is ISO 8601 with the offset, `updated_by` the subject that wrote
the current version. An archived record reads the same way, with `archived:
true`.

## Update — PUT /api/v1/token/admin/storage/records/{record_id} → 200

```json
{"schema_id": "server_registration.client", "expected_revision": 1,
 "values": [{"key": "name", "value": "Acme Ltd"}], "reason": "Renamed"}
```

```json
{"data": {"record": {"schema_id": "server_registration.client", "record_id": "record-…",
  "revision": 2, "owner_ref": "client:cli_1", "updated_at": "…"}},
 "error": null, "meta": {}}
```

> **PUT replaces everything.** The values sent are the next version's values
> as a whole: a plain field whose pair is not sent **loses its value**. A form
> or a cabinet that shows only some of the fields must not use PUT — it would
> clear the fields it does not show. Use PATCH (below), which changes only the
> fields sent.

> **Records with `document` or `blocks` fields.** A PUT **clears** what these
> two fields hold. Update such records with PATCH, which keeps the fields that
> are not sent.

The one exception: an encrypted field that is not sent keeps its value (see
«Encrypted Fields»).

## Patch — PATCH /api/v1/token/admin/storage/records/{record_id} → 200

```json
{"schema_id": "server_registration.client", "expected_revision": 2,
 "values": [{"key": "email", "value": "billing@acme.test"}], "reason": "New address"}
```

The answer is the one of PUT (the next revision and its time). Only the fields
sent change; every other field keeps the value of the revision read:

- **A field sent replaces its value as a whole.** A list is replaced by the list
  sent — `["c"]` over `["a", "b"]` stores `["c"]`; nothing is merged inside a
  value.
- **`null`, `""` or `[]` clears the field** (see «Clearing a Field»). A required
  field cannot be cleared: 422 `storage_record_required_field_missing`.
- **`values` must name at least one field**: an empty list is 422
  `request_invalid` (`body.values`: `values_empty`) — nothing to change.
- **A field the schema has not** is 422 `storage_record_unknown_field`; every
  refused field is named at once in `details.violations`, as for PUT.
- **`expected_revision` and `reason`** work as in PUT: a stale revision is 409
  `storage_record_revision_conflict` (read again and repeat), a schema whose
  changes need a reason refuses a PATCH without one.
- **Encrypted fields**: one that is not sent, or is sent back as its sign, keeps
  its value; a plaintext replaces it (sealed by Storage); an envelope is
  refused (see «Encrypted Fields»).
- **Translations** of localized fields are carried to the new version as they
  are, as in PUT.
- A stored value of a field the schema version no longer has is not carried
  (it would be refused as an unknown field).

PATCH is the same operation as PUT under another method: the same right
(`storage.record.update`), the same Audit event (`storage.record.updated`,
with the reason), the same `Idempotency-Key` rules, the same limits for a
person limited to spaces. A token that reaches PUT reaches PATCH: the token's
list names the access operation `storage.record.update` for both. The REST
operation is `storage.record.patch` (`meta.operation`).

## List — GET /api/v1/token/admin/storage/records → 200

> **The address is kept in web server logs.** To search for a person — a name,
> an e-mail, a phone, an ИНН — ask by POST `/records/query` with the conditions
> in the body (see «The Same List with Its Conditions in the Body»). The GET
> stays for compatibility.

`?schema_id=…` and, all optional: `state` (`active` — the default, `archived` —
the archive alone, `all`), `search` (a part of the text, any case, 1–200
characters), `search_fields` (comma-separated string or text fields, at most
8; without it, every string and text field of the schema that is not
encrypted — a schema with more than 8 such fields asks for them:
`storage_record_search_fields_required`), `sort` (up to three keys
`field[:asc|:desc]`, comma-separated; a field of the schema or `_created_at`;
the record id breaks ties), `page` (from 1) and `limit` (1–100, 20 by default),
`ref_field` with `ref_record` (only the records whose record@1 field
`ref_field` of this schema names the record `ref_record`, `record-<32 hex>`:
the legal entities of a client by
`?schema_id=server_registration.legal_entity&ref_field=client&ref_record=record-…`;
sent both or neither; with the other parameters as usual, an equality on the
field's indexed column of the list table; several records at once by
`ref_records`, see below), `filter_field` with `filter_value`
and `also_record_ids` (see below).

### Several references at once — `ref_records`

`ref_records` in the place of `ref_record`: the records whose field `ref_field`
names any of 1–100 records, sent as `ref_records[]=…` once per id (an id named
twice counts once). The answer then carries `ref_counts`: for each id, in the
order asked, how many of the matched records name it — on every page, not only
this one — and 0 for one named by none. So a page of clients reads what it shows
of their legal entities in two requests, however many clients it holds:

```
GET …?schema_id=server_registration.legal_entity&ref_field=client&ref_records[]=record-…a&ref_records[]=record-…b
    &filter_field=main&filter_value=true&limit=100        the main legal entity of each client
GET …?schema_id=server_registration.legal_entity&ref_field=client&ref_records[]=record-…a&ref_records[]=record-…b
    &limit=1                                              how many legal entities each client has
→ 200 {"data": {"records": […], "page": 1, "limit": 1, "total": 3, "total_exact": true, "has_more": true,
        "ref_counts": [{"ref_record": "record-…a", "total": 3}, {"ref_record": "record-…b", "total": 0}]}, …}
```

The counts hold the list's other conditions (`state`, `filter_field`, `search`,
`also_record_ids`, a person's spaces), hence the second request without the
filter; they add up to `total`, which is exact here. If more than `limit` records
match (a client with two main ones), `has_more` says so: read the next page.
An id the caller may not see, or of no record, counts 0 like one nobody names.

No list of record ids, or `ref_records` sent beside `ref_record`, is 422
`storage_record_list_invalid` at `query.ref_records` (code
`storage_record_search_reference_records_invalid`); without `ref_field` it is
refused at `query.ref_field`. An empty set or more than 100 ids fails the
declared request (422 `request_validation_failed`). The rights come first, as
for every filter.

### Filter by a field — `filter_field` and `filter_value`

Only the records whose field `filter_field` of this schema equals
`filter_value`: the clients with an ИНН by
`?schema_id=server_registration.client&filter_field=inn&filter_value=7707083893`.
One field, equality only, sent both or neither (1–1000 characters, not blank).
The value is normalized by the field's type as a write normalizes it, so it is
found however it was typed: an ИНН (`ru.inn`) by its digits — `77 07-083 893`
finds `7707083893`; an integer, a number, a date or a boolean as their text
(`42`, `12.5`, `2026-12-19`, `true`). It goes with every other parameter: with
`ref_field` (both must hold), `search`, `state`, `sort`, `page` and `limit`,
and `total` counts the filtered records. It is the filter of the admin's lists
(the same normalization and the same SQL equality on the field's column of the
list table), not a pass over the records.

The fields that filter are those of the admin's lists: string, text, integer,
number, percent, date, datetime, boolean, choice, choices, user, file,
relation, record, lookup, color, phone, url, email and `ru.inn`. Other types
(a link, formatted text, blocks, a requisites block) are refused, and so is a
field encrypted on its own (its value is stored sealed: there is nothing to
compare). A list answers every field that is not encrypted, so a filter tells
the caller nothing the page does not show.

```
GET /api/v1/token/admin/storage/records?schema_id=server_registration.client&filter_field=inn&filter_value=7707083893
→ 200 {"data": {"records": [{"record_id": "record-…", "values": [{"key": "name", "value": "Acme"},
        {"key": "inn", "value": "7707083893"}], …}], "page": 1, "limit": 20, "total": 1, "total_exact": true,
        "has_more": false}, "error": null, "meta": {}}

GET …&filter_field=inn&filter_value=7707083890            (a wrong control digit)
→ 422 {"data": null, "error": {"code": "storage_record_list_invalid", …,
        "details": {"violations": [{"path": "query.filter_value", "code": "storage_record_list_filter_value_invalid"}]}}}

GET …&filter_field=tax_id&filter_value=7707083893         (no such field in the schema)
→ 422 … {"path": "query.filter_field", "code": "storage_record_list_filter_field_invalid"}
```

An ИНН no record holds is an empty page (`total: 0`), not a refusal. A person
limited to spaces finds the value among the records of their area only: a
record outside it with the same value is neither in the page nor in `total`,
so an ИНН held only outside the area answers as one nobody has.

`filter_field` may name a record@1 field too (an equality on its record id),
but not the field `ref_field` names in the same request: that is 422
`storage_record_list_invalid` at `query.ref_field` (code
`storage_record_search_reference_field_invalid`) — send one of the two.

### Search or a set of records — `also_record_ids`

The records of a set of ids join the search's matches: the page holds the
records whose text matches `search` **or** whose id is in `also_record_ids`.
A client of the registration server is found by its name, or by ids the caller
found elsewhere (by the ИНН of its legal entities, its contacts, its e-mail):

```
GET /api/v1/token/admin/storage/records?schema_id=server_registration.client&search=7707083893&search_fields=name
    &also_record_ids[]=record-11111111111111111111111111118071&also_record_ids[]=record-…
```

A list of 1–200 record ids (`record-<32 hex>`), sent as `also_record_ids[]=…`
once per id; an id named twice, or one the text matches as well, is listed
once. It is one condition in SQL — `(the search's LIKEs OR record_id IN (…))` —
so `total`, `page` and `has_more` count the union. Without `search` the list
holds the records of the set alone. Every other condition holds for the union:
`state`, `ref_field`, `filter_field` (both must hold), and a person's spaces.

An id the list does not hold — of another schema, of no record, or of a record
outside the caller's spaces — is neither in the page nor in `total`: a set of
such ids answers as ids nobody has, so the answer does not tell a record the
caller may not see from one that does not exist.

A set that is no list of 1–200 record ids (201 ids counted as sent, a value
that is no record id) is 422 `storage_record_list_invalid` at
`query.also_record_ids` (code `storage_record_search_also_record_ids_invalid`);
a single value not sent as a list, or an id over 64 characters, fails the
declared request (422 `request_validation_failed`). The rights come first: a
caller the list refuses is refused the same with any set.

```json
{"data": {"records": [{"schema_id": "server_registration.client", "schema_version": 1,
   "record_id": "record-…", "revision": 2, "owner_ref": "client:cli_1", "archived": true,
   "updated_at": "…", "updated_by": "service:registration",
   "values": [{"key": "name", "value": "Acme"}]}],
  "page": 1, "limit": 20, "total": 1, "total_exact": true, "has_more": false},
 "error": null, "meta": {}}
```

Each record is what a read answers (an encrypted field as its sign; there is no
`reveal` in a list). `total` is exact up to a threshold and the database's
estimate above it (`total_exact: false`). A page reaches the first 10 000
records. The list reads the schema's list table (the one the admin's lists
read); while that table of a large schema is being built the list answers 409
`storage_record_search_not_ready` — repeat a little later. A refused query is
422 with the parameter in `details.violations`: `storage_record_list_invalid`
at `query.search`, `query.search_fields` (not a string or text field, or one the
schema has not), `query.sort` (a field the schema has not), `query.page` (past
the first 10 000 records), `query.ref_field` (no record@1 field of the schema, or
sent without `ref_record`; code `storage_record_search_reference_field_invalid`)
or `query.ref_record` (no record id, or sent without `ref_field`; code
`storage_record_search_reference_record_invalid`), `query.filter_field` (no
field of the schema, or sent without `filter_value`: code
`storage_record_list_filter_field_invalid`; a field whose type takes no
equality filter: `storage_record_list_filter_field_unsupported`) or
`query.filter_value` (a value the field's type refuses, such as no ИНН — not 10
or 12 digits, or a wrong control digit — a blank one, or one sent without
`filter_field`: code `storage_record_list_filter_value_invalid`) or
`query.also_record_ids` (no list of 1–200 record ids: code
`storage_record_search_also_record_ids_invalid`). The rights
come first: a caller the list refuses is refused the same with any filter, so a
filter tells nothing about a schema the caller may not list;
`storage_field_encrypted_search_unsupported` at `query.search_fields` for an
encrypted field, `storage_field_encrypted_filter_unsupported` at
`query.filter_field` for an encrypted one.

### The Same List with Its Conditions in the Body — POST /api/v1/token/admin/storage/records/query → 200

```json
{"schema_id": "server_registration.client", "filter_field": "inn", "filter_value": "7707083893",
 "sort": "name", "page": 1, "limit": 20}
```

The parameters are those of the GET, by the same names and with the same
meaning: `search_fields` and `sort` are comma-separated strings, `ref_records`
and `also_record_ids` are JSON lists, `page` and `limit` are numbers (or their
digits as a string). The answer, the pages, the rights, a person's sites and
spaces, and the refusals are the GET's too; both are counted under one rate
limit. It is a read: nothing changes and no `Idempotency-Key` is needed. What
differs:

- a refused condition is named at `body.<parameter>` (`body.filter_value`), not
  `query.<parameter>`;
- a condition sent in the address is refused, not read: 422
  `request_validation_failed`, `schema_unknown_property` at `query.<parameter>`;
  so is a field of the body the list has not, at `body.<field>`;
- a body that is no JSON object is 422 `request_json_invalid`, one over 64 KiB
  is 413 `request_body_too_large`;
- `meta.operation` is `storage.record.query`; a token that reaches the GET
  reaches this list;
- in an administrator's session (`/api/v1/admin/storage/records/query`) the
  header `X-CSRF-TOKEN` is required, as for every POST.

A condition's value is written neither to Audit nor to a refusal.

## History — GET /api/v1/token/admin/storage/records/{record_id}/history → 200

`?schema_id=…`, optional `before` (the revision the page starts below; the
answer's `before` continues it) and `limit` (1–100, 20 by default).

```json
{"data": {"versions": [
   {"revision": 3, "schema_version": 1, "operation": "restore", "archived": false,
    "created_at": "…", "created_by": "service:registration", "reason": "Came back",
    "changed": [], "values": [{"key": "name", "value": "Acme"}]},
   {"revision": 2, "schema_version": 1, "operation": "delete", "archived": true,
    "created_at": "…", "created_by": "user:7", "reason": null, "changed": [], "values": […]}],
  "before": 2},
 "error": null, "meta": {}}
```

Newest first; `before` is null after the oldest version kept (a storage may
keep a limited number of versions). `operation` is what wrote the version
(`create`, `update`, `delete` — archived, `restore`, …). Needs
`storage.record.history.read`; what a version carries depends on whether the
caller also reads the record (`storage.record.read`):

| Caller | `changed` | `reason` | `values` |
| --- | --- | --- | --- |
| a person who reads the record | yes | yes | yes |
| a service subject that reads the record | yes | yes | `[]` |
| anyone who does not read the record | yes | `null` | `[]` |

`changed` are the keys of the fields the version changed against the one before
it, sorted, names only; of the oldest version kept, every field with a value. An
encrypted field is named when its value changed, not when the same value was
encrypted again. A version that only archived or restored the record has `[]`.

`values` are the version's own values, in the schema version it was written for,
as a read answers them: an encrypted field is its sign, never its envelope. It is
always a list of pairs, empty when the caller is given none.

`reason` is why the version was written, as the caller gave it, `null` when
none was. It is not a column of the versions: Storage writes it to the version's
Audit event (`storage.record.created`, `.updated`, `.deleted`, `.restored`,
`.imported`) in the same transaction, and the history reads it from there, one
query for the page by the versions' correlation ids — the place the admin's
«История» reads it from. A reason is therefore `null` also where Audit keeps no
events in the site's database, or no longer keeps that event.

A `before` below 2 is 422 `storage_record_history_invalid` at `query.before`.

## Archive — POST /api/v1/token/admin/storage/records/{record_id}/archive → 200
## Restore — POST /api/v1/token/admin/storage/records/{record_id}/restore → 200

```json
{"schema_id": "server_registration.client", "expected_revision": 1, "reason": "Left us"}
```

```json
{"data": {"record": {"schema_id": "server_registration.client", "record_id": "record-…",
  "revision": 2, "owner_ref": "client:cli_1", "archived": true, "updated_at": "…"}},
 "error": null, "meta": {}}
```

The record's next version, with its values unchanged, written when its current
revision is still `expected_revision`; `reason` (1–500 characters) is required
and goes to the Audit event (`storage.record.deleted` / `.restored`) and so to
the history. Send an `Idempotency-Key`. Refused: 409
`storage_record_revision_conflict` (read again and repeat),
`storage_record_already_archived` (archive) or `storage_record_not_archived`
(restore), `storage_record_transition_unavailable` (a record of an admin storage,
which keeps its archive state in its own field: archive it in the admin's
Storage section); 422 `storage_record_reason_required` (a blank reason; a
missing one is `request_validation_failed` at `body.reason`),
`storage_record_reason_invalid`; 403 without `storage.record.delete` /
`storage.record.restore`.

## Clearing a Field

One rule for a create and an update, for a field of any type: a field sent with
**no value** is left out of the written version — the field is cleared. «No
value» is:

- `null`;
- an empty string `""`, and a string of blank characters only (spaces, tabs,
  line breaks: what a string type itself reads as empty);
- an empty list `[]`.

This is what the admin's record card does, so a record cleared over REST and one
cleared in the admin are stored alike. A cleared field is the same as a field
that was never filled: a read does not return its pair.

| Field | `null`, `""`, `[]` | Notes |
| --- | --- | --- |
| string, text | cleared | a blank string too; before this rule `""` was stored as an empty string |
| integer, number | cleared | `0` and `"0"` are values and are written |
| boolean | cleared | `false` is a value and is written |
| email, date, datetime | cleared | |
| choice | cleared | |
| choices | cleared | before this rule `[]` was stored as an empty list |
| file, record reference | cleared | the reference is dropped; the file or the record it named is not touched |
| encrypted field | cleared | the field is left out before anything is sealed; only an explicit empty value clears it, a pair left out keeps it |
| required field, any type | refused | 422 `storage_record_required_field_missing`, the field named in `details.violations` with `required_field_missing` |
| field the schema has not | refused | 422 `storage_record_unknown_field`, whatever the value |

## The schema's write rules

A schema may declare rules over its records' values (`create_only`,
`required_on_create`, `unique` on a field, `uniques`, `primary`, `target_same`
on a reference). Every write keeps them, whoever writes (the admin, this API, imports): the refusal is 422 with the
fields named in `details.violations`, never a value.

| Rule | Refusal | Notes |
| --- | --- | --- |
| `create_only` | 422 `storage_record_create_only` | set by the create; a PUT or PATCH that does not send the field keeps it; sending another value or none is refused |
| `required_on_create` | 422 `storage_record_required_on_create` | a new record has a value in the field; the value is replaced, never erased: a PUT or PATCH that does not send the field keeps it, one that sends it empty (`null`, `""`, spaces alone, `[]`) is refused. `false` and `0` are values. A record that has none (it was there before the rule) is changed as any other and stays without it until the field is filled |
| `unique`, `uniques` | 422 `storage_record_unique_taken` | one record holds a value (a set of values); a record without it holds none; an archived record holds its key unless the rule says `archived: frees`; of two writes at once one wins |
| `primary` | 422 `storage_record_primary_taken` | at most one main record per group; an archived record is no main one, so another may take its place, and then its restore is refused until it is sent without the mark or the group has no main record |
| a reference | 422 `storage_record_reference_target_unavailable` | asked when the value changes: the record must be in the target structure, in the same scope, not archived |
| `target_same` | 422 `storage_record_reference_target_foreign` | the target holds the same values in the fields named (a contact's legal entity is one of its own client) |
| an owner (a field named by a `target_same`) | 422 `storage_record_owner_archived` | while the record it names is archived the record takes no write but its archiving |

What the rule does not change:

- **A PUT still replaces the values as a whole.** A field whose pair is not
  sent loses its value too, exactly as before (a PATCH keeps it). Sending the field empty says the
  same thing on purpose; leaving a pair out by mistake still clears the field, so
  a client reads the record first and sends every field the next version keeps.
- **A record may be cleared of all its values.** In a schema with no required
  field, a write whose every field is sent with no value leaves the record
  without values: it stays, keeps its id and owner ref, and reads with
  `"values": []`. A create may write such a record too. With a required field in
  the schema the write is refused for that field, as above.
- **`values` must name at least one field.** An empty `values` list is still
  422 `request_invalid`: to clear a record, name its fields with no value.
- **A value that is not empty is checked by its type as before**: `"abc"` for a
  number is 422 with the type's code, not a clearing.
- **Translations of localized fields are not reached by these operations.** The
  values written here are the record's own (the main language); the translations
  of a localized field are neither read nor written, and an update carries them
  to the new version as they are. So clearing a field here clears its value in
  the main language only, and a translation in another language stays; there is
  no way over REST to clear one language or all of them.
- **Other writers.** The rule belongs to the record operations
  (`storage.record.create`, `storage.record.update` — PUT and PATCH — on any
  transport). Code that
  writes through `VersionedStorage` directly, a schema migration and a SitePack
  import read values as they did; versions already stored are not rewritten, so
  an older version may still hold an empty string or an empty list.

## Encrypted Fields

An encrypted field never travels as its ciphertext, in either direction.

**Read.** For each encrypted field of the record's schema the value is the
sign, an object in place of the value:

```json
{"key": "passport", "value": {"encrypted": true, "present": true}}
```

`present` says whether the field has a value. An encrypted field is always in
`values`, with `present: false` when it has none (unlike a plain field, which is
left out). No envelope, nonce, key id or ciphertext is answered.

**Plaintext.** `?reveal=passport,salary` (field keys, comma-separated, each
once, at most 50) answers the named fields in plaintext, the others as signs.
It needs `storage.workbench.record.decrypt` — the same right the admin's card
reveals with: critical, so a token with the short pass does not reach it, and
each reveal is audited (`storage.field.revealed`: the subject, the record, the
field keys; never a value). Without the right: 403 `access_denied`, nothing is
answered. A named field that is not an encrypted one: 422
`storage_field_reveal_invalid` (`query.reveal`). A revealed field without a
value stays the sign with `present: false`.

**Write.**

| What is sent for an encrypted field | Update (PUT, PATCH) | Create |
|---|---|---|
| nothing (the pair is left out) | the stored value is kept | no value |
| the sign, as read | the stored value is kept | no value |
| a plaintext | replaces the value (sealed by Storage) | sealed |
| `null`, `""`, `[]` | cleared (see «Clearing a Field») | no value |
| an encryption envelope (object or its JSON text) | 422 | 422 |

- So a record read and sent back keeps its secrets, and a client that does not
  know about a secret field cannot drop it. This is the one exception to «an
  update replaces the values as a whole»; plain fields are replaced as before.
- A sign means «do not change», whatever its `present` says: it is what the
  read told, not an order. Only `{"encrypted": true}` with an optional boolean
  `present` is a sign; any other object is refused (`request_validation_failed`
  or `storage_record_values_invalid`). A sign for a field that is not encrypted
  is 422 `storage_record_values_invalid` (`encrypted_sign_unexpected`); for a
  field the schema has not, `storage_record_unknown_field`.
- A required encrypted field needs a plaintext on create (a sign names no value:
  `storage_record_required_field_missing`).
- A value that is an encryption envelope is refused for any field, encrypted or
  not: 422 `storage_record_encrypted_envelope_rejected`
  (`body.values.<key>`: `encrypted_envelope_rejected`), nothing is written. It
  is told by the envelope's exact structure (its five members and nothing else,
  the format, the algorithm, the key id, the lengths), so a text that mentions
  an envelope, or a broken one, is written as a text.

## Refusals (`error.code`)

- 401: `token_required`, `token_invalid` (the shape of Auth, see above).
- 403: `access_denied` (no role; also a record outside the area of a person
  limited to spaces, and a `reveal` without the right), `token_scope_denied` (the operation is not in the token's
  list; the shape of Auth).
- 403 `storage_schema_readonly` — a create, an update (PUT, PATCH), an archive or
  a restore of a record of a schema whose admin screen only reads
  (`StorageSchemaScreens` `readonly`, T-040), whatever the caller's rights; reads
  and lists answer as before. The package writes such records itself.
  `readonly` is a property of the admin screen: without larena/admin no screen is
  declared, and REST writes are limited by the Access rights alone.
- 403 `storage_package_schema_rights_undeclared` — the package that owns the schema
  has not named the right this action takes (`PackageSchemaRights::declare()`,
  `docs/developer/runtime.md`): until it does, only a person who works in every
  site has it. With the right named and not held, `access_denied`.
- 404: `storage_schema_unknown`, `storage_record_unknown` (a record of another
  schema among them). A person who works in one site works with the records of
  that site: another site's schema or record is not there for them.
- 409 `storage_working_site_unavailable` — larena/access is older than this
  Storage and does not say where a person works (`Larena\Access\Contracts\WorkingSite`).
- 409 of the list, history, archive and restore: `storage_record_search_not_ready`,
  `storage_record_already_archived`, `storage_record_not_archived`,
  `storage_record_transition_unavailable`.
- 409: `storage_record_revision_conflict`, `storage_record_owner_conflict` (the
  owner ref is taken), `storage_record_schema_not_current` (a schema version
  that does not exist among them), `idempotency_key_conflict`,
  `idempotency_request_in_progress`, `idempotency_outcome_unknown`; a refusal of
  the site's data rules (a plan's limit, the storage of a removed addon) is 409
  with the rule's own code or `storage_data_write_refused`.
- 409 `storage_record_space_archived` — a write of a page into an archived
  space (a create, an update, clearing a field among them): the record is
  written again once the space is restored.
- 409 `storage_record_archived` — a change of an archived record (an update, a
  partial update, clearing a field among them): an archived record takes no
  change in any schema; only `unarchive` writes it, and it is changed again
  once restored.
- 503 `storage_record_busy` — another change holds the record or one it names
  (POST, PUT, PATCH, archive, unarchive): nothing is written. Send the same
  request again, with the same `Idempotency-Key`. A stale revision is still 409.
- 503 `database_busy` — the same of what is not a record (the counter of
  requests, a row of another package): nothing is written, send it again with the
  same key. On MySQL and MariaDB each lock is waited for 5 seconds at most.
- 422: `storage_record_reason_required`, `storage_record_reason_invalid`,
  `storage_record_required_field_missing`, `storage_record_unknown_field`,
  `storage_record_field_invalid`, `storage_record_values_invalid`,
  `storage_record_encrypted_envelope_rejected`, `storage_field_reveal_invalid`,
  `request_invalid` (an empty `values` list among them),
  `storage_record_list_invalid`, `storage_record_search_fields_required`,
  `storage_field_encrypted_search_unsupported`, `storage_record_history_invalid`
  (the parameter in `details.violations`),
  `request_validation_failed` (a request outside the declared schema, or a
  missing or unfit `Idempotency-Key`; the paths are in `details.violations`).
- 413: `request_body_too_large` — the conditions of POST `/records/query` over 64 KiB.
- 429: `rate_limit_exceeded` (a write: 120 requests a minute, a read: 240; the
  list by GET and by POST is one count), with
  the header `Retry-After`.
- 500: `internal_error` — any other failure; the cause is not told.

`error.message` is a fixed general text (for Storage's refusals it does not name
the cause): tell refusals apart by `error.code` and `details.violations`.

## A 422 Names the Fields, All at Once

```json
{"data": null, "error": {"code": "storage_record_unknown_field", "message": "…",
  "details": {"violations": [
    {"code": "unknown_field", "path": "body.values.phone", "message": "The value was rejected."},
    {"code": "required_field_missing", "path": "body.values.name", "message": "The value was rejected."},
    {"code": "property_email_invalid", "path": "body.values.email", "message": "The value was rejected."}
  ]}},
 "meta": {"request_id": "…", "operation": "storage.record.create",
          "rate_limit_remaining": 118, "rate_limit_reset_at": "…"}}
```

- `path` is `body.values.<field key>` (the key, not the place in the list).
- `code` of a violation is the rule: `unknown_field`, `required_field_missing`,
  `field_duplicate` (a field named twice; `error.code` is then
  `storage_record_values_invalid`); for a value its type refuses, the type's own
  code (`property_email_invalid`, `property_string_max_length`, …) or
  `field_invalid`.
- Order: the fields the schema has not, then the schema's fields in their order.
  `error.code` is the first violation's, so read `details.violations`. The
  message is fixed; the value of a field is never returned.

## What a Client Has to Take into Account

1. Values are a list of pairs `[{key, value}]`, not an object; each pair needs
   both `key` and `value`. A value is a string, a number, a boolean, null or a
   list of those; the only object is the sign of an encrypted field. On a read
   any other structured value comes as its JSON text.
2. PUT replaces the values as a whole: a plain field that is not sent loses
   its value. To change some fields, send PATCH with those fields only; with
   PUT, read the record first and send the full set — the signs of the
   encrypted fields may go back as they came.
3. To clear a field, send it with `null`, `""` or `[]` (see «Clearing a Field»).
   A required field cannot be cleared; an empty `values` list is refused.
4. Translations of localized fields are neither read nor written by these
   operations: an update carries them to the new version as they are.
5. A list (with the archive), the history with reasons, archive and restore
   are their own operations (see above); removal and «make primary» are not
   offered over REST. Archive and restore need critical rights.
6. Outside the `local` and `testing` environments the token address depends on
   `larena/rest` opening it there (its list of allowed environments).
