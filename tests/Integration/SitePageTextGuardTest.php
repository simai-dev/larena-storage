<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Larena\Core\Contracts\SiteLanguages;
use Larena\Storage\Contracts\PublicationGuard;
use Larena\Storage\DocumentPort\DatabaseDocumentPorts;
use Larena\Storage\DocumentPort\DocumentPort;
use Larena\Storage\DocumentPort\DocumentPortBinding;
use Larena\Storage\DocumentPort\DocumentPortReceiptSweep;
use Larena\Storage\DocumentPort\DocumentPortRights;
use Larena\Storage\Exceptions\PublicationRejected;
use Larena\Storage\Runtime\DatabasePublicationLifecycle;
use Larena\Storage\SitePage\SitePageBlocksGuard;
use Larena\Storage\SitePage\SitePageBlocksTranslation;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/published-site-view-fixture.php';

// A page of «Текст» keeps it as a page of «Блоки страницы» does (docara 1.7.123: the editor opened such a page empty,
// and its publication put the empty or new document on the site in the text's place). The editor's port saves and
// publishes no document over the text, no publication path lets such a revision out, until a person moves that very text
// into the editor, language by language. What the page showed last as a document goes on being published.

$actor = 'actor:admin:editor';
$scope = 'scope:site-main';
$site = 'site:main';
$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$connection = $capsule->getConnection();
publishedSiteViewInstall($connection);
(require __DIR__ . '/../../database/migrations/platform/2026_11_20_000002_create_larena_storage_document_port_receipts_table.php')->up();
// A language with no translation shows the shared values, which are written in Russian.
$runtime = publishedSiteViewRuntime($connection, new SqliteStorageViewDdl($connection), $actor, $scope);
$workbench = $runtime['workbench'];
$fields = [
    publishedSiteViewField('title', 10, 'string', 'public', ['max_length' => 200], false, true),
    publishedSiteViewField('content_mode', 15, 'choice', 'public', ['options' => [['value' => 'text', 'label' => 'Text'], ['value' => 'blocks', 'label' => 'Blocks']]], true),
    publishedSiteViewField('body', 20, 'html', 'public', [], true),
    publishedSiteViewField('blocks', 30, 'content', 'public', [], true),
    publishedSiteViewField('document', 40, 'composition', 'public'),
];
$workbench->createStructure($scope, ['structure_id' => 'workbench.site_pages', 'label' => 'Pages', 'fields' => $fields], $actor);
$schemaId = $workbench->readStructure($scope, 'workbench.site_pages', $actor)->schema->schemaId;
$languages = new class implements SiteLanguages {
    public function languages(string $siteRef): array
    {
        return ['ru', 'en'];
    }

    public function main(string $siteRef): string
    {
        return 'ru';
    }

    public function mainInFolder(string $siteRef): bool
    {
        return false;
    }

    public function ownStructure(string $siteRef): bool
    {
        return false;
    }
};
$guard = new SitePageBlocksGuard($runtime['read'], $connection, $languages);
// Every publication passes the rule, as the application's does (SitePageAddressChanges asks SitePageRules).
$exists = static fn (string $schema, string $record, int $revision): bool => $connection->table('larena_storage_record_versions')
    ->where('schema_id', $schema)->where('record_id', $record)->where('revision', $revision)->exists();
$lifecycle = new DatabasePublicationLifecycle($connection, $exists, null, null, new class ($guard) implements PublicationGuard {
    public function __construct(private SitePageBlocksGuard $guard)
    {
    }

    public function assertMayPublish(string $schemaId, string $recordId, string $scopeRef, string $locale, int $revision): void
    {
        $why = $this->guard->whyNotPublish($schemaId, $recordId, $scopeRef, $locale, $revision);
        if ($why !== null) {
            throw new PublicationRejected($why);
        }
    }
});
$rights = new class implements DocumentPortRights {
    public function rights(DocumentPortBinding $binding, string $actor): array
    {
        return ['save' => true, 'publish' => true];
    }
};
$ports = new DatabaseDocumentPorts($connection, $workbench, $lifecycle, $rights, $runtime['localized'], null, null, $guard);
$bindingOf = static fn (string $record, string $structure = 'workbench.site_pages'): DocumentPortBinding => new DocumentPortBinding($scope, $structure, $record, 'document', $site,
    ['level' => 'page', 'ref' => 'record:' . $structure . '/' . $record . '/document'], ['ru', 'en']);
