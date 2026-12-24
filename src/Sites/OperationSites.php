<?php

declare(strict_types=1);

namespace Larena\Storage\Sites;

use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\PackageSchemas\PackageSchemaRights;

/**
 * What of a site each of Storage's operations names in its input, and the one question about it ({@see SchemaSites}),
 * asked before anything of the target is read. The list is closed: an operation that is not on it is refused, and the
 * test compares it with operations.yaml.
 *
 * An operation with two targets (a relation, a move, a publication, a binding) asks about both.
 *
 * Where an operation names a schema and a record, the record is one of that schema: each of its `records` is of the
 * schema in the same place of its `schemas`. A record of another schema, one that the person does not reach and one that
 * is not there are refused alike, storage_record_unknown.
 */
final readonly class OperationSites
{
    /** The operation names its site itself, and its own handler asks Access about it (the workbench, SitePack, encryption). */
    public const NAMED = ['named' => true];

    /** Nothing of a site: a role's or a definition's own words, or the public reads of what is published. */
    public const NONE = [];

    /** The whole installation's: for one who works in every site. */
    public const EVERYWHERE = ['everywhere' => true];

    /** @var array<string, array{named?: true, everywhere?: true, action?: PackageSchemaRights::CREATE|PackageSchemaRights::CHANGE|PackageSchemaRights::ARCHIVE, schemas?: list<string>, readable?: list<string>, records?: list<string>, scopes?: list<string>}> */
    public const TARGETS = [
        'storage.role.register' => self::EVERYWHERE,
        'storage.role.validate_structure' => ['schemas' => ['schema_id']],
        'storage.role.bind_structure' => ['action' => PackageSchemaRights::CHANGE, 'schemas' => ['schema_id'], 'scopes' => ['scope_ref']],
        'storage.role.list_structures' => ['scopes' => ['scope_ref']],
        'storage.role.explain' => self::NONE,
        'storage.relation.define' => ['action' => PackageSchemaRights::CHANGE, 'schemas' => ['schema_id', 'target_schema_id'], 'records' => ['from_record_id', 'to_record_id']],
        'storage.relation.resolve' => ['records' => ['from_record_id']],
        'storage.tree.children' => ['records' => ['parent_record_id']],
        'storage.tree.ancestors' => ['records' => ['record_id']],
        'storage.tree.move' => ['action' => PackageSchemaRights::CHANGE, 'records' => ['record_id', 'new_parent_record_id']],
        'storage.relation.delete_record' => ['action' => PackageSchemaRights::CHANGE, 'records' => ['record_id']],
        'storage.relation.explain' => ['records' => ['record_id']],
        'storage.locale.read' => ['schemas' => ['schema_id'], 'records' => ['record_id']],
        'storage.locale.write' => ['action' => PackageSchemaRights::CHANGE, 'schemas' => ['schema_id'], 'records' => ['record_id']],
        'storage.locale.fallback_resolve' => ['schemas' => ['schema_id'], 'records' => ['record_id']],
        'storage.locale.coverage' => ['schemas' => ['schema_id'], 'records' => ['record_id']],
        'storage.locale.explain' => ['schemas' => ['schema_id'], 'records' => ['record_id']],
        'storage.publication.publish' => ['action' => PackageSchemaRights::CHANGE, 'schemas' => ['schema_id'], 'records' => ['record_id'], 'scopes' => ['scope_ref']],
        'storage.publication.unpublish' => ['action' => PackageSchemaRights::CHANGE, 'schemas' => ['schema_id'], 'records' => ['record_id'], 'scopes' => ['scope_ref']],
        'storage.publication.schedule' => ['action' => PackageSchemaRights::CHANGE, 'schemas' => ['schema_id'], 'records' => ['record_id'], 'scopes' => ['scope_ref']],
        'storage.publication.archive' => ['action' => PackageSchemaRights::CHANGE, 'schemas' => ['schema_id'], 'records' => ['record_id'], 'scopes' => ['scope_ref']],
        'storage.publication.sweep' => self::EVERYWHERE,
        'storage.publication.head' => ['schemas' => ['schema_id'], 'records' => ['record_id'], 'scopes' => ['scope_ref']],
        'storage.publication.history' => ['schemas' => ['schema_id'], 'records' => ['record_id'], 'scopes' => ['scope_ref']],
        'storage.publication.explain' => ['schemas' => ['schema_id'], 'records' => ['record_id'], 'scopes' => ['scope_ref']],
        'storage.read.resolve_key' => self::NONE,
        'storage.read.published_projection' => self::NONE,
        'storage.read.published_list' => self::NONE,
        // Its `target` is a role reference (`…@v1`), which is of no site, or a schema id.
        'storage.read.projection_explain' => ['readable' => ['target'], 'scopes' => ['scope_ref']],
        // A record's own operations read and write it through the versioned storage by the schema and the id together, so
        // a record of another schema is not found; the search of a list asks about the schema too.
        'storage.record.create' => ['action' => PackageSchemaRights::CREATE, 'schemas' => ['schema_id']],
        'storage.record.update' => ['action' => PackageSchemaRights::CHANGE, 'schemas' => ['schema_id'], 'records' => ['record_id']],
        'storage.record.read' => ['schemas' => ['schema_id'], 'records' => ['record_id']],
        'storage.record.list' => ['schemas' => ['schema_id']],
        'storage.record.history' => ['schemas' => ['schema_id'], 'records' => ['record_id']],
        'storage.record.archive' => ['action' => PackageSchemaRights::ARCHIVE, 'schemas' => ['schema_id'], 'records' => ['record_id']],
        'storage.record.unarchive' => ['action' => PackageSchemaRights::ARCHIVE, 'schemas' => ['schema_id'], 'records' => ['record_id']],
        'storage.sitepack.export' => self::NAMED,
        'storage.sitepack.import' => self::NAMED,
        'storage.encryption.explain' => self::NAMED,
        'storage.record_list.query' => self::NAMED,
        'storage.record_list.read' => self::NAMED,
        'storage.record_list.explain' => self::NAMED,
        'storage.record.delete' => self::NAMED,
        'storage.record.restore' => self::NAMED,
        'storage.structure.archive' => self::NAMED,
        'storage.structure.restore' => self::NAMED,
        'storage.structure.purge' => self::NAMED,
        'storage.schema.register' => self::EVERYWHERE,
        'storage.schema.validate' => self::NONE,
        'storage.schema.diff' => ['schemas' => ['schema_id']],
        'storage.schema_migration.dry_run' => ['schemas' => ['schema_id']],
    ];

    public function __construct(private SchemaSites $sites = new SchemaSites())
    {
    }

    /**
     * An input that is missing or of another type is left to the operation, which refuses it.
     *
     * @throws StorageRejected
     * @throws \Larena\Access\Exceptions\AccessMutationRejected access_denied: a right a package named for the schema is not held
     */
    public function assert(OperationDescriptor $descriptor, OperationContext $context): void
    {
        $target = self::TARGETS[$descriptor->name] ?? throw new StorageRejected('storage_operation_site_undeclared');
        $actor = $context->actorId;
        $action = $target['action'] ?? PackageSchemaRights::READ;
        if (($target['everywhere'] ?? false) === true) {
            $this->sites->assertEverywhere($actor);
        }
        foreach (self::named($context, $target['schemas'] ?? []) as $schemaId) {
            $this->sites->assertSchema($actor, $schemaId, $action);
        }
        foreach (self::named($context, $target['readable'] ?? []) as $reference) {
            if (!str_contains($reference, '@v')) {
                $this->sites->assertSchema($actor, $reference, $action);
            }
        }
        foreach ($target['records'] ?? [] as $place => $key) {
            foreach (self::named($context, [$key]) as $recordId) {
                $this->sites->assertRecord($actor, $recordId, $action, self::named($context, array_slice($target['schemas'] ?? [], $place, 1))[0] ?? null);
            }
        }
        foreach (self::named($context, $target['scopes'] ?? []) as $scopeRef) {
            $this->sites->assertScope($actor, $scopeRef);
        }
    }

    /** What the operation does to a package's own records: which of the package's rights it takes. */
    public static function actionOf(string $operation): string
    {
        return self::TARGETS[$operation]['action'] ?? PackageSchemaRights::READ;
    }

    /**
     * {@see SchemaSites::recordFilter()}
     *
     * @param list<string> $recordIds
     * @return (\Closure(string, ?string=): bool)|null
     */
    public function recordFilter(string $actor, array $recordIds = []): ?\Closure
    {
        return $this->sites->recordFilter($actor, $recordIds);
    }

    /**
     * @param list<string> $keys
     * @return list<string>
     */
    private static function named(OperationContext $context, array $keys): array
    {
        $named = [];
        foreach ($keys as $key) {
            $value = $context->metadata[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $named[] = $value;
            }
        }

        return $named;
    }
}
