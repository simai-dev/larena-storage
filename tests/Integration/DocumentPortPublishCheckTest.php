<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Larena\Storage\DocumentPort\DatabaseDocumentPorts;
use Larena\Storage\DocumentPort\DatabaseDocumentPortStore;
use Larena\Storage\DocumentPort\DocumentPort;
use Larena\Storage\DocumentPort\DocumentPortBinding;
use Larena\Storage\DocumentPort\DocumentPortElement;
use Larena\Storage\DocumentPort\DocumentPortRights;
use Larena\Storage\DocumentPort\DocumentPublishCheck;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/published-site-view-fixture.php';

// A page the site would not show is not published: before a publication the port asks the host's check
// (DocumentPublishCheck) about each language's document. A block the check names refuses the publication `invalid`
// with a diagnostic that carries the block's name and the words for the person; nothing is put out, and the draft
// stays exactly as it was saved. A document the check passes is published as before; with no check bound nothing is
// held back.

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
$workbench->createStructure($scope, ['structure_id' => 'workbench.pages', 'label' => 'Pages', 'fields' => [
    publishedSiteViewField('title', 10, 'string', 'public', ['max_length' => 200], false, true),
    publishedSiteViewField('document', 20, 'composition', 'public'),
]], $actor);
$document = static fn (string $locale, array $nodes): array => ['schema' => 'simai.composition.document', 'schema_version' => 1, 'id' => 'page',
    'profile' => 'ui-layout', 'locale' => $locale, 'root' => ['id' => 'root', 'type' => 'layout.page', 'slots' => ['default' => $nodes]]];
$paragraph = static fn (string $text): array => ['id' => 'p1', 'type' => 'content.paragraph', 'data' => ['content' => [['type' => 'text', 'value' => $text]]]];
$button = ['id' => 'b1', 'type' => 'element.button', 'data' => ['text' => 'Press']];
$record = $workbench->createRecord($scope, 'workbench.pages', ['title' => 'Команда', 'document' => ['ru' => $document('ru', [$paragraph('Начало')])]], $actor);
$target = ['level' => 'page', 'ref' => 'page:/team/'];
$binding = new DocumentPortBinding($scope, 'workbench.pages', $record->recordId, 'document', $site, $target, ['ru', 'en']);

