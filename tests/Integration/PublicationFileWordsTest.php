<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Larena\Storage\Contracts\PublicationFileReach;
use Larena\Storage\DocumentPort\DatabaseDocumentPorts;
use Larena\Storage\DocumentPort\DocumentPort;
use Larena\Storage\DocumentPort\DocumentPortBinding;
use Larena\Storage\DocumentPort\DocumentPortRights;
use Larena\Storage\Runtime\PublicationFileWords;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/published-site-view-fixture.php';

// What a person is told of the files of a publication: the sentences, in both languages; the page editor's port carries
// them beside its own data, also for the same press sent again; without an application to ask, or when it fails, the
// publication is made and answered as before.

$words = static function (string $locale, ?PublicationFileReach $reach, array &$failures = []): PublicationFileWords {
    $loader = new ArrayLoader();
    $loader->addMessages($locale, 'admin', require __DIR__ . '/../../resources/lang/' . $locale . '/admin.php', 'larena-storage');

    return new PublicationFileWords(static fn (): ?PublicationFileReach => $reach, new Translator($loader, $locale),
        static function (Throwable $failure) use (&$failures): void {
            $failures[] = $failure->getMessage();
        });
};
$reach = new class implements PublicationFileReach {
    /** @var list<array{files: int, guests: bool, nobody: int, spaces: int, space: string|null}> */
    public array $found = [];
    /** @var list<array{0: string, 1: string, 2: list<array<string, mixed>>}> */
    public array $asked = [];
    public bool $fails = false;

    public function outOfReach(string $actor, string $site, array $records): array
    {
        $this->asked[] = [$actor, $site, $records];

        return $this->fails ? throw new RuntimeException('reach_unreadable') : $this->found;
    }

    /** @return list<array{0: string, 1: string, 2: list<array<string, mixed>>}> what was asked since the list was emptied */
    public function asked(): array
    {
        return $this->asked;
    }
};
$record = static fn (string $id, string $site = 'site:one', string $locale = 'ru'): array => ['schema_id' => 'pages', 'record_id' => $id, 'site' => $site, 'locale' => $locale, 'revision' => 2];
$found = static fn (int $files, bool $guests, int $nobody, int $spaces, ?string $space): array => ['files' => $files, 'guests' => $guests, 'nobody' => $nobody, 'spaces' => $spaces, 'space' => $space];

foreach ([
    [$found(2, true, 0, 1, 'Штат'), 'Гости не увидят файлов: 2. Они закреплены за закрытым пространством «Штат».', 'Files guests will not see: 2. They are kept for the closed space “Штат”.'],
    [$found(1, true, 0, 1, null), 'Гости не увидят файлов: 1. Он закреплён за закрытым пространством.', 'Files guests will not see: 1. It is kept for a closed space.'],
    [$found(3, false, 0, 2, null), 'Не все, кто читает страницу, увидят файлы: 3. Они закреплены за закрытыми пространствами.', 'Files not every reader of the page will see: 3. They are kept for closed spaces.'],
    [$found(1, false, 1, 1, null), 'Читатели страницы не увидят файлов: 1. Он закрыт для всех читателей сайта.', 'Files the page\'s readers will not see: 1. It is closed to every reader of the site.'],
    [$found(2, true, 1, 2, null), 'Гости не увидят файлов: 2.', 'Files guests will not see: 2.'],
] as [$one, $ru, $en]) {
    $reach->found = [$one];
    foreach (['ru' => $ru, 'en' => $en] as $locale => $expected) {
        $said = $words($locale, $reach)->of('actor', [$record('a')]);
        storageViewExpect($said === $expected, $locale . ': ' . $said);
    }
}
storageViewExpect($words('ru', $reach)->of('actor', [$record('a'), $record('a', locale: 'en')]) === 'Гости не увидят файлов: 2.', 'one page in two languages is one page');

// Several pages are told as the number of those with such files, over every site they are of.
$reach->asked = [];
$said = $words('ru', $reach)->of('actor', [$record('a'), $record('b'), $record('c', 'site:two')]);
storageViewExpect($said === 'Страниц, где не все читатели увидят файлы: 2. Эти файлы закреплены за закрытыми пространствами.', $said);
storageViewExpect(array_map(static fn (array $one): array => [$one[1], count($one[2])], $reach->asked()) === [['site:one', 2], ['site:two', 1]], 'each site is asked once');

