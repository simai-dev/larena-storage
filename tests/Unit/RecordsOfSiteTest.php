<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/record-relation-schema.php';

use Illuminate\Database\Schema\Blueprint;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Core\Contracts\OperationContext;
use Larena\Core\Contracts\OperationDescriptor;
use Larena\Core\Enums\OperationExecutionMode;
use Larena\Storage\Enums\RelationDeletePolicy;
use Larena\Storage\Contracts\RelationDescriptor;
use Larena\Storage\Enums\RelationKind;
use Larena\Storage\Exceptions\PublicationRejected;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\PackageSchemas\PackageSchemaRights;
use Larena\Storage\PackageSchemas\ShortTokenSchemas;
use Larena\Storage\Runtime\DatabasePublicationLifecycle;
use Larena\Storage\Runtime\DatabaseRecordRelations;
use Larena\Storage\Runtime\RelationOperationHandlers;
use Larena\Storage\Sites\AccessWorkingSites;
use Larena\Storage\Sites\OperationSites;
use Larena\Storage\Sites\SchemaSites;
use Larena\Storage\Sites\WorkingSites;
use Symfony\Component\Yaml\Yaml;

/*
 * A person who works in one site works with the records of that site (SchemaSites, OperationSites): whose storage a
 * schema is, the closed list of the operations and what each names, both ends of an operation with two targets, and the
 * tree's answers that say nothing of other sites.
 */

const RECORDS_OF_SITE_MAIN = 'user:admin_identity:1';
const RECORDS_OF_SITE_SHOP = 'user:admin_identity:2';
const RECORDS_OF_SITE_ALL = 'user:admin_identity:3';
const RECORDS_OF_SITE_NONE = 'user:admin_identity:4';

$expect = larena_storage_role_assert(...);
$connection = larena_storage_relation_connection();
$builder = $connection->getSchemaBuilder();
$builder->create('larena_storage_workbench_structures', static function (Blueprint $table): void {
    $table->string('scope_ref');
    $table->string('storage_schema_id')->nullable();
    $table->string('adopted_schema_id')->nullable();
});
$builder->create('larena_storage_structure_role_bindings', static function (Blueprint $table): void {
    $table->string('schema_id');
    $table->string('scope_ref');
    $table->string('status');
});
$builder->create('larena_storage_schema_versions', static function (Blueprint $table): void {
    $table->string('schema_id');
    $table->integer('version');
    $table->string('owner_package');
    $table->string('created_by');
});
$builder->create('larena_storage_records', static function (Blueprint $table): void {
    $table->string('record_id')->primary();
    $table->string('schema_id');
});
foreach (['main.pages', 'main.adopted', 'main.bound', 'shop.pages', 'shop.revoked', 'both.bound', 'package.clients', 'package.claimed', 'loose.notes'] as $schemaId) {
    $connection->table('larena_storage_schema_versions')->insert(['schema_id' => $schemaId, 'version' => 1, 'owner_package' => str_starts_with($schemaId, 'package.') ? 'larena/clients' : 'larena/storage',
        'created_by' => $schemaId === 'package.clients' ? 'system:package:larena/clients' : RECORDS_OF_SITE_ALL]);
    // A later version by a person changes nothing.
    $connection->table('larena_storage_schema_versions')->insert(['schema_id' => $schemaId, 'version' => 2, 'owner_package' => 'larena/clients', 'created_by' => RECORDS_OF_SITE_ALL]);
}
foreach ([['scope:main', 'main.pages', null], ['scope:main', 'main.own', 'main.adopted'], ['scope:shop', 'shop.pages', null], ['scope:shop', 'shop.revoked', null]] as [$scope, $own, $adopted]) {
    $connection->table('larena_storage_workbench_structures')->insert(['scope_ref' => $scope, 'storage_schema_id' => $own, 'adopted_schema_id' => $adopted]);
}
foreach ([['main.bound', 'site:main', 'active'], ['main.bound', 'site:shop', 'revoked'], ['both.bound', 'site:main', 'active'], ['both.bound', 'site:shop', 'active'],
    // A storage names its site whatever its schema is bound to.
    ['shop.pages', 'site:main', 'active']] as [$schemaId, $scope, $status]) {
    $connection->table('larena_storage_structure_role_bindings')->insert(['schema_id' => $schemaId, 'scope_ref' => $scope, 'status' => $status]);
}
foreach (['home' => 'main.pages', 'note' => 'loose.notes', 'about' => 'main.pages', 'team' => 'main.pages', 'jobs' => 'main.pages', 'shop' => 'shop.pages', 'cart' => 'shop.pages', 'client' => 'package.clients'] as $recordId => $schemaId) {
    $connection->table('larena_storage_records')->insert(['record_id' => $recordId, 'schema_id' => $schemaId]);
}

