<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Admin\Contracts\RecordFilterOptionsGateway;
use Larena\Admin\Record\AdminRecordLayoutStore;
use Larena\Admin\Runtime\PropertyViewPort;
use Larena\Property\Contracts\PropertyReferenceLabelResolver;
use Larena\Property\Runtime\PropertyDisplayProjector;
use Larena\Storage\Contracts\StorageRecordVersion;
use Larena\Storage\Contracts\StorageWriteResult;
use Larena\Storage\Exceptions\StorageConflict;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\PackageSchemas\PackageSchemaRights;
use Larena\Storage\Runtime\StorageTransaction;
use Throwable;

/**
 * The property view port (simai.property-view-port) of a record of a schema a package declares
 * ({@see StorageSchemaScreens}): the record panel a workbench record has ({@see StoragePropertyViewPort}) over
 * VersionedStorage. The panel reads the declared fields in their groups (record.load, group.load), saves at the read
 * revision (record.save, group.save), creates under the declared owner ref prefix (record.create) and moves a record to
 * the archive (record.delete). The declared related lists are groups of the card, each listed by the related schema's
 * own data view port ({@see StorageSchemaDataviewPort}) with its pointing field filtered to this record.
 *
 * `record.make_primary {collection, record_id, revision}`: «Сделать основным» of a schema that declares a main record,
 * in one transaction with the main one until now (VersionedStorage::switchPrimary, B2).
 *
 * A `reason` in the payload of a save, an archive or `record.make_primary` (D-4) goes to the change's Audit event: a
 * save and an archive read it as the base port's changeReason() (larena-admin#11), «Сделать основным» the same way
 * here; Storage refuses one that does not fit (storage_record_reason_invalid) before anything is written.
 *
 * The card offers the record's history (record.history of the base port, larena-admin#10) through historySchema();
 * the page that shows the card adds panelContext() to the panel's context.
 *
 * A schema whose screen only reads (`readonly`, T-040): the card is neither editable nor deletable, nothing is created,
 * and a save, an archive, a create or «Сделать основным» is refused (`storage_schema_readonly`) whatever the person's
 * rights. A screen's `layout` is the card's package arrangement (defaultLayout()).
 *
 * A related list may offer «Добавить», «Изменить» and «Сделать основным» (`related[].create`, `related[].actions`,
 * Z-056): named here for the person's rights and only while the open record is not archived. A create asked from a card
 * (relatedCreate()) fills the pointing field with that card's record, whatever the page sends, and is written in one
 * transaction with a read of it under its lock.
 *
 * Rights are Storage's: storage.record.read to read, .update to edit, .create to create, .delete to archive,
 * storage.record.history.read for the history.
 */
final class StorageSchemaPropertyViewPort extends PropertyViewPort
{
    /** Where a related list of the card asks for its records: the Storage section's data view port. */
    public const LIST_PORT = '/admin/storage/port';

    /** The declared schema the card reads now: its screen's `layout` is the card's default arrangement. */
    private ?string $reading = null;

    public function __construct(
        private StorageSchemaRecords $records,
        AdminRecordLayoutStore $layouts,
        ?PropertyDisplayProjector $projector = null,
        ?PropertyReferenceLabelResolver $labels = null,
        ?RecordFilterOptionsGateway $options = null,
        private string $listPort = self::LIST_PORT,
    ) {
        parent::__construct($layouts, $projector, $labels, $options);
    }

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    public function raise(string $actor, string $scope, string $intent, array $payload): array
    {
        return $intent === 'record.make_primary' ? $this->makePrimary($actor, $scope, $payload) : parent::raise($actor, $scope, $intent, $payload);
    }

    /** Whether the person may do $action (update, delete, create) here: strictly where the panel is doing it. */
    private function may(string $actor, string $action, string $collection): bool
    {
        return $this->asksStrictly($action)
            ? $this->records->may($actor, 'storage.record.'.$action, $collection)
            : $this->records->shows($actor, 'storage.record.'.$action, $collection);
    }

    /**
     * The card of a declared schema's record offers its history («История», record.history of the base port,
     * larena-admin#10): the collection is the schema itself. The base port reads the versions from Storage under
     * `storage.record.history.read`.
     */
    protected function historySchema(string $collection): ?string
    {
        return $this->records->declared($collection) ? $collection : null;
    }

