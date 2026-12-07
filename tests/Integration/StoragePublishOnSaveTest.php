<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Larena\Storage\Admin\StoragePublicationQueue;
use Larena\Storage\Admin\StoragePublishOnSave;
use Larena\Storage\Admin\StorageSectionPublication;
use Larena\Storage\Contracts\PublicationLifecycle;
use Larena\Storage\Contracts\PublicationReview;
use Larena\Storage\Contracts\PublicationState;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\DatabaseStructureRoleRegistry;
use Larena\Storage\View\SqliteStorageViewDdl;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Support/published-site-view-fixture.php';

// «Сохранить» publishes (owner decision 2026-12-07, journal 68, admin-navigation piece 5 and 5а) on a real workbench and
// publication lifecycle: whoever may publish saves and puts the record out in one transaction, in the languages it is
// out in; a refused publication undoes the write; «позже» schedules it; whoever may not publish, and everyone while the
// site checks changes first, leaves a draft that waits in «Изменения к публикации» until it is published from there.

$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$connection = $capsule->getConnection();
publishedSiteViewInstall($connection);
$ddl = new SqliteStorageViewDdl($connection);
$admin = 'actor:admin:alpha';
$editor = 'actor:editor:beta';
$scope = 'scope:tenant-alpha';
$runtime = publishedSiteViewRuntime($connection, $ddl, $admin, $scope);
$workbench = $runtime['workbench'];
$lifecycle = $runtime['publication'];

$workbench->createStructure($scope, ['structure_id' => 'workbench.pages', 'label' => 'Pages', 'fields' => [
    publishedSiteViewField('title', 10, 'string', 'public', ['max_length' => 200], true),
    publishedSiteViewField('slug', 20, 'string', 'public', ['max_length' => 120]) + ['indexed' => true],
]], $admin);
$schemaId = $workbench->readStructure($scope, 'workbench.pages', $admin)->schema->schemaId;

$config = new class implements \Illuminate\Contracts\Config\Repository {
    public function has($key): bool { return true; }
    public function get($key, $default = null): mixed { return $key === 'larena-admin.structure_editors.locales' ? ['ru', 'en'] : $default; }
    public function all(): array { return []; }
    public function set($key, $value = null): void {}
    public function prepend($key, $value): void {}
    public function push($key, $value): void {}
};
$translator = new class implements \Illuminate\Contracts\Translation\Translator {
    public function get($key, array $replace = [], $locale = null): string { return (string) $key; }
    public function choice($key, $number, array $replace = [], $locale = null): string { return (string) $key; }
    public function getLocale(): string { return 'ru'; }
    public function setLocale($locale): void {}
};
$publication = new StorageSectionPublication($connection, new DatabaseStructureRoleRegistry($connection), $lifecycle, $config, $translator);
$review = new class implements PublicationReview {
    public bool $on = false;

    public function reviewFirst(string $site): bool { return $this->on; }
};
// The declared operations as the admin runs them: the right to publish is the administrator's; a refusal can be forced.
$refuse = new class {
    public ?string $reason = null;
};
$saver = new StoragePublishOnSave($publication,
    static fn (string $actor, string $operation): bool => $actor === $admin,
    static function (string $actor, string $operation, array $input) use ($lifecycle, $refuse): ?string {
        if ($refuse->reason !== null) {
            return $refuse->reason;
        }
        $operation === 'storage.publication.schedule'
            ? $lifecycle->schedule($input['schema_id'], $input['record_id'], $input['scope_ref'], $input['locale'], $input['revision'], $input['scheduled_at'], $actor)
            : $lifecycle->publish($input['schema_id'], $input['record_id'], $input['scope_ref'], $input['locale'], $input['revision'], $actor);

        return null;
    }, $review);
$queue = new StoragePublicationQueue($connection);
// The workbench's own rights are the fixture's administrator's: the write runs as him, the publication as the person.
$write = static fn (string $actor, string $recordId, string $title) => static fn (): int => $workbench->updateRecord($scope, 'workbench.pages', $recordId,
    $workbench->readRecord($scope, 'workbench.pages', $recordId, $admin)->revision, ['title' => $title, 'slug' => 'about'], $admin)->revision;
// The record's publication on the site, read afresh each time: every save and publication below changes it.
$head = new class ($lifecycle, $schemaId) {
    public function __construct(private readonly PublicationLifecycle $lifecycle, private readonly string $schemaId)
    {
    }

    /** @phpstan-impure */
    public function of(string $recordId, string $locale): ?PublicationState
    {
        return $this->lifecycle->head($this->schemaId, $recordId, 'site:main', $locale);
    }

    /** @phpstan-impure */
    public function publishedRevision(string $recordId, string $locale): ?int
    {
        return $this->of($recordId, $locale)?->publishedRevision;
    }
};

$page = $workbench->createRecord($scope, 'workbench.pages', ['title' => 'О нас', 'slug' => 'about'], $admin);
$lifecycle->publish($schemaId, $page->recordId, 'site:main', 'ru', $page->revision, $admin);

// The administrator saves: written and out at once in the language it is out in; nothing waits.
$saved = $saver->save($admin, $schemaId, $page->recordId, 'site:main', $write($admin, $page->recordId, 'О компании'));
assert($saved['outcome'] === StoragePublishOnSave::PUBLISHED && $saved['locales'] === ['ru'] && $saved['revision'] === 2);
assert($head->publishedRevision($page->recordId, 'ru') === 2 && $head->of($page->recordId, 'en') === null);
assert($queue->pending(['site:main']) === [] && $queue->count(['site:main']) === 0);