/** Access's answer: who is a member of which site, who works in every site, and, in an installation of one site, a person of no site in it. */
$works = new class implements WorkingSites {
    /** @var array<string, string> */
    public array $members = [RECORDS_OF_SITE_MAIN => 'scope:main', RECORDS_OF_SITE_SHOP => 'scope:shop', 'service:sync' => 'scope:shop'];

    public ?string $only = null;

    public function worksIn(string $subjectRef, string $siteRef): bool
    {
        return $subjectRef === RECORDS_OF_SITE_ALL || ($this->members[$subjectRef] ?? null) === $siteRef || ($this->only === $siteRef && $subjectRef === RECORDS_OF_SITE_NONE);
    }

    public function worksInEverySite(string $subjectRef): bool
    {
        return $subjectRef === RECORDS_OF_SITE_ALL;
    }
};
$siteRefs = ['scope:main', 'scope:shop'];
$siteOf = static fn (string $scopeRef): ?string => ['site:main' => 'scope:main', 'scope:main' => 'scope:main', 'site:shop' => 'scope:shop', 'scope:shop' => 'scope:shop'][$scopeRef] ?? null;
$rights = new PackageSchemaRights();
$held = [RECORDS_OF_SITE_NONE => ['shop.clients.read'], 'service:sync' => ['shop.clients.read', 'shop.client.create']];
$holds = static fn (string $actor, string $right): bool => in_array($right, $held[$actor] ?? [], true);
$sites = new SchemaSites($connection, $works, $siteOf, static function () use (&$siteRefs): array {
    return $siteRefs;
}, $rights, $holds);
$all = ['main.pages', 'main.adopted', 'main.bound', 'shop.pages', 'shop.revoked', 'both.bound', 'package.clients', 'package.claimed', 'loose.notes', 'nothing.here'];
$reached = static function (string $actor, SchemaSites $asked) use ($all, $expect): array {
    $one = array_values(array_filter($all, static fn (string $schemaId): bool => $asked->reaches($actor, $schemaId)));
    $expect($asked->reached($actor, $all) === $one, 'a list is answered as each of it: ' . $actor);

    return $one;
};

// ===== Several sites. =====
$expect($reached(RECORDS_OF_SITE_MAIN, $sites) === ['main.pages', 'main.adopted', 'main.bound'], 'the main site\'s person');
$expect($reached(RECORDS_OF_SITE_SHOP, $sites) === ['shop.pages', 'shop.revoked'], 'the shop\'s person');
$expect($reached('service:sync', $sites) === ['shop.pages', 'shop.revoked'], 'a service works where it is a member, as a person');
$expect($reached(RECORDS_OF_SITE_NONE, $sites) === [], 'a person of no site');
$expect($reached(RECORDS_OF_SITE_ALL, $sites) === $all, 'one who works in every site, the schemas of no site too');
foreach (SchemaSites::INTERNAL as $internal) {
    $expect($reached($internal, $sites) === $all, 'an actor of Larena\'s own: ' . $internal);
}
foreach (['system:unheard-of', 'system:console', 'system:admin', 'system:analysis', 'system:storage-benchmark', 'system:scheduler:x', 'System:scheduler', 'system:'] as $unnamed) {
    $expect($reached($unnamed, $sites) === [], 'a system actor that is not named reaches nothing: ' . $unnamed);
}
$expect($reached('system:package:larena/clients', $sites) === ['package.clients'] && $reached('system:package:larena/other', $sites) === [], 'a package reaches its own schema');
$expect((new SchemaSites($connection, $works, $siteOf, static fn (): array => ['scope:main', 'scope:shop']))->except('loose.notes')->reaches(RECORDS_OF_SITE_MAIN, 'loose.notes'), 'a schema whose service asks the site by the record');

