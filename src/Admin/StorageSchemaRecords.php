<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Illuminate\Contracts\Translation\Translator;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Access\Runtime\ShownRight;
use Larena\Storage\Contracts\StorageRecordSearch;
use Larena\Storage\Contracts\StorageRecordSearchPage;
use Larena\Storage\Contracts\StorageRecordSearchQuery;
use Larena\Storage\Contracts\StorageRecordVersion;
use Larena\Storage\Contracts\StorageSchemaVersion;
use Larena\Storage\Contracts\StorageSchemaVersionRef;
use Larena\Storage\Contracts\StorageWorkbenchStructure;
use Larena\Storage\Contracts\StorageWriteResult;
use Larena\Storage\Contracts\VersionedStorage;
use Larena\Storage\Encryption\StorageEncryptionPolicy;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\PackageSchemas\PackageSchemaRights;
use Larena\Storage\PackageSchemas\ShortTokenSchemas;
use Larena\Storage\Runtime\RecordWriteRules;
use Larena\Storage\Runtime\StorageTransaction;
use stdClass;
use Throwable;

/**
 * The records of a schema a package declares ({@see StorageSchemaScreens}) as the admin's list and card read and write
 * them: through VersionedStorage and StorageRecordSearch, with Storage's own rights (storage.record.list, .read,
 * .create, .update, .delete). The schema reads as a StorageWorkbenchStructure of its declared fields, so the lists'
 * saved views and column settings ({@see DataviewListPreferences}) keep it as they keep a workbench storage.
 */
