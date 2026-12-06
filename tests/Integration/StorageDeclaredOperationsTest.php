<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/record-relation-schema.php';
require_once __DIR__ . '/../Support/localized-value-schema.php';
require_once __DIR__ . '/../Support/publication-schema.php';
require_once __DIR__ . '/../Support/storage-operation-runtime.php';

use Larena\Storage\Runtime\DatabaseLocalizedValues;
use Larena\Storage\Runtime\DatabasePublicationLifecycle;
use Larena\Storage\Runtime\DatabaseRecordRelations;
use Larena\Storage\Runtime\DatabaseStructureRoleRegistry;
use Larena\Storage\Runtime\LocaleOperationHandlers;
use Larena\Storage\Runtime\PublicationOperationHandlers;
use Larena\Storage\Runtime\RelationOperationHandlers;
use Larena\Storage\Runtime\StructureRoleOperationHandlers;

// The structure role, relation, locale and publication operations that only a shared test reached (the
// TZ-against-code slice 2026-12-06), each run once directly through the declared registry: the declared access
// code is asked, the handler answers, and a refusal comes back as a failed result with nothing written.
$expect = larena_storage_operation_expect(...);
$payload = larena_storage_operation_payload(...);
$denied = 'actor:denied';

// --- Structure roles -------------------------------------------------------------------------------------------
$roleConnection = larena_storage_structure_role_connection();
$roles = new DatabaseStructureRoleRegistry($roleConnection);
$ops = larena_storage_operation_runtime(
    ['storage.handler.structure_role' => static fn (): StructureRoleOperationHandlers => new StructureRoleOperationHandlers($roles)],
    $roleConnection,
    [$denied],
);
$role = [
    'role_code' => 'site_node', 'role_version' => 1, 'title' => 'Site node', 'lifecycle' => 'plain',
    'owner_package' => 'larena/storage',
    'required_fields' => [['key' => 'slug', 'type' => 'string'], ['key' => 'title', 'type' => 'string']],
    'optional_fields' => [['key' => 'description', 'type' => 'string']],
    'required_relations' => [],
];

// storage.role.register: registered once; the same code and version again is refused; a denied actor writes nothing.
$registered = $payload($ops->run('storage.role.register', $role), 'storage.role.register');
$expect(($registered['role']['role_code'] ?? null) === 'site_node', 'the registered role comes back');
$expect($ops->gate->asked === ['storage.role.manage'], 'the gate is asked for storage.role.manage');
$expect(!$ops->run('storage.role.register', $role)->successful(), 'the same role version twice is refused');
$expect(!$ops->run('storage.role.register', ['role_code' => 'other'] + $role, $denied)->successful(), 'a denied actor cannot register');
$expect($roles->read('other@v1') === null, 'the denied registration wrote nothing');
$expect(count($roles->list()) === 1, 'one role is registered');

// storage.role.validate_structure: a conforming structure and one missing a required field.
$good = [['key' => 'slug', 'type' => 'string'], ['key' => 'title', 'type' => 'string']];
$report = $payload($ops->run('storage.role.validate_structure', ['role_ref' => 'site_node@v1', 'schema_id' => 'site.pages', 'fields' => $good]), 'validate');
$expect($report['report']['conforms'] === true, 'a structure with every required field conforms: ' . json_encode($report));
$bad = $payload($ops->run('storage.role.validate_structure', ['role_ref' => 'site_node@v1', 'schema_id' => 'site.pages', 'fields' => [['key' => 'slug', 'type' => 'string']]]), 'validate');
$expect($bad['report']['conforms'] === false && $bad['report']['missing_fields'] === ['title'], 'the missing field is named');

// storage.role.bind_structure: binds a conforming structure; a non-conforming one and a denied actor are refused.
$bind = ['role_ref' => 'site_node@v1', 'schema_id' => 'site.pages', 'scope_ref' => 'site:main', 'fields' => $good];
$expect(!$ops->run('storage.role.bind_structure', $bind, $denied)->successful(), 'a denied actor cannot bind');
$expect(!$ops->run('storage.role.bind_structure', ['schema_id' => 'site.news', 'fields' => [['key' => 'slug', 'type' => 'string']]] + $bind)->successful(), 'a structure that does not conform is not bound');
$bound = $payload($ops->run('storage.role.bind_structure', $bind), 'bind');
$expect($bound['binding']['schema_id'] === 'site.pages' && $bound['binding']['status'] === 'active', 'the binding is active');