// ===== One site and none. =====
$siteRefs = ['scope:main'];
$works->only = 'scope:main';
$ofPeople = array_values(array_diff($all, ['package.clients']));
$expect($reached(RECORDS_OF_SITE_MAIN, $sites) === $ofPeople && $reached(RECORDS_OF_SITE_NONE, $sites) === $ofPeople, 'the only site has every schema but a package\'s');
$expect($sites->recordFilter(RECORDS_OF_SITE_NONE) === null, 'and nothing is left out of an answer there');
$works->only = null;
$expect($reached(RECORDS_OF_SITE_NONE, $sites) === [], 'whom Access does not count in the only site is nowhere');
$siteRefs = [];
// Access answers false of a site that is not there.
$members = $works->members;
$works->members = [];
foreach ([RECORDS_OF_SITE_MAIN, RECORDS_OF_SITE_NONE, 'service:sync'] as $actor) {
    $expect($reached($actor, $sites) === [], 'no site opens nothing: ' . $actor);
}
$expect($reached(RECORDS_OF_SITE_ALL, $sites) === $all, 'but to one who works in every site');
$siteRefs = ['scope:main', 'scope:shop'];
$works->members = $members;
$expect($reached(RECORDS_OF_SITE_NONE, new SchemaSites()) === $all, 'a storage built by hand asks nobody about sites');

// ===== An Access without the contract. =====
$old = new SchemaSites($connection, new AccessWorkingSites(static fn (string $contract): ?object => null), $siteOf, static fn (): array => ['scope:main'], $rights, $holds);
$expect($reached(RECORDS_OF_SITE_ALL, $old) === [] && $reached('system:scheduler', $old) === $all, 'closed to every person, not to Larena\'s own actors');
try {
    $old->assertSchema(RECORDS_OF_SITE_ALL, 'main.pages');
    $expect(false, 'an older Access is refused');
} catch (StorageRejected $refused) {
    $expect($refused->reasonCode === 'storage_working_site_unavailable', 'under a code of its own');
}
$asked = new AccessWorkingSites(static fn (string $contract): ?object => $contract === 'Larena\Access\Contracts\WorkingSite' ? $works : null);
$expect($asked->worksIn(RECORDS_OF_SITE_MAIN, 'scope:main') && !$asked->worksIn(RECORDS_OF_SITE_MAIN, 'scope:shop') && $asked->worksInEverySite(RECORDS_OF_SITE_ALL), 'the contract\'s answers are Storage\'s');