// A refused publication keeps the save (a declared operation never joins an outer transaction): the new revision waits
// in the queue with the reason, the old one stays out. A reason without words of its own reads as REFUSED.
$refuse->reason = 'storage_publication_guard_refused';
$held = $saver->save($admin, $schemaId, $page->recordId, 'site:main', $write($admin, $page->recordId, 'Задержано'));
assert($held['outcome'] === StoragePublishOnSave::HELD && $held['reason'] === 'storage_publication_guard_refused' && $held['revision'] === 3);
assert($head->publishedRevision($page->recordId, 'ru') === 2 && $queue->count(['site:main']) === 1);
$refuse->reason = 'some_other_reason';
$held = $saver->save($admin, $schemaId, $page->recordId, 'site:main', $write($admin, $page->recordId, 'Тоже задержано'));
assert($held['outcome'] === StoragePublishOnSave::HELD && $held['reason'] === StoragePublishOnSave::REFUSED && $held['revision'] === 4);
$refuse->reason = null;
assert($saver->publishNow($admin, $schemaId, $page->recordId, 'site:main', 'ru', 4) === null && $queue->pending(['site:main']) === []);

// An editor (no right to publish) saves a draft: the site keeps the old revision and the queue has it.
$draft = $saver->save($editor, $schemaId, $page->recordId, 'site:main', $write($editor, $page->recordId, 'Черновик редактора'));
assert($draft['outcome'] === StoragePublishOnSave::SENT && $draft['revision'] === 5 && $head->publishedRevision($page->recordId, 'ru') === 4);
$waiting = $queue->pending(['site:main']);
assert(count($waiting) === 1 && $waiting[0]['kind'] === StoragePublicationQueue::CHANGED && $waiting[0]['revision'] === 5
    && $waiting[0]['published_revision'] === 4 && $waiting[0]['locale'] === 'ru' && $waiting[0]['changed_by'] === $admin
    && $waiting[0]['title'] === 'Черновик редактора');
assert($queue->pending(['site:other']) === []);
// The editor cannot publish it from the queue; the administrator does.
assert($saver->publishNow($editor, $schemaId, $page->recordId, 'site:main', 'ru', 5) === 'access_denied');
assert($saver->publishNow($admin, $schemaId, $page->recordId, 'site:main', 'ru', 5) === null);
assert($head->publishedRevision($page->recordId, 'ru') === 5 && $queue->pending(['site:main']) === []);

// «Опубликовать позже»: the new revision waits for its time with the old one out; the queue shows it with the date.
$later = gmdate('Y-m-d H:i:s', time() + 86400);
try {
    $saver->save($editor, $schemaId, $page->recordId, 'site:main', $write($editor, $page->recordId, 'x'), [], $later);
    throw new LogicException('whoever may not schedule does not');
} catch (StorageRejected $refused) {
    assert($refused->reasonCode === 'storage_publication_schedule_denied');
}
$scheduled = $saver->save($admin, $schemaId, $page->recordId, 'site:main', $write($admin, $page->recordId, 'Завтра'), [], $later);
assert($scheduled['outcome'] === StoragePublishOnSave::SCHEDULED && $head->publishedRevision($page->recordId, 'ru') === 5);
$waiting = $queue->pending(['site:main']);
assert(count($waiting) === 1 && $waiting[0]['kind'] === StoragePublicationQueue::SCHEDULED && $waiting[0]['revision'] === $scheduled['revision']
    && is_string($waiting[0]['scheduled_at']) && str_starts_with($waiting[0]['scheduled_at'], substr($later, 0, 10)));
// «Опубликовать сейчас» of a scheduled one.
assert($saver->publishNow($admin, $schemaId, $page->recordId, 'site:main', 'ru', $waiting[0]['revision']) === null);
assert($head->publishedRevision($page->recordId, 'ru') === $scheduled['revision'] && $queue->pending(['site:main']) === []);

// «Проверять перед публикацией»: the administrator's save is a draft too.
$review->on = true;
assert(!$saver->publishesNow($admin, 'site:main'));
$checked = $saver->save($admin, $schemaId, $page->recordId, 'site:main', $write($admin, $page->recordId, 'На проверке'));
assert($checked['outcome'] === StoragePublishOnSave::SENT && count($queue->pending(['site:main'])) === 1);
$review->on = false;

// Languages: a record never out goes out in the main language; a language written goes out; one taken back stays back.
$fresh = $workbench->createRecord($scope, 'workbench.pages', ['title' => 'Новая', 'slug' => 'new'], $admin);
assert($saver->locales($schemaId, $fresh->recordId, 'site:main') === ['ru']);
assert($saver->locales($schemaId, $fresh->recordId, 'site:main', ['en']) === ['en']);
assert($saver->locales($schemaId, $page->recordId, 'site:main', ['en']) === ['ru', 'en']);
$lifecycle->unpublish($schemaId, $page->recordId, 'site:main', 'ru', $admin);
assert($saver->locales($schemaId, $page->recordId, 'site:main', ['ru']) === []);
$back = $saver->save($admin, $schemaId, $page->recordId, 'site:main', $write($admin, $page->recordId, 'Снята'));
assert($back['outcome'] === StoragePublishOnSave::SAVED && $head->of($page->recordId, 'ru')?->state->value === 'draft');

echo "StoragePublishOnSaveTest passed.\n";