$document = static fn (string $locale, ?string $text): array => ['schema' => 'simai.composition.document', 'schema_version' => 1, 'id' => 'page',
    'profile' => 'ui-layout', 'locale' => $locale, 'root' => ['id' => 'root', 'type' => 'layout.page', 'slots' => ['default' => $text === null ? [] : [
        ['id' => 'p1', 'type' => 'content.paragraph', 'data' => ['content' => [['type' => 'text', 'value' => $text]]]],
    ]]]];
$current = static fn (string $record): Larena\Storage\Contracts\StorageWorkbenchRecord => $workbench->readRecord($scope, 'workbench.site_pages', $record, $actor);
$create = static fn (array $values): string => $workbench->createRecord($scope, 'workbench.site_pages', $values, $actor)->recordId;
$update = static function (string $record, array $values) use ($workbench, $scope, $actor, $current): int {
    $now = $current($record);
    $kept = array_filter($now->values, static fn (string|int $key): bool => !str_starts_with((string) $key, 'larena_'), ARRAY_FILTER_USE_KEY);

    return $workbench->updateRecord($scope, 'workbench.site_pages', $record, $now->revision, $values + $kept, $actor)->revision;
};
$publish = static fn (string $record, string $locale = 'ru') => $lifecycle->publish($schemaId, $record, $site, $locale, $current($record)->revision, $actor);
$refusal = static function (callable $act): ?string {
    try {
        $act();
    } catch (PublicationRejected $rejected) {
        return $rejected->reasonCode;
    }

    return null;
};
$out = static fn (string $record, string $locale = 'ru'): ?int => $runtime['read']->publishedRevisions($schemaId, $site, $locale, [$record])[$record] ?? null;
$keys = 0;
$save = static function (string $record, array $values) use ($ports, $bindingOf, $actor, &$keys): array {
    $port = $ports->open($bindingOf($record), $actor);

    return $port->send('document.save', ['values' => $values, 'expected_revision' => $port->send('document.load')['data']['revision'], 'client_key' => 'save-' . (++$keys)]);
};
$publishFromEditor = static function (string $record, ?array $languages = null) use ($ports, $bindingOf, $actor, &$keys): array {
    $port = $ports->open($bindingOf($record), $actor);
    $loaded = $port->send('document.load');

    return $port->send('document.publish', ['revision' => $loaded['data']['revision'], 'expected_published' => $loaded['data']['published']['id'] ?? null, 'client_key' => 'publish-' . (++$keys)]
        + ($languages === null ? [] : ['languages' => $languages]));
};
$text = '<h2>О компании</h2><p>Мы <strong>строим</strong> дома. <a href="/contacts">Контакты</a></p><ul><li>Раз</li><li>Два</li></ul>';

// What a page shows of its own, by its content form.
$article = [['type' => 'larena.text', 'version' => 1, 'params' => ['body' => '<p>Блок</p>']]];
storageViewExpect(SitePageBlocksGuard::shows(['body' => $text]) === 'text' && SitePageBlocksGuard::shows(['body' => $text, 'blocks' => $article]) === 'text', 'a text, blocks beside it or not');
storageViewExpect(SitePageBlocksGuard::shows(['body' => $text, 'blocks' => $article, 'content_mode' => 'blocks']) === 'blocks', 'both, the form says blocks');
storageViewExpect(SitePageBlocksGuard::shows(['body' => $text, 'content_mode' => 'blocks']) === null, 'the form says blocks and there are none: the site shows nothing');
storageViewExpect(SitePageBlocksGuard::shows(['body' => '', 'content_mode' => 'text']) === null && SitePageBlocksGuard::shows(['body' => "<p>\u{00A0}</p><p><br></p>"]) === null
    && SitePageBlocksGuard::shows(['blocks' => $article, 'content_mode' => 'text']) === null, 'an empty text holds nothing back');
storageViewExpect(SitePageBlocksGuard::shows(['body' => '<p><img src="/a.png"></p>']) === 'text', 'a picture alone is content');

// 1. The editor's port: neither an empty document nor a new one is saved over the text.
$page = $create(['title' => 'О компании', 'body' => $text]);
$publish($page);
$first = $out($page);
storageViewExpect($ports->kept($bindingOf($page), $actor) === ['ru' => 'text'], 'held in the main language; en has no page of its own: ' . json_encode($ports->kept($bindingOf($page), $actor)));
foreach ([null, 'Новый текст'] as $typed) {
    $saved = $save($page, ['ru' => $document('ru', $typed)]);
    $said = $saved['data']['diagnostics'][0] ?? [];
    storageViewExpect($saved['answer'] === 'refused' && $saved['reason'] === 'invalid' && ($said['code'] ?? null) === SitePageBlocksGuard::PORT_CODE_TEXT
        && ($said['reason'] ?? null) === SitePageBlocksGuard::REPLACES_TEXT && $current($page)->revision === $first, 'the save is refused, nothing written: ' . json_encode($saved));
}