// ===== The rights of a package's schema. =====
$refusedBy = static function (string $actor, string $action) use ($sites): string {
    try {
        $sites->assertSchema($actor, 'package.clients', $action);
    } catch (StorageRejected|AccessMutationRejected $refused) {
        return $refused->reasonCode;
    }

    return 'done';
};
foreach ([PackageSchemaRights::READ, PackageSchemaRights::CREATE, PackageSchemaRights::CHANGE, PackageSchemaRights::ARCHIVE] as $action) {
    $expect($refusedBy('service:sync', $action) === PackageSchemaRights::UNDECLARED && $refusedBy(RECORDS_OF_SITE_ALL, $action) === 'done', 'nothing declared: ' . $action);
}
$rights->declare('larena/clients', 'package.clients', read: 'shop.clients.read', create: 'shop.client.create');
$rights->declare('larena/clients', 'package.clients', read: 'shop.clients.read', create: 'shop.client.create');
$expect($refusedBy('service:sync', 'read') === 'done' && $refusedBy('service:sync', 'create') === 'done' && $refusedBy('service:sync', 'change') === PackageSchemaRights::UNDECLARED && $refusedBy('service:sync', 'archive') === PackageSchemaRights::UNDECLARED, 'the named rights open what they name');
$expect($refusedBy(RECORDS_OF_SITE_NONE, 'read') === 'done' && $refusedBy(RECORDS_OF_SITE_NONE, 'create') === 'access_denied' && $refusedBy(RECORDS_OF_SITE_MAIN, 'read') === 'access_denied', 'to whoever holds them');
// A schema a person registered under a package's name is not the package's.
$rights->declare('larena/clients', 'package.claimed', read: 'shop.clients.read');
$expect(!$sites->reaches('service:sync', 'package.claimed'), 'a name written by a person opens nothing');
foreach ([['larena/other', 'package.clients', 'shop.clients.read'], ['larena/storage', 'site.pages', 'shop.clients.read'], ['larena/clients', 'workbench.notes', 'shop.clients.read'],
    ['larena/clients', 'package.more', 'storage.record.read'], ['larena/clients', 'package.more', 'read'], ['clients', 'package.more', 'shop.clients.read'], ['larena/clients', 'package.clients', 'shop.other.read']] as [$package, $schemaId, $right]) {
    try {
        $rights->declare($package, $schemaId, read: $right);
        $expect(false, 'a wrong declaration is refused: ' . $package . ' ' . $schemaId . ' ' . $right);
    } catch (InvalidArgumentException) {
    }
}

// ===== The refusal: another site's and one that is not there, alike. =====
$refusal = static function (callable $call): string {
    try {
        $call();
    } catch (StorageRejected $refused) {
        return $refused->reasonCode . '|' . $refused->getMessage();
    }

    return 'done';
};
$expect($refusal(static fn () => $sites->assertSchema(RECORDS_OF_SITE_MAIN, 'shop.pages')) === $refusal(static fn () => $sites->assertSchema(RECORDS_OF_SITE_MAIN, 'nothing.here'))
    && str_starts_with($refusal(static fn () => $sites->assertSchema(RECORDS_OF_SITE_MAIN, 'shop.pages')), 'storage_schema_unknown|'), 'a schema');
$expect($refusal(static fn () => $sites->assertRecord(RECORDS_OF_SITE_MAIN, 'cart')) === $refusal(static fn () => $sites->assertRecord(RECORDS_OF_SITE_MAIN, 'nobody'))
    && str_starts_with($refusal(static fn () => $sites->assertRecord(RECORDS_OF_SITE_MAIN, 'cart')), 'storage_record_unknown|'), 'a record');
$expect($refusal(static fn () => $sites->assertScope(RECORDS_OF_SITE_MAIN, 'site:shop')) === $refusal(static fn () => $sites->assertScope(RECORDS_OF_SITE_MAIN, 'site:nowhere')), 'a site');

// The schema question every record path asks carries the site; the short token's answer comes first.
$tokens = new ShortTokenSchemas($connection, static fn (string $actor): ?string => $actor === RECORDS_OF_SITE_SHOP ? 'service:cabinet' : null, static fn (): bool => false, $sites);
$expect($tokens->reaches(RECORDS_OF_SITE_MAIN, 'main.pages') && !$tokens->reaches(RECORDS_OF_SITE_MAIN, 'shop.pages'), 'the versioned storage\'s question');
$expect($refusal(static fn () => $tokens->assertReachable(RECORDS_OF_SITE_MAIN, 'shop.pages')) !== 'done', 'and its refusal');
try {
    $tokens->assertReachable(RECORDS_OF_SITE_SHOP, 'main.pages');
    $expect(false, 'a closed schema is refused');
} catch (AccessMutationRejected $refused) {
    $expect($refused->reasonCode === ShortTokenSchemas::REFUSAL, 'by the token\'s own refusal');
}