// Nothing to say, nobody to ask, a failure.
$reach->found = [];
storageViewExpect($words('ru', $reach)->of('actor', [$record('a')]) === '', 'no such files');
storageViewExpect($words('ru', null)->of('actor', static fn (): array => throw new RuntimeException('not asked')) === '', 'with nobody to ask nothing is read');
$failures = [];
$reach->fails = true;
storageViewExpect($words('ru', $reach, $failures)->of('actor', [$record('a')]) === '' && $failures === ['reach_unreadable'], 'a failure is reported and says nothing');
$reach->fails = false;

// The page editor's port.
$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$connection = $capsule->getConnection();
publishedSiteViewInstall($connection);
(require __DIR__ . '/../../database/migrations/platform/2026_11_20_000002_create_larena_storage_document_port_receipts_table.php')->up();
$actor = 'actor:admin:editor';
$scope = 'scope:site-main';
$runtime = publishedSiteViewRuntime($connection, new SqliteStorageViewDdl($connection), $actor, $scope);
$workbench = $runtime['workbench'];
$workbench->createStructure($scope, ['structure_id' => 'workbench.pages', 'label' => 'Pages', 'fields' => [
    publishedSiteViewField('title', 10, 'string', 'public', ['max_length' => 200], false, true),
    publishedSiteViewField('document', 20, 'composition', 'public'),
]], $actor);
// A record before it, so that a version's row and the record's own revision are different numbers.
$workbench->createRecord($scope, 'workbench.pages', ['title' => 'Другая'], $actor);
$page = ['schema' => 'simai.composition.document', 'schema_version' => 1, 'id' => 'page', 'profile' => 'ui-layout', 'locale' => 'ru',
    'root' => ['id' => 'root', 'type' => 'layout.page', 'slots' => ['default' => [['id' => 'p1', 'type' => 'content.paragraph', 'data' => ['content' => [['type' => 'text', 'value' => 'Начало']]]]]]]];
$made = $workbench->createRecord($scope, 'workbench.pages', ['title' => 'Команда', 'document' => ['ru' => $page]], $actor);
$binding = new DocumentPortBinding($scope, 'workbench.pages', $made->recordId, 'document', 'site:main', ['level' => 'page', 'ref' => 'page:/team/'], ['ru', 'en']);
$rights = new class implements DocumentPortRights {
    public function rights(DocumentPortBinding $binding, string $actor): array
    {
        return ['save' => true, 'publish' => true];
    }
};
$port = static fn (?PublicationFileWords $files): DocumentPort => (new DatabaseDocumentPorts($connection, $workbench, $runtime['publication'], $rights, files: $files))->open($binding, $actor);
$head = static fn (): array => $port(null)->send('document.load')['data'];
$press = static fn (string $key): array => ['client_key' => $key, 'revision' => $head()['revision'], 'expected_published' => $head()['published']['id'] ?? null];

$plain = $port(null)->send('document.publish', $press('one'));
storageViewExpect($plain['answer'] === 'applied' && array_keys($plain) === ['answer', 'data'], 'without words the answer is the contract\'s: ' . json_encode($plain));
$reach->found = [$found(1, true, 0, 1, null)];
$reach->asked = [];
$pressed = $press('two');
$told = $port($words('ru', $reach))->send('document.publish', $pressed);
storageViewExpect(($told['said'] ?? null) === 'Гости не увидят файлов: 1. Он закреплён за закрытым пространством.', json_encode($told) ?: '');
storageViewExpect(array_keys($told['data']) === ['publication'], 'the port\'s own data stays as it is');
[$asker, $site, $asked] = $reach->asked()[0];
storageViewExpect([$asker, $site, $asked[0]['record_id'], $asked[0]['revision']] === [$actor, $binding->siteScopeRef, $binding->recordId,
    $workbench->readRecord($binding->scopeRef, $binding->structureId, $binding->recordId, $actor)->revision], 'the record is asked about at its own revision: ' . json_encode($reach->asked));
storageViewExpect($port($words('ru', $reach))->send('document.publish', $pressed) === $told, 'the same press is the same answer');
$reach->fails = true;
$failures = [];
$made = $port($words('ru', $reach, $failures))->send('document.rollback', ['publication' => $plain['data']['publication']['id'], 'expected_published' => $told['data']['publication']['id'], 'client_key' => 'three']);
storageViewExpect($made['answer'] === 'applied' && !isset($made['said']) && $failures === ['reach_unreadable'], 'a failure takes nothing from the publication: ' . json_encode($made));
storageViewExpect(($head()['published']['id'] ?? null) === $made['data']['publication']['id'], 'it is out');

echo "publication file words ok\n";
