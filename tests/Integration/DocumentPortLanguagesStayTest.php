<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Larena\Storage\DocumentPort\DatabaseDocumentPortStore;
use Larena\Storage\DocumentPort\DocumentPortBinding;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/published-site-view-fixture.php';

// A publication of the page editor leaves out the languages that have no document at its revision. Such a language
// is taken down only when the page has nothing else to show there: the site's main language and a language whose
// live revision has the record's fields translated stay live at the revision they had (the site shows the page's
// text as before); a language with neither is taken down, as before.

$actor = 'actor:admin:editor';
$scope = 'scope:site-main';
$site = 'site:main';
$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$connection = $capsule->getConnection();
publishedSiteViewInstall($connection);
(require __DIR__ . '/../../database/migrations/platform/2026_11_20_000002_create_larena_storage_document_port_receipts_table.php')->up();
$runtime = publishedSiteViewRuntime($connection, new SqliteStorageViewDdl($connection), $actor, $scope);
$workbench = $runtime['workbench'];
$publication = $runtime['publication'];
$workbench->createStructure($scope, ['structure_id' => 'workbench.pages', 'label' => 'Pages', 'fields' => [
    publishedSiteViewField('title', 10, 'string', 'public', ['max_length' => 200], false, true),
    publishedSiteViewField('document', 20, 'composition', 'public'),
]], $actor);
$schemaId = $workbench->readStructure($scope, 'workbench.pages', $actor)->schema->schemaId;

$document = static fn (string $locale): array => ['schema' => 'simai.composition.document', 'schema_version' => 1, 'id' => 'page',
    'profile' => 'ui-layout', 'locale' => $locale, 'root' => ['id' => 'root', 'type' => 'layout.page', 'slots' => ['default' => [
        ['id' => 'p1', 'type' => 'content.paragraph', 'data' => ['content' => [['type' => 'text', 'value' => 'Text ' . $locale]]]],
    ]]]];
$row = static fn (string $recordId, int $revision): string => (string) $connection->table('larena_storage_record_versions')
    ->where('schema_id', $schemaId)->where('record_id', $recordId)->where('revision', $revision)->value('id');
$live = static function (string $recordId) use ($publication, $schemaId, $site): array {
    $out = [];
    foreach (['ru', 'en', 'de', 'fr'] as $language) {
        $head = $publication->head($schemaId, $recordId, $site, $language);
        $out[$language] = $head?->isPublished() === true ? $head->publishedRevision : null;
    }

    return $out;
};

// The page is live in four languages at its first revision: ru is the site's main language, de has the title
// translated, fr has neither.
$first = $workbench->createRecord($scope, 'workbench.pages', ['title' => 'Команда', 'document' => ['ru' => $document('ru'), 'en' => $document('en'),
    'de' => $document('de'), 'fr' => $document('fr')]], $actor);
$runtime['localized']->write($schemaId, $first->recordId, $first->revision, 'de', ['title' => 'Mannschaft'], ['title'], $actor);
$binding = new DocumentPortBinding($scope, 'workbench.pages', $first->recordId, 'document', $site, ['level' => 'page', 'ref' => 'page:/team/'], ['ru', 'en', 'de', 'fr']);
$store = new DatabaseDocumentPortStore($connection, $workbench, $publication, $binding, $actor, $runtime['localized']);
$store->publish($row($first->recordId, $first->revision), ['ru', 'en', 'de', 'fr'], null, ['intent' => 'document.publish', 'client_key' => 'first', 'params_hash' => 'h1']);
storageViewExpect($live($first->recordId) === ['ru' => $first->revision, 'en' => $first->revision, 'de' => $first->revision, 'fr' => $first->revision],
    'every language is live at the first revision: ' . json_encode($live($first->recordId)));

// The next draft keeps a document in English only, and is published in English.
$second = $workbench->updateRecord($scope, 'workbench.pages', $first->recordId, $first->revision, ['title' => 'Команда', 'document' => ['en' => $document('en')]], $actor);
$made = $store->publish($row($second->recordId, $second->revision), ['en'], null, ['intent' => 'document.publish', 'client_key' => 'second', 'params_hash' => 'h2']);
storageViewExpect($made['languages'] === ['en'], 'the publication is the English one: ' . json_encode($made));
$after = $live($first->recordId);
storageViewExpect($after['en'] === $second->revision, 'English is live at the new revision');
storageViewExpect($after['ru'] === $first->revision, 'the main language stays live at the revision it had: ' . json_encode($after));
storageViewExpect($after['de'] === $first->revision, 'a language with translated fields stays live at the revision it had: ' . json_encode($after));
storageViewExpect($after['fr'] === null, 'a language with no document and no translation is taken down: ' . json_encode($after));

// Without the translations at hand only the main language stands.
$third = $workbench->updateRecord($scope, 'workbench.pages', $second->recordId, $second->revision, ['title' => 'Команда', 'document' => ['en' => $document('en'), 'fr' => $document('fr')]], $actor);
$bare = new DatabaseDocumentPortStore($connection, $workbench, $publication, $binding, $actor);
$bare->publish($row($third->recordId, $third->revision), ['en'], null, ['intent' => 'document.publish', 'client_key' => 'third', 'params_hash' => 'h3']);
$last = $live($first->recordId);
storageViewExpect($last['ru'] === $first->revision && $last['de'] === null && $last['en'] === $third->revision, 'without translations only the main language stands: ' . json_encode($last));

echo "DocumentPortLanguagesStayTest passed.\n";