// ===== The publication, whatever code calls it: the schema and the site it is published in. =====
$publication = new DatabasePublicationLifecycle($connection, sites: $sites);
foreach ([['shop.pages', 'site:main'], ['main.pages', 'site:shop'], ['nobody.pages', 'site:main'], ['main.pages', 'site:nowhere']] as [$schemaId, $site]) {
    foreach ([
        static fn () => $publication->publish($schemaId, 'home', $site, 'ru', 1, RECORDS_OF_SITE_MAIN),
        static fn () => $publication->unpublish($schemaId, 'home', $site, 'ru', RECORDS_OF_SITE_MAIN),
        static fn () => $publication->schedule($schemaId, 'home', $site, 'ru', 1, '2030-01-01 00:00:00', RECORDS_OF_SITE_MAIN),
        static fn () => $publication->archive($schemaId, 'home', $site, 'ru', RECORDS_OF_SITE_MAIN),
    ] as $call) {
        try {
            $call();
            $expect(false, 'published ' . $schemaId . ' in ' . $site);
        } catch (PublicationRejected $refused) {
            $expect($refused->reasonCode === SchemaSites::SCHEMA_REFUSAL, 'the publication of ' . $schemaId . ' in ' . $site . ': ' . $refused->reasonCode);
        }
    }
}

// ===== The closed list of the operations. =====
$declared = array_column(Yaml::parseFile(__DIR__ . '/../../operations.yaml')['operations'], 'name');
$listed = array_keys(OperationSites::TARGETS);
sort($declared);
sort($listed);
$expect($declared === $listed, 'every declared operation says what of a site it names: ' . json_encode([array_diff($declared, $listed), array_diff($listed, $declared)]));
$operations = new OperationSites($sites);
$ask = static fn (string $operation, string $actor, array $input): string => $refusal(static fn () => $operations->assert(
    new OperationDescriptor(name: $operation, executionMode: OperationExecutionMode::Sync),
    new OperationContext(actorId: $actor, correlationId: 'corr-site', metadata: $input),
));
$expect(str_starts_with($ask('storage.record.sweep_all', RECORDS_OF_SITE_ALL, []), 'storage_operation_site_undeclared|'), 'an operation that is not listed is refused to anybody');

// Each target of each operation, one at a time: the shop's or a missing one in its place is refused, alike.
$own = ['schemas' => 'main.pages', 'readable' => 'main.pages', 'records' => 'home', 'scopes' => 'site:main'];
$foreign = ['schemas' => 'shop.pages', 'readable' => 'shop.pages', 'records' => 'cart', 'scopes' => 'site:shop'];
$missing = ['schemas' => 'nothing.here', 'readable' => 'nothing.here', 'records' => 'nobody', 'scopes' => 'site:nowhere'];
$targets = 0;
foreach (OperationSites::TARGETS as $operation => $target) {
    $input = [];
    foreach (['schemas', 'readable', 'records', 'scopes'] as $kind) {
        foreach ($target[$kind] ?? [] as $key) {
            $input[$key] = $own[$kind];
        }
    }
    $everywhere = ($target['everywhere'] ?? false) === true;
    $expect(($ask($operation, RECORDS_OF_SITE_MAIN, $input) === 'done') === !$everywhere, $operation . ' in the person\'s own site');
    $expect($ask($operation, RECORDS_OF_SITE_ALL, $input) === 'done' && $ask($operation, 'system:scheduler', $input) === 'done', $operation . ' for one who works in every site');
    foreach (['schemas', 'readable', 'records', 'scopes'] as $kind) {
        foreach ($target[$kind] ?? [] as $key) {
            $theirs = $ask($operation, RECORDS_OF_SITE_MAIN, [$key => $foreign[$kind]] + $input);
            $expect($theirs !== 'done' && $theirs === $ask($operation, RECORDS_OF_SITE_MAIN, [$key => $missing[$kind]] + $input), $operation . ' by its ' . $key);
            $expect($ask($operation, RECORDS_OF_SITE_ALL, [$key => $foreign[$kind]] + $input) === 'done', $operation . ' by its ' . $key . ' for one who works in every site');
            ++$targets;
        }
    }
}
$expect($targets > 50, 'every target was asked: ' . $targets);
$expect(OperationSites::actionOf('storage.record.archive') === PackageSchemaRights::ARCHIVE && OperationSites::actionOf('storage.record.unarchive') === PackageSchemaRights::ARCHIVE
    && OperationSites::actionOf('storage.record.update') === PackageSchemaRights::CHANGE && OperationSites::actionOf('storage.record.create') === PackageSchemaRights::CREATE, 'which right an operation takes');