// With no draft at all there is nothing to put out: the publication is refused, says that the text stands in the way, and
// leaves no publication behind (it answered applied with no language).
$refused = $publishFromEditor($page);
$said = $refused['data']['diagnostics'][0] ?? [];
storageViewExpect($refused['answer'] === 'refused' && $refused['reason'] === 'invalid' && ($said['code'] ?? null) === SitePageBlocksGuard::PORT_CODE_TEXT
    && ($said['language'] ?? null) === 'ru' && ($said['severity'] ?? null) === 'error', 'nothing to publish over the text: ' . json_encode($refused));
storageViewExpect($out($page) === $first && $connection->table('larena_storage_document_port_receipts')->whereNotNull('publication_id')->count() === 0, 'the site and the receipts are as they were');
$blank = $create(['title' => 'Пустая']);
$refused = $publishFromEditor($blank);
storageViewExpect($refused['answer'] === 'refused' && ($refused['data']['diagnostics'][0]['code'] ?? null) === DocumentPort::NOTHING_TO_PUBLISH
    && is_string($refused['data']['diagnostics'][0]['message'] ?? null) && $out($blank) === null, 'a page with nothing in it: ' . json_encode($refused));

// One language is taken off the site by taking its document out of the draft and publishing the draft: the languages left
// go out, that one goes down. Naming the language whose document is out was and is a refusal, not a way to take it down.
$live = static fn (string $record, string $locale): bool => $lifecycle->head($schemaId, $record, $site, $locale)?->isPublished() === true;
$two = $create(['title' => 'Две версии']);
storageViewExpect($save($two, ['ru' => $document('ru', 'Да'), 'en' => $document('en', 'Yes')])['answer'] === 'applied' && $publishFromEditor($two)['answer'] === 'applied'
    && $live($two, 'ru') && $live($two, 'en'), 'the page is out in both languages');
storageViewExpect($save($two, ['en' => null])['answer'] === 'applied' && $live($two, 'en'), 'the English document is out of the draft, the site is as it was');
$refused = $publishFromEditor($two, ['en']);
storageViewExpect($refused['answer'] === 'refused' && $refused['reason'] === 'missing-translation' && $live($two, 'en'), 'English named alone: ' . json_encode($refused));
$made = $publishFromEditor($two);
storageViewExpect($made['answer'] === 'applied' && $made['data']['publication']['languages'] === ['ru'] && $live($two, 'ru') && !$live($two, 'en'), 'English is taken down: ' . json_encode($made));
// The only document taken out: nothing goes out and its language still goes down; asked again, there is nothing to do.
$only = $create(['title' => 'Only English']);
storageViewExpect($save($only, ['en' => $document('en', 'Yes')])['answer'] === 'applied' && $publishFromEditor($only)['answer'] === 'applied' && $live($only, 'en'), 'the page is out in English alone');
storageViewExpect($save($only, ['en' => null])['answer'] === 'applied', 'its only document is out of the draft');
$made = $publishFromEditor($only);
storageViewExpect($made['answer'] === 'applied' && $made['data']['publication']['languages'] === [] && !$live($only, 'en'), 'its only language is taken down: ' . json_encode($made));
$refused = $publishFromEditor($only);
storageViewExpect($refused['answer'] === 'refused' && ($refused['data']['diagnostics'][0]['code'] ?? null) === DocumentPort::NOTHING_TO_PUBLISH, 'and nothing is left to do: ' . json_encode($refused));

// 2. A draft that holds one already (saved before this rule, or written past the editor) goes out by no path: the port,
//    a direct publication, a schedule when its time comes; empty or not.
foreach ([null, 'Новый текст'] as $typed) {
    $update($page, ['document' => ['ru' => $document('ru', $typed)]]);
    $refused = $publishFromEditor($page);
    storageViewExpect($refused['answer'] === 'refused' && ($refused['data']['diagnostics'][0]['code'] ?? null) === SitePageBlocksGuard::PORT_CODE_TEXT, 'the editor: ' . json_encode($refused));
    storageViewExpect($refusal(static fn () => $publish($page)) === SitePageBlocksGuard::REPLACES_TEXT, 'a direct publication');
    $lifecycle->schedule($schemaId, $page, $site, 'ru', $current($page)->revision, '2030-01-01 00:00:00', $actor);
    $swept = $lifecycle->sweep($actor, '2030-01-02 00:00:00');
    storageViewExpect($swept['published'] === [] && ($swept['refused'][0]['reason_code'] ?? null) === SitePageBlocksGuard::REPLACES_TEXT, 'a schedule: ' . json_encode($swept));
    storageViewExpect(($runtime['read']->publicValuesAt($schemaId, $page, (int) $first, 'ru')['body'] ?? null) === $text, 'the text is where it was');
}