// storage.role.list_structures: the bound structure, and nothing in another scope.
$listed = $payload($ops->run('storage.role.list_structures', ['scope_ref' => 'site:main', 'role_ref' => 'site_node@v1']), 'list');
$expect(array_column($listed['bindings'], 'schema_id') === ['site.pages'], 'the bound structure is listed');
$other = $payload($ops->run('storage.role.list_structures', ['scope_ref' => 'site:other']), 'list');
$expect($other['bindings'] === [], 'another scope has no bindings');

// storage.role.explain: the fields, requirements and the binding count; an unknown role says it does not exist.
$explained = $payload($ops->run('storage.role.explain', ['role_ref' => 'site_node@v1']), 'explain');
$expect($explained['exists'] === true && $explained['active_binding_count'] === 1, 'the role explains its binding');
$expect(array_column($explained['required_fields'], 'key') === ['slug', 'title'], 'the role explains its required fields');
$expect($payload($ops->run('storage.role.explain', ['role_ref' => 'absent@v1']), 'explain')['exists'] === false, 'an unknown role does not exist');

// --- Relations and the tree -------------------------------------------------------------------------------------
$relationConnection = larena_storage_relation_connection();
$relations = new DatabaseRecordRelations($relationConnection);
$relations->define(larena_storage_tree_descriptor(), 'site.pages', 'sales', 'company', 'actor:admin');
$relations->define(larena_storage_tree_descriptor(), 'site.pages', 'field', 'sales', 'actor:admin');
$relations->define(larena_storage_tree_descriptor(), 'site.pages', 'inside', 'field', 'actor:admin');
$relations->define(larena_storage_reference_descriptor(), 'site.pages', 'inside', 'space-1', 'actor:admin');
$ops = larena_storage_operation_runtime(
    ['storage.handler.relation' => static fn (): RelationOperationHandlers => new RelationOperationHandlers($relations)],
    $relationConnection,
    [$denied],
);

// storage.relation.resolve: the edges a record has under one relation.
$resolved = $payload($ops->run('storage.relation.resolve', ['relation_key' => 'doc_space_ref', 'from_record_id' => 'inside']), 'resolve');
$expect(array_column($resolved['relations'], 'to_record_id') === ['space-1'], 'the reference resolves to its target');
$expect($ops->gate->asked === ['storage.relation.read'], 'the gate is asked for storage.relation.read');
$expect(!$ops->run('storage.relation.resolve', ['relation_key' => 'doc_space_ref', 'from_record_id' => 'inside'], $denied)->successful(), 'a denied actor resolves nothing');

// storage.tree.ancestors: nearest last; a root child has none.
$ancestors = $payload($ops->run('storage.tree.ancestors', ['relation_key' => 'site_tree_parent', 'record_id' => 'inside']), 'ancestors');
$expect(array_column($ancestors['records'], 'from_record_id') === ['sales', 'field'], 'ancestors read nearest last: ' . json_encode($ancestors));
$root = $payload($ops->run('storage.tree.ancestors', ['relation_key' => 'site_tree_parent', 'record_id' => 'sales']), 'ancestors');
$expect($root['records'] === [], 'a root child has no ancestors');

// storage.relation.explain: the tree edge, the path, the parent and the delete policy's audit catalogue.
$edge = $payload($ops->run('storage.relation.explain', ['relation_key' => 'site_tree_parent', 'record_id' => 'inside']), 'explain');
$expect($edge['has_tree_edge'] === true && $edge['parent_record_id'] === 'field' && $edge['path'] === 'company/sales/field/inside', 'the edge is explained: ' . json_encode($edge));
$none = $payload($ops->run('storage.relation.explain', ['relation_key' => 'site_tree_parent', 'record_id' => 'company']), 'explain');
$expect($none['has_tree_edge'] === false && $none['parent_record_id'] === null, 'a root has no tree edge');

// --- Localized values -------------------------------------------------------------------------------------------
$localeConnection = larena_storage_localized_connection();
$values = new DatabaseLocalizedValues($localeConnection);
$ops = larena_storage_operation_runtime(
    ['storage.handler.locale' => static fn (): LocaleOperationHandlers => new LocaleOperationHandlers($values)],
    $localeConnection,
    [$denied],
);
$target = ['schema_id' => 'site.pages', 'record_id' => 'node-1', 'revision' => 1];
$fields = ['title', 'description'];