$expect($ask('storage.tree.move', RECORDS_OF_SITE_MAIN, ['record_id' => 'home', 'new_parent_record_id' => null]) === 'done', 'a move to the top names one record');
$expect($ask('storage.read.projection_explain', RECORDS_OF_SITE_MAIN, ['target' => 'site_node@v1', 'scope_ref' => 'site:main']) === 'done', 'a role reference is no schema');
foreach (OperationSites::TARGETS as $operation => $target) {
    foreach ($target['schemas'] ?? [] as $key) {
        $expect(str_starts_with($ask($operation, RECORDS_OF_SITE_MAIN, [$key => 'site_node@v1']), SchemaSites::SCHEMA_REFUSAL), $operation . ' takes no role reference for its ' . $key);
    }
}

// ===== A record's number: of a record that is not in the schema named, or that the person does not reach, it is said that there is none. =====
$connection->table('larena_storage_records')->insert(['record_id' => 'bound', 'schema_id' => 'main.bound']);
$connection->table('larena_storage_records')->insert(['record_id' => 'claimed', 'schema_id' => 'package.claimed']);
$said = static function (string $operation, string $actor, array $input) use ($operations): string {
    try {
        $operations->assert(new OperationDescriptor(name: $operation, executionMode: OperationExecutionMode::Sync), new OperationContext(actorId: $actor, correlationId: 'corr-record', metadata: $input));
    } catch (StorageRejected|AccessMutationRejected $refused) {
        return $refused::class . '|' . $refused->reasonCode . '|' . $refused->getMessage();
    }

    return 'done';
};
$asked = static function (callable $call) use ($connection): int {
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    $call();
    $connection->disableQueryLog();

    return count($connection->getQueryLog());
};
$none = StorageRejected::class . '|storage_record_unknown|storage_record_unknown';
$numbers = 0;
foreach ([['scope:main', 'scope:shop'], ['scope:main']] as $siteRefs) {
    $where = count($siteRefs) . ' sites: ';
    foreach (OperationSites::TARGETS as $operation => $target) {
        if (!isset($target['records'])) {
            continue;
        }
        $input = array_fill_keys($target['schemas'] ?? [], 'main.pages') + array_fill_keys($target['records'], 'home') + array_fill_keys($target['scopes'] ?? [], 'site:main');
        $expect($said($operation, RECORDS_OF_SITE_MAIN, $input) === 'done', $where . $operation);
        foreach ($target['records'] as $index => $key) {
            $schema = $target['schemas'][$index] ?? null;
            foreach (['nobody', 'client'] as $number) {
                $expect($said($operation, RECORDS_OF_SITE_MAIN, [$key => $number] + $input) === $none, $where . $operation . ' ' . $key . ' ' . $number . ': ' . $said($operation, RECORDS_OF_SITE_MAIN, [$key => $number] + $input));
            }
            foreach (['bound' => 'main.bound', 'claimed' => 'package.claimed'] as $number => $of) {
                $reached = $sites->reaches(RECORDS_OF_SITE_MAIN, $of);
                $expect($said($operation, RECORDS_OF_SITE_MAIN, [$key => $number] + $input) === ($schema === null && $reached ? 'done' : $none), $where . $operation . ' ' . $key . ' ' . $number);
            }
            if ($schema !== null) {
                // By the same queries.
                $expect($asked(static fn () => $said($operation, RECORDS_OF_SITE_MAIN, [$key => 'client'] + $input)) === $asked(static fn () => $said($operation, RECORDS_OF_SITE_MAIN, [$key => 'nobody'] + $input)), $where . $operation . ' ' . $key . ': as many queries');
                // One's own refusal by the right stays one.
                $expect(str_starts_with($said($operation, RECORDS_OF_SITE_MAIN, [$schema => 'package.clients', $key => 'client'] + $input), AccessMutationRejected::class . '|access_denied|')
                    || ($target['action'] ?? 'read') !== 'read', $where . $operation . ' of a package schema named, without its right');
                // The schema left out: the record is asked about by itself.
                $expect($said($operation, RECORDS_OF_SITE_MAIN, array_diff_key([$key => 'client'] + $input, [$schema => true])) === $none, $where . $operation . ' ' . $key . ' with no schema named');
            }
            ++$numbers;
        }
        // The rights of a package's schema do not make its record one of another schema.
        if (isset($target['schemas']) && count($siteRefs) === 2) {
            $theirs = array_fill_keys($target['schemas'], 'shop.pages') + array_fill_keys($target['records'], 'shop') + array_fill_keys($target['scopes'] ?? [], 'site:shop');
            $expect($said($operation, 'service:sync', $theirs) === 'done' && $said($operation, 'service:sync', [$target['records'][0] => 'client'] + $theirs) === $none, $operation . ' by one who may read the package\'s records');
        }
    }
}
$expect($numbers === 2 * array_sum(array_map(static fn (array $target): int => count($target['records'] ?? []), OperationSites::TARGETS)), 'every record an operation names was asked about: ' . $numbers);
$siteRefs = ['scope:main', 'scope:shop'];