// The host's check of this test: a button cannot be shown; it tells the block's name in the document's language.
$check = new class implements DocumentPublishCheck {
    /** @var list<array{string, string, string}> */
    public array $asked = [];

    public function refusals(DocumentPortBinding $binding, string $language, array $document): array
    {
        $this->asked[] = [$binding->recordId, $binding->fieldKey, $language];
        $found = [];
        foreach ($document['root']['slots']['default'] ?? [] as $node) {
            if (($node['type'] ?? null) === 'element.button') {
                $block = $language === 'ru' ? 'Кнопка' : 'Button';
                $found[] = ['code' => 'not-shown-on-site', 'path' => '/values/' . $language . '/root/slots/default', 'node' => $node['id'], 'type' => $node['type'], 'block' => $block,
                    'message' => $language === 'ru' ? 'Блок «' . $block . '» пока нельзя показать на сайте.' : 'The block «' . $block . '» cannot be shown on the site yet.',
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
$ports = new DatabaseDocumentPorts($connection, $workbench, $runtime['publication'], $rights, null, $check);
$port = static fn (): DocumentPort => $ports->open($binding, $actor);
$live = static fn (): array => $port()->send('document.load')['data']['published'] ?? [];
$keys = 0;
$save = static function (array $values) use ($port, &$keys): string {
    $loaded = $port()->send('document.load');
    $saved = $port()->send('document.save', ['values' => $values, 'expected_revision' => $loaded['data']['revision'], 'client_key' => 'save-' . (++$keys)]);
    storageViewExpect($saved['answer'] === 'applied', 'the draft is saved: ' . json_encode($saved));

    return (string) $saved['data']['revision'];
};
$publish = static function (string $revision, ?array $languages = null) use ($port, &$keys): array {
    $loaded = $port()->send('document.load');

    return $port()->send('document.publish', ['revision' => $revision, 'expected_published' => $loaded['data']['published']['id'] ?? null, 'client_key' => 'publish-' . (++$keys)]
        + ($languages === null ? [] : ['languages' => $languages]));
};

// A page the site shows is published as before, and the check was asked about the language's document.
$first = $save(['ru' => $document('ru', [$paragraph('Первая версия')])]);
$out = $publish($first);
storageViewExpect($out['answer'] === 'applied', 'a page the site shows is published: ' . json_encode($out));
storageViewExpect($check->asked !== [] && array_unique($check->asked, SORT_REGULAR) === [[$record->recordId, 'document', 'ru']],
    'the check is asked about this record\'s field, in the language the draft holds: ' . json_encode($check->asked));
$firstPublication = $out['data']['publication']['id'];

// A draft with a block the site cannot show is saved, and its publication is refused with the block's name.
$withButton = ['ru' => $document('ru', [$paragraph('Вторая версия'), $button]), 'en' => $document('en', [$paragraph('Second'), $button])];
$second = $save($withButton);
$refused = $publish($second);
storageViewExpect($refused['answer'] === 'refused' && $refused['reason'] === 'invalid', 'the publication is refused invalid: ' . json_encode($refused));
$found = $refused['data']['diagnostics'] ?? [];
storageViewExpect(count($found) === 2, 'one diagnostic for each language\'s block: ' . json_encode($found, JSON_UNESCAPED_UNICODE));
storageViewExpect($found[0]['code'] === 'not-shown-on-site' && $found[0]['severity'] === 'error' && $found[0]['language'] === 'ru' && $found[0]['node'] === 'b1'
    && $found[0]['type'] === 'element.button' && $found[0]['block'] === 'Кнопка' && str_contains($found[0]['message'], '«Кнопка»'),
    'the diagnostic names the block for the person, and the port owns severity and language: ' . json_encode($found[0], JSON_UNESCAPED_UNICODE));
storageViewExpect($found[1]['language'] === 'en' && $found[1]['block'] === 'Button' && !array_key_exists('inner', $found[1]), 'the other language in its own words; nothing but plain values passes');

// The host knows before a press: the applied save and the next load say what the check finds, beside the port's data.
$told = $port()->send('document.save', ['values' => $withButton, 'expected_revision' => $second, 'client_key' => 'save-' . (++$keys)]);
storageViewExpect($told['answer'] === 'applied' && array_column($told['not_shown'] ?? [], 'node') === ['b1', 'b1'] && !array_key_exists('not_shown', $told['data']),
    'an applied save names the blocks beside its data: ' . json_encode($told['not_shown'] ?? null, JSON_UNESCAPED_UNICODE));
$second = (string) $told['data']['revision'];
$opened = $port()->send('document.load');
storageViewExpect(array_column($opened['not_shown'] ?? [], 'block', 'language') === ['ru' => 'Кнопка', 'en' => 'Button'], 'and so does a load: ' . json_encode($opened['not_shown'] ?? null, JSON_UNESCAPED_UNICODE));

// Nothing was put out, and the draft is exactly what was saved.
$after = $port()->send('document.load')['data'];
storageViewExpect(($after['published']['id'] ?? null) === $firstPublication, 'the page out on the site is still the first publication: ' . json_encode($after['published'] ?? null));
storageViewExpect($after['revision'] === $second && $after['values'] == $withButton, 'the draft stays as saved');

// Publishing only a language whose document is fine asks only about it... here both hold the button, so English alone is refused too.
storageViewExpect($publish($second, ['en'])['answer'] === 'refused', 'one language with the block is refused as well');

// The block removed, the same page is published.
$third = $save(['ru' => $document('ru', [$paragraph('Третья версия')]), 'en' => $document('en', [$paragraph('Third')])]);
storageViewExpect($port()->send('document.load')['not_shown'] === [], 'a draft the site shows says so with an empty list');
$again = $publish($third);
storageViewExpect($again['answer'] === 'applied' && $again['data']['publication']['id'] !== $firstPublication, 'without the block the page is published: ' . json_encode($again));

// No check bound: nothing is held back (a host that draws nothing has nothing to say).
$bare = DocumentPort::bound(new DocumentPortElement($target, ['ru', 'en'], ['history', 'publish'], rights: ['save' => true, 'publish' => true]),
    new DatabaseDocumentPortStore($connection, $workbench, $runtime['publication'], $binding, $actor));
$loaded = $bare->send('document.load');
storageViewExpect(!array_key_exists('not_shown', $loaded), 'no check, no word of it in the answer');
$saved = $bare->send('document.save', ['values' => $withButton, 'expected_revision' => $loaded['data']['revision'], 'client_key' => 'bare-save']);
$free = $bare->send('document.publish', ['revision' => $saved['data']['revision'], 'expected_published' => $loaded['data']['published']['id'] ?? null, 'client_key' => 'bare-publish']);
storageViewExpect($free['answer'] === 'applied', 'with no check the port publishes as before: ' . json_encode($free));
$withBlock = $free['data']['publication']['id'];

// A rollback follows the same rule. The publication with the button went out past the check; a later one is fine.
$clean = $save(['ru' => $document('ru', [$paragraph('Четвёртая версия')]), 'en' => $document('en', [$paragraph('Fourth')])]);
$cleanOut = $publish($clean);
storageViewExpect($cleanOut['answer'] === 'applied', 'a clean page is out again: ' . json_encode($cleanOut));
$liveNow = $cleanOut['data']['publication']['id'];
$back = $port()->send('document.rollback', ['publication' => $withBlock, 'expected_published' => $liveNow, 'client_key' => 'rollback-' . (++$keys)]);
storageViewExpect($back['answer'] === 'refused' && $back['reason'] === 'invalid', 'a rollback to a publication the site would not show is refused: ' . json_encode($back));
$named = array_column($back['data']['diagnostics'] ?? [], 'block', 'language');
storageViewExpect(($named['ru'] ?? null) === 'Кнопка' && ($named['en'] ?? null) === 'Button' && ($back['data']['diagnostics'][0]['code'] ?? null) === 'not-shown-on-site',
    'with the same diagnostics that name the block: ' . json_encode($back['data'] ?? null, JSON_UNESCAPED_UNICODE));
storageViewExpect(($port()->send('document.load')['data']['published']['id'] ?? null) === $liveNow, 'the publication that is out stays out');
// A rollback to a publication the site shows goes through, with the check asked.
$fine = $port()->send('document.rollback', ['publication' => $again['data']['publication']['id'], 'expected_published' => $liveNow, 'client_key' => 'rollback-' . (++$keys)]);
storageViewExpect($fine['answer'] === 'applied' && $fine['data']['publication']['id'] !== $liveNow, 'a rollback to a page the site shows is applied: ' . json_encode($fine));

echo "DocumentPortPublishCheckTest passed.\n";