// 3. The draft is taken out, and the page is published with its text again.
storageViewExpect($ports->clearDraft($bindingOf($page), $actor)['answer'] === 'cleared' && $refusal(static fn () => $publish($page)) === null && $out($page) === $current($page)->revision, 'published as before without the document');

// 4. «Перевести»: a draft with every part of the text, nothing published, the text kept in the record.
$before = $out($page);
$moved = $ports->translateBlocks($bindingOf($page), $actor, false);
storageViewExpect($moved['answer'] === 'translated' && $moved['language'] === 'ru' && $moved['content'] === 'text', 'the text is moved: ' . json_encode($moved));
$values = $current($page)->values;
$area = $values['document']['ru']['root']['slots']['default'][0]['slots']['default'][0]['slots']['default'];
storageViewExpect(array_column($area, 'type') === ['content.heading', 'content.paragraph', 'content.list'] && $area[1]['data']['content'][3]['href'] === '/contacts', 'heading, words with a link, list: ' . json_encode($area, JSON_UNESCAPED_UNICODE));
storageViewExpect($values['body'] === $text && $out($page) === $before, 'the text stays in the record, the site is as it was');
storageViewExpect($ports->kept($bindingOf($page), $actor) === [], 'the editor opens the draft');
// The person goes on in the editor, the receipts of old saves are swept, and the page goes out.
storageViewExpect($save($page, ['ru' => $document('ru', 'Проверено')])['answer'] === 'applied', 'the draft is edited');
(new DocumentPortReceiptSweep($connection))->sweep(30, new DateTimeImmutable('+1 year'));
storageViewExpect($publishFromEditor($page)['answer'] === 'applied', 'and published');
storageViewExpect($save($page, ['ru' => $document('ru', null)])['answer'] === 'applied' && $publishFromEditor($page)['answer'] === 'applied', 'a page out with a document is the editor\'s, emptied too');
$lifecycle->unpublish($schemaId, $page, $site, 'ru', $actor);
$update($page, ['title' => 'О нас', 'body' => '<p>Другой текст</p>']);
storageViewExpect($refusal(static fn () => $publish($page)) === null, 'and is published again after it was taken down');

// 5. A move holds for the text that was moved: another text written after it is held again.
$other = $create(['title' => 'Доставка', 'body' => '<p>Доставка</p>']);
$publish($other);
$ports->translateBlocks($bindingOf($other), $actor, false);
$update($other, ['body' => '<p>Доставка завтра</p>']);
storageViewExpect($refusal(static fn () => $publish($other)) === SitePageBlocksGuard::REPLACES_TEXT && $ports->kept($bindingOf($other), $actor) === ['ru' => 'text'], 'a text changed after the move');
storageViewExpect($ports->translateBlocks($bindingOf($other), $actor, false)['reason'] === 'draft-exists', 'a draft is not replaced unless the person asks');
storageViewExpect($ports->translateBlocks($bindingOf($other), $actor, true)['answer'] === 'translated' && $refusal(static fn () => $publish($other)) === null, 'moved again when asked');
// The document taken out of a moved draft (a restored version, an API write): the editor would open empty, so it is held.
$third = $create(['title' => 'Оплата', 'body' => '<p>Оплата</p>']);
$ports->translateBlocks($bindingOf($third), $actor, false);
$update($third, ['document' => null]);
storageViewExpect($ports->kept($bindingOf($third), $actor) === ['ru' => 'text'], 'held without its document');

