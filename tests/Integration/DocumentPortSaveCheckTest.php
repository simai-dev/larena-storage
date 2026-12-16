<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Larena\Storage\DocumentPort\DatabaseDocumentPorts;
use Larena\Storage\DocumentPort\DocumentPortBinding;
use Larena\Storage\DocumentPort\DocumentPortRights;
use Larena\Storage\DocumentPort\DocumentSaveCanonical;
use Larena\Storage\DocumentPort\DocumentSaveCheck;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/published-site-view-fixture.php';

// A block the author may not put on the page is not kept: before a save the port asks the host's check
// (DocumentSaveCheck) about each language's document, for the person saving. What the check names refuses the save
// `invalid` with its diagnostics in the port's form; nothing is written and the draft stays as it was. The check is
// told what the draft held before, so a host can let a person keep what someone else put there. With no check bound
// nothing is held back.

$author = 'actor:admin:author';
$scope = 'scope:site-main';
$site = 'site:main';
$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$connection = $capsule->getConnection();
publishedSiteViewInstall($connection);
(require __DIR__ . '/../../database/migrations/platform/2026_11_20_000002_create_larena_storage_document_port_receipts_table.php')->up();
$runtime = publishedSiteViewRuntime($connection, new SqliteStorageViewDdl($connection), $author, $scope);
$workbench = $runtime['workbench'];
$workbench->createStructure($scope, ['structure_id' => 'workbench.pages', 'label' => 'Pages', 'fields' => [
    publishedSiteViewField('title', 10, 'string', 'public', ['max_length' => 200], false, true),
    publishedSiteViewField('document', 20, 'composition', 'public'),
]], $author);
$document = static fn (string $locale, array $nodes): array => ['schema' => 'simai.composition.document', 'schema_version' => 1, 'id' => 'page',
    'profile' => 'ui-layout', 'locale' => $locale, 'root' => ['id' => 'root', 'type' => 'layout.page', 'slots' => ['default' => $nodes]]];
$paragraph = static fn (string $text): array => ['id' => 'p1', 'type' => 'content.paragraph', 'data' => ['content' => [['type' => 'text', 'value' => $text]]]];
$record = $workbench->createRecord($scope, 'workbench.pages', ['title' => 'Новости', 'document' => ['ru' => $document('ru', [$paragraph('Начало')])]], $author);
$binding = new DocumentPortBinding($scope, 'workbench.pages', $record->recordId, 'document', $site, ['level' => 'page', 'ref' => 'page:/news/'], ['ru', 'en']);

// The host's check of this test: a paragraph that says «secret» may not be kept by this author.
$check = new class implements DocumentSaveCheck {
    /** @var list<array{string, string, string, list<string>}> */
    public array $asked = [];

    public function refusals(DocumentPortBinding $binding, string $actor, string $language, array $document, array $current): array
    {
        $this->asked[] = [$binding->recordId, $actor, $language, array_keys($current)];
        // What the draft (or, before a publication, the site) already holds is kept whoever put it there.
        if (str_contains((string) json_encode($current), 'secret')) {
            return [];
        }
        $found = [];
        foreach ($document['root']['slots']['default'] ?? [] as $node) {
            if (($node['data']['content'][0]['value'] ?? null) === 'secret') {
                $found[] = ['code' => 'source-not-allowed', 'path' => '/values/' . $language . '/root', 'node' => $node['id'], 'message' => 'Not yours',
                    'severity' => 'warning', 'language' => 'xx', 'inner' => ['not', 'scalar']];
            }
        }

        return $found;
    }
};
$rights = new class implements DocumentPortRights {
    public function rights(DocumentPortBinding $binding, string $actor): array
    {
        return ['save' => true, 'publish' => true];
    }
};
$ports = new DatabaseDocumentPorts($connection, $workbench, $runtime['publication'], $rights, null, null, $check);
$port = static fn () => $ports->open($binding, $author);
$keys = 0;
$save = static function (array $values) use ($port, &$keys): array {
    $loaded = $port()->send('document.load');

    return $port()->send('document.save', ['values' => $values, 'expected_revision' => $loaded['data']['revision'], 'client_key' => 'save-' . (++$keys)]);
};

// A document the check passes is saved, and the check was asked for this author with the draft's documents.
$kept = $save(['ru' => $document('ru', [$paragraph('Вторая версия')])]);
storageViewExpect($kept['answer'] === 'applied', 'a document the check passes is saved: ' . json_encode($kept));
storageViewExpect(json_encode($check->asked) === json_encode([[$record->recordId, $author, 'ru', ['ru']]]), 'the check is asked for the author, the language and the draft before: ' . json_encode($check->asked));
$revision = $kept['data']['revision'];

// A document the check refuses is not kept: invalid with the check's diagnostics, in the port's form.
$refused = $save(['ru' => $document('ru', [$paragraph('secret')]), 'en' => $document('en', [$paragraph('Fine')])]);
storageViewExpect($refused['answer'] === 'refused' && $refused['reason'] === 'invalid', 'the save is refused invalid: ' . json_encode($refused));
$found = $refused['data']['diagnostics'] ?? [];
storageViewExpect(count($found) === 1 && $found[0]['code'] === 'source-not-allowed' && $found[0]['severity'] === 'error' && $found[0]['language'] === 'ru'
    && $found[0]['node'] === 'p1' && $found[0]['message'] === 'Not yours' && !array_key_exists('inner', $found[0]),
    'the port owns severity and language, and nothing but plain values passes: ' . json_encode($found));