    /**
     * What the page that shows this card adds to the record panel's context: `record_history` where the card offers
     * this person the history (offersHistory()), so the panel announces it and shows «История».
     *
     * @return array{record_history?:true}
     */
    public function panelContext(string $actor, string $collection): array
    {
        return $this->offersHistory($actor, $collection) ? ['record_history' => true] : [];
    }

    /**
     * record.make_primary: the record becomes the main one of its group at the revision the person saw.
     *
     * @param array<string,mixed> $payload @return array<string,mixed>
     */
    private function makePrimary(string $actor, string $scope, array $payload): array
    {
        $collection = $payload['collection'] ?? null;
        $recordId = $payload['record_id'] ?? null;
        $revision = $payload['revision'] ?? null;
        if (!is_string($collection) || preg_match($this->collectionPattern(), $collection) !== 1
            || !is_string($recordId) || preg_match($this->recordPattern(), $recordId) !== 1 || !is_int($revision)) {
            return ['answer' => 'refused', 'reason' => 'record_invalid'];
        }
        if ($this->records->declared($collection) && $this->records->readonly($collection)) {
            return ['answer' => 'refused', 'reason' => StorageSchemaScreens::READONLY];
        }
        $version = $this->version($actor, $collection, $recordId);
        if ($version === null) {
            return $this->records->undeclared($actor, 'storage.record.read', $collection) ?? ['answer' => 'refused', 'reason' => 'record_unknown'];
        }
        if (StorageSchemaRecords::archived($version) || !$this->records->may($actor, 'storage.record.update', $collection)) {
            return $this->records->undeclared($actor, 'storage.record.update', $collection) ?? ['answer' => 'refused', 'reason' => 'action_denied'];
        }
        if ($version->ref->revision !== $revision) {
            return ['answer' => 'conflict', 'reason' => 'revision_moved', 'current_revision' => $version->ref->revision];
        }
        $reason = DataviewListIntents::changeReason($payload);
        if ($reason === false) {
            return ['answer' => 'refused', 'reason' => 'reason_invalid'];
        }
        $receipt = $this->receipt(fn () => $this->records->makePrimary($version, $actor, $reason));
        if (($receipt['reason_code'] ?? null) === StorageTransaction::BUSY) {
            return $this->records->relatedRefusal(StorageTransaction::BUSY);
        }
        if (($receipt['status'] ?? null) !== 'ok') {
            return ($receipt['reason_code'] ?? null) === $this->conflictReason()
                ? ['answer' => 'conflict', 'reason' => 'revision_moved']
                : ['answer' => 'refused', 'reason' => (string) ($receipt['reason_code'] ?? 'action_rejected')];
        }
        $read = $this->readObject($actor, $scope, $collection, $recordId);

        return ['answer' => 'applied'] + (isset($read[1]['revision']) ? ['revision' => $read[1]['revision']] : []);
    }

    protected function collectionPattern(): string
    {
        return StorageSchemaScreens::SCHEMA_ID;
    }

    /** @return array{0:array<string,mixed>,1:array<string,mixed>}|array<string,mixed> */
    protected function readObject(string $actor, string $scope, string $collection, string $recordId): array
    {
        if (!$this->records->declared($collection)) {
            return ['answer' => 'unavailable', 'reason' => 'collection_unavailable'];
        }
        $this->reading = $collection;
        try {
            $structure = $this->records->structure($scope, $collection, $actor);
            $version = $this->records->read($collection, $recordId, $actor);
        } catch (AccessMutationRejected) {
            return ['answer' => 'refused', 'reason' => 'access_denied'];
        } catch (Throwable) {
            return $this->records->undeclared($actor, 'storage.record.read', $collection) ?? ['answer' => 'refused', 'reason' => 'record_unknown'];
        }
        if ($version === null) {
            return ['answer' => 'refused', 'reason' => 'record_unknown'];
        }
        $active = !StorageSchemaRecords::archived($version);

        return [
            ['structure_id' => $collection, 'label' => $structure->label, 'fields' => $structure->formFields($version->values)],
            ['record_id' => $version->ref->recordId, 'revision' => $version->ref->revision,
                'values' => array_intersect_key($version->values, array_flip(array_column($structure->fields, 'key'))),
                'editable' => $active && $this->may($actor, 'update', $collection),
                'deletable' => $active && $this->may($actor, 'delete', $collection)],
        ];
    }

