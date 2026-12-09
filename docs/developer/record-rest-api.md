# Storage Records over REST: Create, Read, Update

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
`tests/Integration/RecordRestFieldClearTest.php`.

Addresses on the token API: `/api/v1/token/admin/storage/…` with the header
`Authorization: Bearer <token>`. The same operations answer an administrator's
session under `/api/v1/admin/storage/…`.

## What the Subject Needs

A token of the channel `rest` that lists the operations `storage.record.create`,
`storage.record.read`, `storage.record.update`, and a role in Access with the
same rights. The right is one for all the records of the site; narrowing it to a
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

## Idempotency (Create and Update)

- The header `Idempotency-Key` is required for POST and PUT: 8–200 characters,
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
- A read (GET) needs no key.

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

An update replaces the record's values as a whole. There is no partial update
(PATCH). The one exception: an encrypted field that is not sent keeps its value
(see «Encrypted Fields»).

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

What the rule does not change:

- **An update still replaces the values as a whole.** A field whose pair is not
  sent loses its value too, exactly as before. Sending the field empty says the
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
  (`storage.record.create`, `storage.record.update`, on any transport). Code that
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

| What is sent for an encrypted field | Update | Create |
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
- 404: `storage_schema_unknown`, `storage_record_unknown` (a record of another
  schema among them).
- 409: `storage_record_revision_conflict`, `storage_record_owner_conflict` (the
  owner ref is taken), `storage_record_schema_not_current` (a schema version
  that does not exist among them), `idempotency_key_conflict`,
  `idempotency_request_in_progress`, `idempotency_outcome_unknown`; a refusal of
  the site's data rules (a plan's limit, the storage of a removed addon) is 409
  with the rule's own code or `storage_data_write_refused`.
- 409 `storage_record_space_archived` — a write of a page into an archived
  space (a create, an update, clearing a field among them): the record is
  written again once the space is restored.
- 422: `storage_record_reason_required`, `storage_record_reason_invalid`,
  `storage_record_required_field_missing`, `storage_record_unknown_field`,
  `storage_record_field_invalid`, `storage_record_values_invalid`,
  `storage_record_encrypted_envelope_rejected`, `storage_field_reveal_invalid`,
  `request_invalid` (an empty `values` list among them),
  `request_validation_failed` (a request outside the declared schema, or a
  missing or unfit `Idempotency-Key`; the paths are in `details.violations`).
- 429: `rate_limit_exceeded` (a write: 120 requests a minute, a read: 240), with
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
2. An update replaces the values as a whole: a plain field that is not sent
   loses its value. Read the record first, then send the full set — the signs
   of the encrypted fields may go back as they came.
3. To clear a field, send it with `null`, `""` or `[]` (see «Clearing a Field»).
   A required field cannot be cleared; an empty `values` list is refused.
4. Translations of localized fields are neither read nor written by these
   operations: an update carries them to the new version as they are.
5. Archive, restore, removal, a list and a search, the history and «make
   primary» are not in these three operations.
6. Outside the `local` and `testing` environments the token address depends on
   `larena/rest` opening it there (its list of allowed environments).