$after = $port()->send('document.load')['data'];
storageViewExpect($after['revision'] === $revision && ($after['values']['ru']['root']['slots']['default'][0]['data']['content'][0]['value'] ?? null) === 'Вторая версия'
    && !isset($after['values']['en']), 'nothing was written: ' . json_encode($after['values']));

// Without a check nothing is held back.
$plain = new DatabaseDocumentPorts($connection, $workbench, $runtime['publication'], $rights);
$loaded = $plain->open($binding, $author)->send('document.load');
$open = $plain->open($binding, $author)->send('document.save', ['values' => ['ru' => $document('ru', [$paragraph('secret')])], 'expected_revision' => $loaded['data']['revision'], 'client_key' => 'plain-1']);
storageViewExpect($open['answer'] === 'applied', 'with no check bound a save is not held back: ' . json_encode($open));


// Before a publication the check is asked again, for the one who publishes, with what the site shows as kept: the
// draft another writer saved past the check is not put out by a person who may not choose its source.
$publish = static function ($port, string $key): array {
    $loaded = $port->send('document.load')['data'];

    return $port->send('document.publish', ['client_key' => $key, 'revision' => $loaded['revision'], 'expected_published' => $loaded['published']['id'] ?? null]);
};
$check->asked = [];
$held = $publish($port(), 'publish-1');
storageViewExpect($held['answer'] === 'refused' && $held['reason'] === 'invalid' && ($held['data']['diagnostics'][0]['code'] ?? null) === 'source-not-allowed',
    'a publication of a source the publisher may not choose is refused: ' . json_encode($held));
storageViewExpect(json_encode($check->asked) === json_encode([[$record->recordId, $author, 'ru', []]]), 'the publication asks with what the site shows (nothing yet): ' . json_encode($check->asked));
storageViewExpect(($port()->send('document.load')['data']['published'] ?? null) === null, 'nothing was published');
// Once the site shows it (published by someone the host lets), a later publication keeps it.
$out = $publish($plain->open($binding, $author), 'plain-publish-1');
storageViewExpect($out['answer'] === 'applied', 'with no check bound the publication goes: ' . json_encode($out));
$again = $publish($port(), 'publish-2');
storageViewExpect($again['answer'] === 'applied', 'what the site already shows is published again: ' . json_encode($again));

// A check that is also the host's form (DocumentSaveCanonical): each document the save writes is put in the host's
// words first (here «host» becomes «larena/storage»), the check sees it so, and the draft keeps it so.
$formed = new class implements DocumentSaveCheck, DocumentSaveCanonical {
    /** @var list<string> */
    public array $seen = [];

    public function canonical(DocumentPortBinding $binding, string $actor, string $language, array $document): array
    {
        return json_decode(str_replace('"host"', '"larena\\/storage"', (string) json_encode($document)), true);
    }

    public function refusals(DocumentPortBinding $binding, string $actor, string $language, array $document, array $current): array
    {
        $this->seen[] = $document['root']['slots']['default'][0]['data']['content'][0]['value'] ?? '';

        return [];
    }
};
$shaping = new DatabaseDocumentPorts($connection, $workbench, $runtime['publication'], $rights, null, null, $formed);
$loaded = $shaping->open($binding, $author)->send('document.load');
$shaped = $shaping->open($binding, $author)->send('document.save', ['values' => ['ru' => $document('ru', [$paragraph('host')])], 'expected_revision' => $loaded['data']['revision'], 'client_key' => 'form-1']);
storageViewExpect($shaped['answer'] === 'applied', 'a document in the host\'s form is saved: ' . json_encode($shaped));
storageViewExpect($formed->seen === ['larena/storage'], 'the check sees the document as it is kept: ' . json_encode($formed->seen));
$stored = $shaping->open($binding, $author)->send('document.load')['data']['values']['ru']['root']['slots']['default'][0]['data']['content'][0]['value'] ?? null;
storageViewExpect($stored === 'larena/storage', 'the draft keeps the host\'s form: ' . json_encode($stored));

// The host's form is held to the element's limits again: a document that fits as sent but not as kept is refused
// too-large, and nothing is written.
$sent = $document('ru', [$paragraph('host')]);
$tight = new DocumentPortBinding($scope, 'workbench.pages', $record->recordId, 'document', $site, ['level' => 'page', 'ref' => 'page:/news/'], ['ru', 'en'],
    ['max_nodes' => 100, 'max_bytes' => \Larena\Property\Runtime\CompositionDocument::bytes($sent) + 2]);
$before = $shaping->open($tight, $author)->send('document.load')['data'];
$seenBefore = count($formed->seen);
$over = $shaping->open($tight, $author)->send('document.save', ['values' => ['ru' => $sent], 'expected_revision' => $before['revision'], 'client_key' => 'form-2']);
storageViewExpect($over['answer'] === 'refused' && $over['reason'] === 'too-large' && ($over['data']['diagnostics'][0]['code'] ?? null) === 'max-bytes',
    'a document over the limit as the host keeps it is refused: ' . json_encode($over));
storageViewExpect(count($formed->seen) === $seenBefore, 'the save check is not asked of a document over the limit');
storageViewExpect($shaping->open($tight, $author)->send('document.load')['data']['revision'] === $before['revision'], 'nothing was written');

echo "DocumentPortSaveCheckTest OK\n";