    /** @return array{0:array<string,mixed>,1:array<string,mixed>}|array<string,mixed> */
    protected function readCollection(string $actor, string $scope, string $collection): array
    {
        if (!$this->records->declared($collection)) {
            return ['answer' => 'unavailable', 'reason' => 'collection_unavailable'];
        }
        $this->reading = $collection;
        try {
            $structure = $this->records->structure($scope, $collection, $actor);
        } catch (Throwable) {
            return $this->records->undeclared($actor, 'storage.record.list', $collection) ?? ['answer' => 'refused', 'reason' => 'access_denied'];
        }

        return [
            ['structure_id' => $collection, 'label' => $structure->label, 'fields' => $structure->formFields(null)],
            ['creatable' => is_string($this->records->screen($collection)['owner_prefix']) && $this->may($actor, 'create', $collection)],
        ];
    }

    /** @param array<string,mixed> $values @return array<string,mixed> */
    protected function createObject(string $actor, string $scope, string $collection, array $values): array
    {
        if ($this->records->readonly($collection)) {
            return ['status' => 'rejected', 'reason_code' => StorageSchemaScreens::READONLY];
        }
        $created = null;
        $owner = $this->relatedOwner();
        $receipt = $this->receipt(function () use ($collection, $values, $actor, $owner, &$created): void {
            $write = fn (): StorageWriteResult => $this->records->create($collection, $values, $actor);
            $created = $owner === null ? $write() : $this->records->underOwner($owner['collection'], $owner['record_id'], $actor, $write);
        });

        return $created === null ? $receipt : $receipt + ['redirect' => ['record_id' => $created->ref()->recordId]];
    }

    /** @param array<string,mixed> $values @return array<string,mixed> */
    protected function writeObject(string $actor, string $scope, string $collection, string $recordId, int|string $revision, array $values): array
    {
        if ($this->records->readonly($collection)) {
            return ['status' => 'rejected', 'reason_code' => StorageSchemaScreens::READONLY];
        }
        $version = $this->version($actor, $collection, $recordId);
        if ($version === null) {
            return ['status' => 'rejected', 'reason_code' => 'record_unknown'];
        }
        if ((string) $version->ref->revision !== (string) $revision) {
            return ['status' => 'rejected', 'reason_code' => $this->conflictReason()];
        }

        return $this->receipt(fn () => $this->records->update($version, $values, $actor, $this->changeReason()));
    }

    /** Deleting moves the record to the archive, as transition('delete') does. */
    protected function deleteObject(string $actor, string $scope, string $collection, string $recordId, int|string $revision): array
    {
        if ($this->records->readonly($collection)) {
            return ['status' => 'rejected', 'reason_code' => StorageSchemaScreens::READONLY];
        }
        $version = $this->version($actor, $collection, $recordId);
        if ($version === null) {
            return ['status' => 'rejected', 'reason_code' => 'record_unknown'];
        }
        if ((string) $version->ref->revision !== (string) $revision) {
            return ['status' => 'rejected', 'reason_code' => $this->conflictReason()];
        }

        return $this->receipt(fn () => $this->records->archive($version, $actor, $this->changeReason()));
    }

    protected function deleteQuestion(): string
    {
        return $this->word('archive_confirm', 'Move this record to the archive? It can be restored from there.');
    }

    protected function conflictReason(): string
    {
        return 'storage_record_revision_conflict';
    }

    protected function sealedField(array $field): bool
    {
        return StorageEncryptedFields::isEncrypted($field);
    }

    protected function sealedHint(array $field): string
    {
        return StorageEncryptedFields::word('record_hint', 'Encrypted. Type a new value to replace it; an empty field keeps the one stored.');
    }