// 6. Languages apart: each has its own text, its own refusal and its own move.
$both = $create(['title' => 'Новости', 'body' => '<p>Новости</p>']);
$workbench->createRecord($scope, 'workbench.site_pages', ['title' => 'x'], $actor);
$runtime['localized']->write($schemaId, $both, $current($both)->revision, 'en', ['body' => '<p>News</p>'], ['body'], $actor, [], true);
$publish($both);
$publish($both, 'en');
storageViewExpect($ports->kept($bindingOf($both), $actor) === ['ru' => 'text', 'en' => 'text'], 'both languages are held');
storageViewExpect($ports->translateBlocks($bindingOf($both), $actor, false, 'en')['language'] === 'en', 'the second language is moved');
$made = $current($both)->values['document'];
storageViewExpect(array_keys($made) === ['en'] && str_contains((string) json_encode($made['en']), 'News'), 'with its own text: ' . json_encode($made));
$carry = static fn () => $runtime['localized']->read($schemaId, $both, $current($both)->revision, 'en');
if ($carry() === []) {
    // This fixture's workbench carries no translations to the next revision; the application's does.
    $runtime['localized']->write($schemaId, $both, $current($both)->revision, 'en', ['body' => '<p>News</p>'], ['body'], $actor, [], true);
}
storageViewExpect($ports->kept($bindingOf($both), $actor) === ['ru' => 'text'] && $refusal(static fn () => $publish($both, 'en')) === null, 'en goes out, ru is still held');
$saved = $save($both, ['ru' => $document('ru', 'Новое')]);
storageViewExpect($saved['answer'] === 'refused' && ($saved['data']['diagnostics'][0]['language'] ?? null) === 'ru', 'a document over the Russian text is refused');
// A language that is out with the main language's text has a page to lose; one that is not has none.
$shared = $create(['title' => 'Вакансии', 'body' => '<p>Вакансии</p>']);
$publish($shared, 'en');
storageViewExpect($ports->kept($bindingOf($shared), $actor) === ['ru' => 'text', 'en' => 'text'], 'out in en with the Russian text');
$fresh = $create(['title' => 'Команда', 'body' => '<p>Команда</p>', 'document' => ['en' => $document('en', 'Team')]]);
storageViewExpect($refusal(static fn () => $publish($fresh, 'en')) === null, 'a first English page over nothing of its own goes out');

// 7. A page with an empty text, and a page of blocks with an old text under them.
$empty = $create(['title' => 'Новая', 'body' => '<p></p>']);
storageViewExpect($save($empty, ['ru' => $document('ru', 'Новая')])['answer'] === 'applied' && $publishFromEditor($empty)['answer'] === 'applied', 'an empty text holds nothing back');
$mixed = $create(['title' => 'Статья', 'content_mode' => 'blocks', 'blocks' => $article, 'body' => '<p>Старый текст</p>']);
$publish($mixed);
storageViewExpect($ports->kept($bindingOf($mixed), $actor)['ru'] === 'blocks', 'the site shows the blocks');
$moved = $ports->translateBlocks($bindingOf($mixed), $actor, false);
storageViewExpect($moved['content'] === 'blocks' && str_contains((string) json_encode($current($mixed)->values['document'], JSON_UNESCAPED_UNICODE), 'Блок')
    && $refusal(static fn () => $publish($mixed)) === null, 'the blocks are moved, and the old text under them does not hold the draft');

// 8. What the editor cannot hold is not moved: refused with the reason, nothing written.
foreach (['<p>a <img src="/a.png"></p>' => SitePageBlocksTranslation::PICTURE, '<p>a</p><iframe src="https://example.com"></iframe>' => SitePageBlocksTranslation::EMBED,
    '<table><tr><td><p>a</p></td></tr></table>' => SitePageBlocksTranslation::CELL, str_repeat('<p>a</p>', 200) => SitePageBlocksTranslation::TOO_BIG] as $body => $why) {
    $lossy = $create(['title' => 'Сложная', 'body' => $body]);
    $said = $ports->translateBlocks($bindingOf($lossy), $actor, false);
    storageViewExpect($said['reason'] === $why && $current($lossy)->revision === 1 && $ports->kept($bindingOf($lossy), $actor) === ['ru' => 'text'], 'not moved: ' . json_encode($said));
}

// 9. A `body` beside a `document` in a storage that is not of site pages is a field of its own.
$workbench->createStructure($scope, ['structure_id' => 'workbench.notes', 'label' => 'Notes', 'fields' => [$fields[0], $fields[2], $fields[4]]], $actor);
$note = $workbench->createRecord($scope, 'workbench.notes', ['title' => 'Заметка', 'body' => '<p>Текст</p>'], $actor)->recordId;
storageViewExpect($ports->kept($bindingOf($note, 'workbench.notes'), $actor) === [], 'another storage is not held back');

echo "SitePageTextGuardTest passed.\n";