// ===== The tree: three levels of the main site, with a page of the shop hung under it and a reference across. =====
$relations = new DatabaseRecordRelations($connection);
$tree = larena_storage_tree_descriptor();
$relations->define($tree, 'main.pages', 'about', 'home', RECORDS_OF_SITE_ALL);
$relations->define($tree, 'main.pages', 'team', 'about', RECORDS_OF_SITE_ALL);
$relations->define($tree, 'main.pages', 'jobs', 'team', RECORDS_OF_SITE_ALL);
$handlers = new RelationOperationHandlers($relations, sites: $operations);
$walk = static fn (string $operation, string $actor, array $input): array => $handlers->handle(
    RelationOperationHandlers::descriptors()[$operation],
    new OperationContext(actorId: $actor, correlationId: 'corr-tree', metadata: ['relation_key' => 'site_tree_parent'] + $input),
);
$answers = static fn (): array => [
    $walk('storage.tree.children', RECORDS_OF_SITE_MAIN, ['parent_record_id' => 'home']),
    $walk('storage.tree.children', RECORDS_OF_SITE_MAIN, ['parent_record_id' => 'home', 'budget' => 1]),
    $walk('storage.tree.ancestors', RECORDS_OF_SITE_MAIN, ['record_id' => 'jobs']),
    $walk('storage.relation.explain', RECORDS_OF_SITE_MAIN, ['record_id' => 'jobs']),
    $walk('storage.relation.resolve', RECORDS_OF_SITE_MAIN, ['from_record_id' => 'about']),
    $handlers->propose(RelationOperationHandlers::descriptors()['storage.tree.move'], new OperationContext(actorId: RECORDS_OF_SITE_MAIN, correlationId: 'corr-move',
        metadata: ['relation_key' => 'site_tree_parent', 'record_id' => 'home', 'new_parent_record_id' => null])),
];
$before = $answers();
$expect(array_column($before[2]['records'], 'from_record_id') === ['about', 'team'], 'the ancestors of a page three levels down: ' . json_encode($before[2]));
$expect($before[3]['path'] === 'home/about/team/jobs' && $before[3]['depth'] === 4, 'the whole path of one\'s own site');
// `cart` sorts between the main site's children, so a budget of one row would stop on it.
$relations->define($tree, 'shop.pages', 'cart', 'home', RECORDS_OF_SITE_ALL, 0);
$relations->define(new RelationDescriptor('site_tree_parent', RelationKind::Reference, RelationDeletePolicy::Restrict), 'main.pages', 'about', 'shop', RECORDS_OF_SITE_ALL);
$after = $answers();
$expect($after === $before, 'a page of another site changes nothing the person is told: ' . json_encode($after) . ' was ' . json_encode($before));
$expect($walk('storage.tree.children', RECORDS_OF_SITE_ALL, ['parent_record_id' => 'home'])['returned'] === 2
    && $walk('storage.relation.resolve', RECORDS_OF_SITE_ALL, ['from_record_id' => 'about'])['relations'] !== $before[4]['relations'], 'one who works in every site sees them');