    /**
     * The declared related lists: the records of another declared schema whose field holds this record's id, each
     * listed by that schema's data view port.
     *
     * @return list<array{key:string,label:string,structure_id:string,field:string,port:string,linked:bool,create?:bool,actions?:list<string>}>
     */
    protected function relatedGroups(string $actor, string $scope, string $collection, string $recordId): array
    {
        $groups = [];
        $open = null;
        foreach ($this->records->declared($collection) ? $this->records->screen($collection)['related'] : [] as $related) {
            if (!$this->records->declared($related['schema_id'])) {
                continue;
            }
            $label = is_string($related['label'] ?? null) ? $related['label'] : (string) $this->records->screen($related['schema_id'])['label'];
            $offers = [];
            if (isset($related['create']) || isset($related['actions'])) {
                $open ??= ($owner = $this->version($actor, $collection, $recordId)) !== null && !StorageSchemaRecords::archived($owner);
                $offers = $open ? $this->records->relatedOffers($related, $actor) : [];
            }
            $groups[] = ['key' => self::relatedGroupKey($related['schema_id'], $related['field']),
                'label' => $this->records->words($label), 'structure_id' => $related['schema_id'], 'field' => $related['field'], 'port' => $this->listPort,
                // The list port keeps the rows to this record itself (`related` of the payload).
                'linked' => true] + $offers;
        }

        return $groups;
    }

    /** Where «Добавить» of a related list opens the create card: the page the related schema declares. */
    protected function relatedCreateHref(string $collection): ?string
    {
        $page = $this->records->declared($collection) ? $this->records->screen($collection)['page'] : null;

        return is_string($page) ? $page.'?record_mode=create#admin-record-editor' : null;
    }

    /**
     * A create asked from the card of another record: that card's schema declares this list with `create`, the person may
     * create here and the record is not archived, all asked now.
     *
     * @param array{collection:string,group:string,record_id:string} $owner
     * @return array<string,mixed>
     */
    protected function relatedCreate(string $actor, string $scope, string $collection, array $owner): array
    {
        $found = $this->records->relatedTo($collection, $owner, $actor);
        if (!isset($found['owner'])) {
            return $found;
        }
        if (StorageSchemaRecords::archived($found['owner'])) {
            return $this->records->relatedRefusal(StorageSchemaRecords::OWNER_ARCHIVED);
        }
        if (!$this->records->relatedOffers($found['related'], $actor)['create']) {
            $this->records->may($actor, 'storage.record.create', $collection);

            return $this->records->relatedRefusal(StorageSchemaRecords::RELATION_UNOFFERED);
        }

        return ['field' => (string) $found['related']['field'], 'value' => $found['owner']->ref->recordId];
    }

    /** The key of a related list's group in the card (and in a `layout`): `related-` and 12 hex of the schema and field. */
    public static function relatedGroupKey(string $schemaId, string $field): string
    {
        return 'related-'.substr(hash('sha256', $schemaId."\0".$field), 0, 12);
    }

    /**
     * The card's package arrangement: the admin's default one, with the screen's `layout` laid over it entry by entry
     * (T-040). Fields the layout does not place keep the default place; section and group labels may be lang keys.
     *
     * @param list<array<string,mixed>> $fields
     * @return array<string,mixed>
     */
    protected function defaultLayout(array $fields): array
    {
        $default = parent::defaultLayout($fields);
        $declared = $this->reading !== null && $this->records->declared($this->reading) ? $this->records->screen($this->reading)['layout'] ?? null : null;
        if (!is_array($declared)) {
            return $default;
        }
        foreach (['sections', 'groups', 'fields'] as $part) {
            foreach ($declared[$part] as $key => $entry) {
                if (is_string($entry['label'] ?? null)) {
                    $entry['label'] = $this->records->words($entry['label']);
                }
                $default[$part][$key] = array_replace(is_array($default[$part][$key] ?? null) ? $default[$part][$key] : [], $entry);
            }
        }

        return $default;
    }

    /** Where a record of a declared schema opens: the page the schema declares, with the record's card open. */
    protected function relatedHref(string $collection, string $recordId): ?string
    {
        $page = $this->records->declared($collection) ? $this->records->screen($collection)['page'] : null;

        return is_string($page) && preg_match('/^record-[0-9a-f]{32}$/', $recordId) === 1
            ? $page.'?'.http_build_query(['record_id' => $recordId, 'record_mode' => 'view'], '', '&', PHP_QUERY_RFC3986).'#admin-record-view'
            : null;
    }