// storage.locale.write: the access code is asked, an unknown locale and a denied actor write nothing.
$written = $payload($ops->run('storage.locale.write', $target + ['locale' => 'en', 'values' => ['title' => 'Home', 'description' => 'Front'], 'localized_field_keys' => $fields]), 'write');
$expect($written['written'] !== [], 'English is written');
$expect($ops->gate->asked === ['storage.locale.write'], 'the gate is asked for storage.locale.write');
$expect(!$ops->run('storage.locale.write', $target + ['locale' => 'not a locale!', 'values' => ['title' => 'x'], 'localized_field_keys' => $fields])->successful(), 'an unknown locale is refused');
$expect(!$ops->run('storage.locale.write', $target + ['locale' => 'de', 'values' => ['title' => 'Start'], 'localized_field_keys' => $fields], $denied)->successful(), 'a denied actor writes nothing');
$payload($ops->run('storage.locale.write', $target + ['locale' => 'ru', 'values' => ['title' => 'Главная'], 'localized_field_keys' => $fields]), 'write');

// storage.locale.read: the values of one locale.
$read = $payload($ops->run('storage.locale.read', $target + ['locale' => 'ru']), 'read');
$expect(array_column($read['values'], 'field_key') === ['title'], 'Russian has its title: ' . json_encode($read));
$expect($payload($ops->run('storage.locale.read', $target + ['locale' => 'de']), 'read')['values'] === [], 'the denied German write left nothing');

// storage.locale.coverage: the share of filled fields per declared locale.
$coverage = $payload($ops->run('storage.locale.coverage', $target + ['declared_locales' => ['en', 'ru'], 'localized_field_keys' => $fields]), 'coverage');
$perLocale = array_column($coverage['per_locale'], null, 'locale');
$expect($coverage['complete'] === false && $perLocale['en']['complete'] === true, 'English is complete: ' . json_encode($coverage));
$expect($perLocale['ru']['missing'] === ['description'], 'Russian misses its description');

// storage.locale.explain: which locales the revision has stored.
$explainedLocales = $payload($ops->run('storage.locale.explain', $target), 'explain');
$stored = $explainedLocales['stored_locales'];
sort($stored);
$expect($stored === ['en', 'ru'] && $explainedLocales['value_count'] === 3, 'the stored locales are explained: ' . json_encode($explainedLocales));

// --- Publication ------------------------------------------------------------------------------------------------
$publicationConnection = larena_storage_publication_connection();
$publication = new DatabasePublicationLifecycle($publicationConnection);
$ops = larena_storage_operation_runtime(
    ['storage.handler.publication' => static fn (): PublicationOperationHandlers => new PublicationOperationHandlers($publication)],
    $publicationConnection,
    [$denied],
);
$page = ['schema_id' => 'site.pages', 'record_id' => 'node-1', 'scope_ref' => 'site:main', 'locale' => 'en'];
$publication->publish('site.pages', 'node-1', 'site:main', 'en', 1, 'actor:editor');
$publication->publish('site.pages', 'node-1', 'site:main', 'en', 2, 'actor:editor');

// storage.publication.head: the current published revision.
$head = $payload($ops->run('storage.publication.head', $page), 'head');
$expect($head['state']['state'] === 'published' && $head['state']['published_revision'] === 2, 'the head is revision 2: ' . json_encode($head));

// storage.publication.archive: a denied actor changes nothing; archiving moves the state.
$expect(!$ops->run('storage.publication.archive', $page, $denied)->successful(), 'a denied actor cannot archive');
$archived = $payload($ops->run('storage.publication.archive', $page), 'archive');
$expect($archived['state']['state'] === 'archived', 'the page is archived');
$expect(in_array('storage.publication.archive', $ops->gate->asked, true), 'the gate is asked for storage.publication.archive');
// Archiving is allowed from every state, so a second archive keeps the page archived; a transition the matrix does
// not allow from archived (unpublish) is refused.
$again = $payload($ops->run('storage.publication.archive', $page), 'archive');
$expect($again['state']['state'] === 'archived', 'archiving an archived page keeps it archived');
$expect(!$ops->run('storage.publication.unpublish', $page)->successful(), 'an archived page cannot be unpublished');

// storage.publication.history: every transition in order, a page at a time.
$history = $payload($ops->run('storage.publication.history', $page), 'history');
$expect(array_column($history['transitions'], 'transition') === ['publish', 'publish', 'archive', 'archive'], 'the history is in order: ' . json_encode(array_column($history['transitions'], 'transition')));
$limited = $payload($ops->run('storage.publication.history', $page + ['limit' => 2]), 'history');
$expect(count($limited['transitions']) === 2, 'the limit is kept');

// storage.publication.explain: why the page is or is not visible.
$why = $payload($ops->run('storage.publication.explain', $page), 'explain');
$expect($why['exists'] === true && $why['state'] === 'archived' && $why['transition_count'] === 4, 'the state is explained: ' . json_encode($why));
$expect($payload($ops->run('storage.publication.explain', ['record_id' => 'node-2'] + $page), 'explain')['exists'] === false, 'an unpublished page is explained as absent');

echo "Storage declared operations passed.\n";