$cart = $walk('storage.relation.explain', RECORDS_OF_SITE_SHOP, ['record_id' => 'cart']);
$expect($cart['path'] === '*/cart' && $cart['parent_record_id'] === '*' && $cart['depth'] === 2, 'an ancestor of another site is not named');
foreach ([['storage.tree.children', 'parent_record_id'], ['storage.tree.ancestors', 'record_id'], ['storage.relation.explain', 'record_id'], ['storage.relation.resolve', 'from_record_id']] as [$operation, $key]) {
    $expect($refusal(static fn () => $walk($operation, RECORDS_OF_SITE_MAIN, [$key => 'cart'])) === $refusal(static fn () => $walk($operation, RECORDS_OF_SITE_MAIN, [$key => 'nobody'])), $operation . ' of another site\'s record');
}

// ===== The site is asked as many times of a hundred rows as of two. =====
$siteRefs = ['scope:main', 'scope:shop'];
$queries = static function (callable $asked) use ($connection): int {
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    $asked();
    $connection->disableQueryLog();

    return count($connection->getQueryLog());
};
$reference = new RelationDescriptor('site_tree_parent', RelationKind::Reference, RelationDeletePolicy::Restrict);
$grown = static function (int $from, int $to) use ($connection, $relations, $tree, $reference): void {
    foreach (range($from, $to) as $number) {
        foreach (['main' => 'child', 'shop' => 'other'] as $site => $name) {
            $connection->table('larena_storage_records')->insert(['record_id' => $name . $number, 'schema_id' => $site . '.pages']);
            $relations->define($tree, $site . '.pages', $name . $number, $name . 's', RECORDS_OF_SITE_ALL);
            $relations->define($reference, 'main.pages', 'refers', $name . $number, RECORDS_OF_SITE_ALL);
            $connection->table('larena_storage_workbench_structures')->insert(['scope_ref' => 'scope:' . $site, 'storage_schema_id' => $site . '.many' . $number, 'adopted_schema_id' => null]);
            $connection->table('larena_storage_schema_versions')->insert(['schema_id' => $site . '.many' . $number, 'version' => 1, 'owner_package' => 'larena/storage', 'created_by' => RECORDS_OF_SITE_ALL]);
        }
        $connection->table('larena_storage_schema_versions')->insert(['schema_id' => 'package.many' . $number, 'version' => 1, 'owner_package' => 'larena/clients', 'created_by' => 'system:package:larena/clients']);
    }
};
foreach (['childs' => 'main.pages', 'others' => 'shop.pages', 'refers' => 'main.pages'] as $recordId => $schemaId) {
    $connection->table('larena_storage_records')->insert(['record_id' => $recordId, 'schema_id' => $schemaId]);
}
$counted = static fn (int $rows): array => [
    'children' => $queries(static fn () => $expect($walk('storage.tree.children', RECORDS_OF_SITE_MAIN, ['parent_record_id' => 'childs'])['returned'] === $rows, 'the children')),
    'references' => $queries(static fn () => $expect(count($walk('storage.relation.resolve', RECORDS_OF_SITE_MAIN, ['from_record_id' => 'refers'])['relations']) === $rows, 'the references')),
    'explained' => $queries(static fn () => $expect($walk('storage.relation.explain', RECORDS_OF_SITE_MAIN, ['record_id' => 'refers'])['reference_count'] === $rows, 'the count')),
    'schemas' => $queries(static fn () => $expect(count($sites->reached(RECORDS_OF_SITE_MAIN, array_merge(...array_map(
        static fn (int $number): array => ['main.many' . $number, 'shop.many' . $number, 'package.many' . $number], range(1, $rows))))) === $rows, 'the schemas')),
];
$grown(1, 1);
$few = $counted(1);
$grown(2, 50);
$many = $counted(50);
$expect($few === $many, 'the queries of a list grow with it: ' . json_encode([$few, $many]));

echo "RecordsOfSiteTest passed\n";