final readonly class StorageSchemaRecords
{
    /** The operations that write a record: none is offered or done on the schema of a `readonly` screen (T-040). */
    private const WRITES = ['storage.record.create', 'storage.record.update', 'storage.record.delete', 'storage.record.restore'];

    /** Refusals of what is asked from the card of another record (`related`, Z-056). */
    public const OWNER_UNKNOWN = 'storage_schema_related_owner_unknown';
    public const OWNER_ARCHIVED = 'storage_schema_related_owner_archived';
    public const RELATION_FOREIGN = 'storage_schema_related_foreign';
    public const RELATION_UNOFFERED = 'storage_schema_related_not_offered';

    public function __construct(
        private StorageSchemaScreens $screens,
        private VersionedStorage $storage,
        private StorageRecordSearch $search,
        private ActorOperationAuthorizer $authorizer,
        private ?Translator $translator = null,
        // Through another server's short token only the schemas their packages opened are listed and offered (T-039).
        private ShortTokenSchemas $shortTokenSchemas = new ShortTokenSchemas(),
    ) {
    }

    public function declared(string $schemaId): bool
    {
        return $this->screens->declared($schemaId);
    }

    /** @return list<string> the declared schema ids */
    public function schemaIds(): array
    {
        return $this->screens->schemaIds();
    }

    /** The schema's screen only reads (`readonly`, T-040): its records are written by nobody here. */
    public function readonly(string $schemaId): bool
    {
        return $this->screens->readonly($schemaId);
    }

    /**
     * The order a related list of a card gives this schema's records while the person sorts nothing (T-040): the `sort`
     * of the first declared related list of this schema whose pointing field the list is filtered by. Null when none.
     * StorageRejected storage_schema_screen_related_sort_invalid when its field is not one of the schema's.
     *
     * @param list<string> $filtered the fields the list is filtered by
     * @return array{field:string,direction:string}|null
     */
    public function relatedOrder(string $schemaId, array $filtered): ?array
    {
        foreach ($this->screens->schemaIds() as $parent) {
            foreach ($this->screens->screen($parent)['related'] ?? [] as $related) {
                if ($related['schema_id'] !== $schemaId || !is_string($related['sort'] ?? null) || !in_array($related['field'], $filtered, true)) {
                    continue;
                }
                [$field, $direction] = explode(':', $related['sort'], 2);
                $known = array_map(static fn (array $definition): string => (string) $definition['key'], $this->schema($schemaId)->fields);
                if ($field !== '_created_at' && !in_array($field, $known, true)) {
                    throw new StorageRejected('storage_schema_screen_related_sort_invalid');
                }

                return ['field' => $field, 'direction' => $direction];
            }
        }

        return null;
    }

    /**
     * The related list a card of $ownerSchema shows under this group key (StorageSchemaPropertyViewPort::relatedGroupKey()),
     * as declared; null when it declares none such.
     *
     * @return array{schema_id:string,field:string,label?:string,sort?:string,create?:bool,actions?:list<string>}|null
     */
    public function related(string $ownerSchema, string $group): ?array
    {
        foreach ($this->screens->screen($ownerSchema)['related'] ?? [] as $related) {
            if ($this->declared($related['schema_id']) && StorageSchemaPropertyViewPort::relatedGroupKey($related['schema_id'], $related['field']) === $group) {
                return $related;
            }
        }

        return null;
    }

    /**
     * The card a list or a create is asked from (`related` of the payload: {collection, group, record_id}), checked anew
     * each time: the owner's schema declares this related list of $schemaId and the person reads the owner now.
     *
     * @return array{answer:string,reason:string,message:string}|array{related:array<string,mixed>,owner:StorageRecordVersion}
     */
    public function relatedTo(string $schemaId, mixed $sent, string $actor): array
    {
        $collection = is_array($sent) ? ($sent['collection'] ?? null) : null;
        $group = is_array($sent) ? ($sent['group'] ?? null) : null;
        $recordId = is_array($sent) ? ($sent['record_id'] ?? null) : null;
        if (!is_string($collection) || !is_string($group) || !is_string($recordId) || preg_match('/\Arecord-[0-9a-f]{32}\z/', $recordId) !== 1) {
            return $this->relatedRefusal(self::OWNER_UNKNOWN);
        }
        $related = $this->related($collection, $group);
        if ($related === null || $related['schema_id'] !== $schemaId) {
            return $this->relatedRefusal(self::RELATION_UNOFFERED);
        }
        try {
            $owner = $this->read($collection, $recordId, $actor);
        } catch (Throwable) {
            $owner = null;
        }

        return $owner === null ? $this->relatedRefusal(self::OWNER_UNKNOWN) : ['related' => $related, 'owner' => $owner];
    }

    /**
     * What this person may do in a related list beside opening its rows: the declared `create` and `actions`, less what
     * the related schema or the person's rights do not allow. Whether the owner is archived is the caller's to ask, and so
     * is recording a refusal: an action refused by this answer asks {@see may()}.
     *
     * @param array<string,mixed> $related an entry of related()
     * @return array{create:bool,actions:list<string>}
     */
    public function relatedOffers(array $related, string $actor): array
    {
        $schemaId = (string) $related['schema_id'];
        $screen = $this->screen($schemaId);
        $page = is_string($screen['page']);
        $declared = $related['actions'] ?? [];
        $changes = $declared !== [] && $this->shows($actor, 'storage.record.update', $schemaId);

        return ['create' => ($related['create'] ?? false) === true && $page && is_string($screen['owner_prefix'])
                && $this->shows($actor, 'storage.record.create', $schemaId),
            'actions' => $changes ? array_values(array_filter($declared, fn (string $action): bool => match ($action) {
                'edit' => $page,
                'make_primary' => $this->primary($schemaId) !== null,
                default => false,
            })) : []];
    }

    /**
     * Runs a write made from the card of $owner: in one transaction with a read of the owner under its lock, so an owner
     * archived meanwhile takes no write (StorageRejected storage_schema_related_owner_archived), and neither does one the
     * person may no longer read (storage_schema_related_owner_unknown).
     */
    public function underOwner(string $ownerSchema, string $ownerId, string $actor, callable $write): mixed
    {
        return StorageTransaction::run($this->storage->connection(), function () use ($ownerSchema, $ownerId, $actor, $write): mixed {
            $this->storage->connection()->table('larena_storage_records')->where('schema_id', $ownerSchema)
                ->where('record_id', $ownerId)->lockForUpdate()->first(['record_id']);
            $owner = $this->read($ownerSchema, $ownerId, $actor);
            if ($owner === null) {
                throw new StorageRejected(self::OWNER_UNKNOWN);
            }
            if (self::archived($owner)) {
                throw new StorageRejected(self::OWNER_ARCHIVED);
            }

            return $write();
        });
    }

    /** Asked before a refused write is answered: inside underOwner() a failure that ended its transaction is thrown on. */
    public function assertWriteStands(Throwable $failure): void
    {
        StorageTransaction::assertStands($this->storage->connection(), $failure);
    }

    /**
     * The port's refusal of something asked from a card, in the person's words.
     *
     * @return array{answer:string,reason:string,message:string}
     */
    public function relatedRefusal(string $reason): array
    {
        return ['answer' => 'refused', 'reason' => $reason, 'message' => $this->relatedWords($reason) ?? $reason];
    }

    /** The words of a reason of the related lists, or null for another one. */
    public function relatedWords(string $reason): ?string
    {
        $key = match ($reason) {
            self::OWNER_UNKNOWN => 'owner_unknown',
            self::OWNER_ARCHIVED => 'owner_archived',
            self::RELATION_FOREIGN => 'foreign',
            self::RELATION_UNOFFERED, 'action_denied' => 'not_offered',
            'revision_conflict' => 'conflict',
            'storage_record_primary_invalid' => 'already_primary',
            default => null,
        };
        if ($reason === StorageTransaction::BUSY) {
            return $this->words('larena-storage::admin.record_busy');
        }
        if ($key !== null) {
            return $this->words('larena-storage::admin.schema_screens.related.'.$key);
        }
        if ($reason !== \Larena\Storage\Runtime\RecordWriteRules::ARCHIVED_RECORD && !in_array($reason, \Larena\Storage\Runtime\RecordWriteRules::REFUSALS, true)) {
            return null;
        }
        $refusal = 'larena-storage::admin.site_pages.refusals.'.$reason;
        $text = $this->words($refusal);

        return $text !== $refusal ? $text : null;
    }

    /**
     * The declared schema ids the person reaches: all of them, but through another server's short token only those
     * their packages opened ({@see ShortTokenSchemas}).
     *
     * @return list<string>
     */
    public function schemaIdsFor(string $actor): array
    {
        return $this->shortTokenSchemas->reached($actor, $this->screens->schemaIds());
    }

    /** @return array<string, mixed> the declaration; StorageRejected storage_schema_screen_unknown for another id */
    public function screen(string $schemaId): array
    {
        return $this->screens->screen($schemaId) ?? throw new StorageRejected('storage_schema_screen_unknown');
    }

    /**
     * The schema's main record, {field, group}: what the schema declares (its `primary`, RecordWriteRules), else what
     * the screen declared before schemas could (a temporary alias, read here only). Null when neither declares one.
     *
     * @return array{field: string, group: ?string}|null
     */
    public function primary(string $schemaId): ?array
    {
        $declared = $this->schema($schemaId)->rules['primary'] ?? null;
        if ($declared !== null) {
            return ['field' => $declared['field'], 'group' => $declared['group'][0] ?? null];
        }
        $screen = $this->screen($schemaId)['primary'] ?? null;

        return is_array($screen) ? ['field' => (string) $screen['field'], 'group' => is_string($screen['group'] ?? null) ? $screen['group'] : null] : null;
    }

    /**
     * Whether the person may run this Storage operation (storage.record.update, …), on the schema when one is named:
     * through another server's short token a schema its package did not open is never offered.
     */
    public function may(string $actor, string $operation, ?string $schemaId = null): bool
    {
        return $this->asks($actor, $operation, $schemaId, false);
    }

    /** The same answer for a screen that only shows it: a right not held is not recorded as a refusal. */
    public function shows(string $actor, string $operation, ?string $schemaId = null): bool
    {
        return $this->asks($actor, $operation, $schemaId, true);
    }

    private function asks(string $actor, string $operation, ?string $schemaId, bool $display): bool
    {
        // A `readonly` screen's schema is never written here, whatever the person's rights (T-040).
        if ($schemaId !== null && in_array($operation, self::WRITES, true) && $this->readonly($schemaId)) {
            return false;
        }
        try {
            if (!$display) {
                $this->authorizer->assertAllowed($actor, $operation);
            } elseif (!ShownRight::held($this->authorizer, $actor, $operation)) {
                return false;
            }
            if ($schemaId !== null) {
                $this->shortTokenSchemas->assertReachable($actor, $schemaId, self::action($operation));
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The port's refusal, with its words, when the person holds Storage's right of the operation and the package that
     * owns the schema has not named its own; null when it is not that which refuses them.
     *
     * @return array{answer: string, reason: string, message: string}|null
     */
    public function undeclared(string $actor, string $operation, string $schemaId): ?array
    {
        try {
            // Asked after the refusal it explains, which is recorded already.
            if (!ShownRight::held($this->authorizer, $actor, $operation)) {
                return null;
            }
            $this->shortTokenSchemas->assertReachable($actor, $schemaId, self::action($operation));
        } catch (StorageRejected $refused) {
            return $refused->reasonCode !== PackageSchemaRights::UNDECLARED ? null
                : ['answer' => 'refused', 'reason' => $refused->reasonCode, 'message' => $this->words('larena-storage::admin.schema_screens.rights_undeclared')];
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /** @return PackageSchemaRights::READ|PackageSchemaRights::CREATE|PackageSchemaRights::CHANGE|PackageSchemaRights::ARCHIVE */
    private static function action(string $operation): string
    {
        return match ($operation) {
            'storage.record.create' => PackageSchemaRights::CREATE,
            'storage.record.update' => PackageSchemaRights::CHANGE,
            'storage.record.delete', 'storage.record.restore' => PackageSchemaRights::ARCHIVE,
            default => PackageSchemaRights::READ,
        };
    }

    /** The schema's current version, read from its head. */
    public function schema(string $schemaId): StorageSchemaVersion
    {
        $head = $this->storage->connection()->table('larena_storage_schemas')->where('schema_id', $schemaId)->first();
        if (!$head instanceof stdClass) {
            throw new StorageRejected('storage_schema_screen_schema_unknown');
        }

        return $this->storage->schemaVersion(new StorageSchemaVersionRef($schemaId, (int) $head->current_version));
    }

    /**
     * The declared schema as a list's structure: its declared fields (every field when none are declared), each with
     * its label in the person's words, in the declared order. Needs storage.record.list.
     */
    public function structure(string $scope, string $schemaId, string $actor): StorageWorkbenchStructure
    {
        $screen = $this->screen($schemaId);
        $this->authorizer->assertAllowed($actor, 'storage.record.list');
        $this->shortTokenSchemas->assertReachable($actor, $schemaId);
        $schema = $this->schema($schemaId);
        $byKey = [];
        foreach ($schema->fields as $field) {
            $byKey[(string) $field['key']] = $field;
        }
        $labels = is_array($screen['fields']) ? $screen['fields'] : array_combine(array_keys($byKey), array_keys($byKey));
        $fields = [];
        $position = 0;
        foreach ($labels as $key => $label) {
            $field = $byKey[$key] ?? null;
            if ($field === null) {
                // A declared field the schema no longer has is left out, as a removed column is.
                continue;
            }
            $position += 10;
            $fields[] = [
                'key' => (string) $key,
                'label' => $this->words((string) $label),
                'position' => $position,
                'type' => $field['type'] ?? 'string',
                'type_version' => $field['type_version'] ?? 1,
                'required' => ($field['required'] ?? false) === true,
                'visibility' => $field['visibility'] ?? 'admin',
                'constraints' => is_array($field['constraints'] ?? null) ? $field['constraints'] : [],
                'localized' => ($field['localized'] ?? false) === true,
            ] + (StorageEncryptionPolicy::isEncrypted($field) ? ['encrypted' => true] : []);
        }

        return new StorageWorkbenchStructure($schemaId, $scope, $schema->ref->version, $schema->ref, $this->words((string) $screen['label']),
            $fields, $schema->definitionHash, $schema->createdAt, 'create', $schema->createdBy,
            requiredOnCreate: RecordWriteRules::requiredOnCreate($schema->fields));
    }

    /**
     * The fields the search box looks in: the declared ones, else the shown string and text fields that are not
     * encrypted (at most 8).
     *
     * @param list<array<string, mixed>> $fields the structure's fields
     * @return list<string>
     */
    public function searchFields(string $schemaId, array $fields): array
    {
        $declared = $this->screen($schemaId)['search'];
        if (is_array($declared)) {
            return $declared;
        }
        $keys = [];
        foreach ($fields as $field) {
            if (in_array($field['type'] ?? null, ['string', 'text'], true) && ($field['encrypted'] ?? false) !== true) {
                $keys[] = (string) $field['key'];
            }
        }

        return array_slice($keys, 0, 8);
    }

    /**
     * The fields a person sorts by: the declared ones, else every shown field a list sorts by, and the time of creation.
     *
     * @param list<array<string, mixed>> $fields
     * @return list<string>
     */
    public function sortable(string $schemaId, array $fields): array
    {
        $declared = $this->screen($schemaId)['sort'];
        if (is_array($declared)) {
            return $declared;
        }
        $keys = [];
        foreach ($fields as $field) {
            if (\Larena\Admin\Runtime\RecordFilterFields::sortable($field)) {
                $keys[] = (string) $field['key'];
            }
        }
        $keys[] = '_created_at';

        return $keys;
    }

    public function search(StorageRecordSearchQuery $query, string $actor): StorageRecordSearchPage
    {
        return $this->search->search($query, $actor);
    }

    /** The record's current version (archived too), as stored; null when the schema has no such record. Needs storage.record.read. */
    public function read(string $schemaId, string $recordId, string $actor): ?StorageRecordVersion
    {
        $owner = $this->storage->connection()->table('larena_storage_records')
            ->where('schema_id', $schemaId)->where('record_id', $recordId)->value('owner_ref');
        if (!is_string($owner)) {
            return null;
        }
        $version = $this->storage->readAdminCurrentVersion($schemaId, $owner, $actor);

        return $version !== null && $version->ref->recordId === $recordId ? $version : null;
    }

    /** Archived: its current version was written by transition('delete'). */
    public static function archived(StorageRecordVersion $version): bool
    {
        return $version->operation === 'delete';
    }

    /**
     * Creates a record under the declared owner ref prefix (StorageRejected storage_schema_screen_create_unavailable
     * without one). Needs storage.record.create.
     *
     * @param array<string, mixed> $values
     */
    public function create(string $schemaId, array $values, string $actor): StorageWriteResult
    {
        $this->assertWritable($schemaId);
        $prefix = $this->screen($schemaId)['owner_prefix'];
        if (!is_string($prefix)) {
            throw new StorageRejected('storage_schema_screen_create_unavailable');
        }

        return $this->storage->create($prefix.bin2hex(random_bytes(16)), $this->schema($schemaId)->ref, $values, $actor);
    }

    /**
     * Writes the record's next version at its read revision: the given values over the stored ones, so a field the
     * screen does not show keeps its value. Needs storage.record.update.
     *
     * @param array<string, mixed> $values
     */
    public function update(StorageRecordVersion $version, array $values, string $actor, ?string $reason = null): StorageWriteResult
    {
        $this->assertWritable($version->ref->schemaId);
        $schema = $this->schema($version->ref->schemaId);
        $known = array_flip(array_map(static fn (array $field): string => (string) $field['key'], $schema->fields));

        return $this->storage->compareAndSwap($version->ownerRef, $version->ref, $schema->ref,
            array_intersect_key(array_replace($version->values, $values), $known), $actor, null, $reason);
    }

    /** Moves the record to the archive at its read revision. Needs storage.record.delete. */
    public function archive(StorageRecordVersion $version, string $actor, ?string $reason = null): StorageWriteResult
    {
        $this->assertWritable($version->ref->schemaId);

        return $this->storage->transition($version->ownerRef, $version->ref, $this->schema($version->ref->schemaId)->ref,
            $version->values, 'delete', $actor, null, $reason);
    }

    /**
     * Moves the records to the archive at their read revisions in one transaction: one refused leaves every one as it
     * was. Needs storage.record.delete.
     *
     * @param list<StorageRecordVersion> $versions
     */
    public function archiveAll(array $versions, string $actor, ?string $reason = null): void
    {
        StorageTransaction::run($this->storage->connection(), function () use ($versions, $actor, $reason): void {
            foreach ($versions as $version) {
                $this->archive($version, $actor, $reason);
            }
        });
    }

    /**
     * «Сделать основным»: the record becomes the main one of its group (the declared `primary` field and group), in one
     * transaction with the main one until now (VersionedStorage::switchPrimary). Refused with
     * storage_schema_screen_primary_unavailable when the schema declares no main record, storage_record_primary_invalid
     * when the record is the main one already. Needs storage.record.update.
     *
     * @return list<StorageWriteResult>
     */
    public function makePrimary(StorageRecordVersion $to, string $actor, ?string $reason = null): array
    {
        $schemaId = $to->ref->schemaId;
        $this->assertWritable($schemaId);
        $primary = $this->primary($schemaId);
        if ($primary === null) {
            throw new StorageRejected('storage_schema_screen_primary_unavailable');
        }
        $flag = $primary['field'];
        $group = $primary['group'];
        if (($to->values[$flag] ?? false) === true) {
            throw new StorageRejected('storage_record_primary_invalid');
        }
        // The main record of the group now: read by the group's value; switchPrimary checks it again under its lock.
        $from = null;
        $filters = $group === null ? [] : [$group => ['operator' => 'eq', 'value' => (string) ($to->values[$group] ?? '')]];
        for ($page = 1; $page <= 10 && $from === null; $page++) {
            $found = $this->search->search(new StorageRecordSearchQuery($schemaId, filters: $filters, page: $page, perPage: 100), $actor);
            foreach ($found->records as $record) {
                if (($record->values[$flag] ?? false) === true) {
                    $from = $record->ref;
                    break;
                }
            }
            if ($page >= $found->pages()) {
                break;
            }
        }

        return $this->storage->switchPrimary($this->schema($schemaId)->ref, $flag, $from, $to->ref, $actor, $group, null, $reason);
    }

    /** StorageRejected storage_schema_readonly for the schema of a `readonly` screen (T-040). */
    private function assertWritable(string $schemaId): void
    {
        if ($this->readonly($schemaId)) {
            throw new StorageRejected(StorageSchemaScreens::READONLY);
        }
    }

    /** A lang key in the person's words; anything else as it is. */
    public function words(string $label): string
    {
        if ($this->translator !== null && preg_match('/^[a-z0-9_-]+::[a-z0-9_.-]+$/', $label) === 1) {
            $text = $this->translator->get($label);

            return is_string($text) && $text !== $label ? $text : $label;
        }

        return $label;
    }
}