    /** The record a field of a package's schema points to: on its schema's page, for who may read that schema's records. */
    protected function relatedSchemaHref(string $schemaId, string $recordId, string $actor): ?string
    {
        $href = $this->relatedHref($schemaId, $recordId);

        return $href !== null && $this->records->shows($actor, 'storage.record.read', $schemaId) ? $href : null;
    }

    /** «Show all» of a related group: the related schema's page, its pointing field filtered to the record after «#». */
    protected function relatedListHref(string $collection, string $field, string $recordId): ?string
    {
        $page = $this->records->declared($collection) ? $this->records->screen($collection)['page'] : null;

        return is_string($page) && preg_match('/^record-[0-9a-f]{32}$/', $recordId) === 1
            ? $page.'#'.http_build_query(['list_filter' => self::relatedListFilters($field, $recordId)], '', '&', PHP_QUERY_RFC3986)
            : null;
    }

    private function version(string $actor, string $collection, string $recordId): ?StorageRecordVersion
    {
        try {
            return $this->records->read($collection, $recordId, $actor);
        } catch (Throwable) {
            return null;
        }
    }

    /** Storage's refusal of an empty required field, and of a change of an archived record, in the section's words. */
    protected function reasonMessage(string $reason): ?string
    {
        if (in_array($reason, [StorageSchemaRecords::OWNER_UNKNOWN, StorageSchemaRecords::OWNER_ARCHIVED, StorageTransaction::BUSY], true)) {
            return $this->records->relatedWords($reason);
        }
        $key = match ($reason) {
            PackageSchemaRights::UNDECLARED => 'larena-storage::admin.schema_screens.rights_undeclared',
            'storage_record_required_field_missing' => 'larena-storage::admin.schema_screens.required_missing',
            \Larena\Storage\Runtime\RecordWriteRules::ARCHIVED_RECORD => 'larena-storage::admin.site_pages.refusals.'.$reason,
            default => in_array($reason, \Larena\Storage\Runtime\RecordWriteRules::REFUSALS, true) ? 'larena-storage::admin.site_pages.refusals.'.$reason : null,
        };
        if ($key === null) {
            return null;
        }
        $text = $this->records->words($key);

        return $text !== $key ? $text : null;
    }

    /**
     * Runs one write; answers the receipt the panel reads {status: ok|rejected|unavailable, reason_code?}.
     *
     * @return array<string,mixed>
     */
    private function receipt(callable $write): array
    {
        try {
            StorageTransaction::told(static fn (): mixed => $write());

            return ['status' => 'ok'];
        } catch (StorageConflict $conflict) {
            return ['status' => 'rejected', 'reason_code' => $conflict->reasonCode];
        } catch (StorageRejected $rejected) {
            foreach ($rejected instanceof \Larena\Storage\Exceptions\StorageValuesRejected ? $rejected->violations : [] as $violation) {
                if ($violation['rule'] === \Larena\Storage\Runtime\RecordWriteRules::REQUIRED_ON_CREATE) {
                    // Said under its own field, not under every field the person changed.
                    return ['status' => 'rejected', 'reason_code' => 'storage_record_'.$violation['rule'], 'field' => $violation['field']];
                }
            }
            // A schema that needs a reason for each change (`reason_required`): the admin asks the person for one.
            return ['status' => 'rejected', 'reason_code' => $rejected->reasonCode === 'storage_record_reason_required' ? 'reason_required' : $rejected->reasonCode]
                // The field a rule of the schema refused: its words stand under it (a second main record under «Основное»).
                + ($rejected instanceof \Larena\Storage\Exceptions\StorageValuesRejected ? ['field' => $rejected->violations[0]['field']] : []);
        } catch (AccessMutationRejected) {
            return ['status' => 'rejected', 'reason_code' => 'access_denied'];
        } catch (\InvalidArgumentException $invalid) {
            return ['status' => 'rejected', 'reason_code' => preg_match('/^[a-z][a-z0-9_]{0,80}$/', $invalid->getMessage()) === 1 ? $invalid->getMessage() : 'values_invalid'];
        }
    }
}
