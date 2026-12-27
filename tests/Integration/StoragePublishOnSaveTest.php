<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Filesystem\Contracts\PersistentLogicalFileInspector;
use Larena\Filesystem\ValueObjects\PersistentLogicalFileInspection;
use Larena\Storage\Admin\Contracts\StorageSectionScope;
use Larena\Storage\Admin\StoragePublicationQueue;
use Larena\Storage\Admin\StoragePublishOnSave;
use Larena\Storage\Admin\StorageSectionGateway;
use Larena\Storage\Admin\StorageSectionPublication;
use Larena\Storage\Contracts\PublicationLifecycle;
use Larena\Storage\Contracts\PublicationReview;
use Larena\Storage\Contracts\PublicationState;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\DatabaseStructureRoleRegistry;
use Larena\Storage\Runtime\StarterStructureRoles;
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
$execute = static function (string $actor, string $operation, array $input) use ($lifecycle, $refuse): ?string {
        if ($refuse->reason !== null) {
            return $refuse->reason;
        }
        $operation === 'storage.publication.schedule'
            ? $lifecycle->schedule($input['schema_id'], $input['record_id'], $input['scope_ref'], $input['locale'], $input['revision'], $input['scheduled_at'], $actor)
            : $lifecycle->publish($input['schema_id'], $input['record_id'], $input['scope_ref'], $input['locale'], $input['revision'], $actor);

        return null;
    };
$saver = new StoragePublishOnSave($publication, static fn (string $actor, string $operation): bool => $actor === $admin, $execute, $review);
$queue = new StoragePublicationQueue($connection, static fn (string $site): bool => true);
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
// Only of the sites the person of the request works in, whatever sites are named; asked without an answer, nothing.
assert((new StoragePublicationQueue($connection))->pending([$waiting[0]['site']]) === []);
$ofActor = new StoragePublicationQueue($connection, static fn (string $site, ?string $actor): bool => $actor === 'system:scheduler');
assert($ofActor->count([$waiting[0]['site']]) === 0 && $ofActor->count([$waiting[0]['site']], 'system:scheduler') === 1);
assert((new StoragePublicationQueue($connection, static fn (string $site): bool => false))->pending([$waiting[0]['site']]) === []);
assert((new StoragePublicationQueue($connection, static fn (string $site): bool => $site === $waiting[0]['site']))->count([$waiting[0]['site'], 'site:elsewhere']) === 1);
assert($queue->pending(['site:other']) === []);
// The records open to the person: all (null), the pages named with those under them, or none; the limit counts what is
// open. The number is the list's length, whoever asks. An answer that could not be read is no empty list.
if (!$connection->getSchemaBuilder()->hasTable('larena_storage_record_relations')) {
    (require __DIR__ . '/../../database/migrations/platform/2026_09_27_000001_create_larena_storage_record_relations_table.php')->up();
}
$openTo = static fn (?array $roots, ?array $schemas = null): StoragePublicationQueue => new StoragePublicationQueue($connection, static fn (): bool => true,
    static fn (?string $actor): ?array => $actor !== 'user:reader' ? ['schemas' => [], 'roots' => []] : ($roots === null ? null : ['schemas' => $schemas ?? [$schemaId], 'roots' => $roots]));
$listed = static function (StoragePublicationQueue $queue, string $actor = 'user:reader'): array {
    $rows = array_column($queue->pending(['site:main'], actor: $actor), 'record_id');
    assert($queue->count(['site:main'], $actor) === count($rows));

    return $rows;
};
assert($listed($openTo(null)) === [$page->recordId] && $listed($openTo([$page->recordId])) === [$page->recordId]);
assert($listed($openTo([])) === [] && $listed($openTo(['record-' . str_repeat('0', 32)])) === [] && $listed($openTo(null), 'user:someone') === []);
// Another storage's page of the same number, and a number of another form, open nothing.
assert($listed($openTo([$page->recordId], ['elsewhere'])) === [] && $listed($openTo([$page->recordId], [])) === []);
foreach (['', '%', 'record-%', '_', $page->recordId . '%'] as $form) {
    assert($listed($openTo([$form])) === []);
}
$make = static function (string $title) use ($workbench, $scope, $schemaId, $lifecycle, $admin): string {
    $made = $workbench->createRecord($scope, 'workbench.pages', ['title' => $title, 'slug' => 'page-' . bin2hex(random_bytes(4))], $admin);
    $lifecycle->publish($schemaId, $made->recordId, 'site:main', 'ru', $made->revision, $admin);
    $workbench->updateRecord($scope, 'workbench.pages', $made->recordId, $made->revision, ['title' => $title . ' новая', 'slug' => 'p-' . $made->recordId], $admin);

    return $made->recordId;
};
$second = $make('Вторая');
$connection->table('larena_storage_records')->where('record_id', $page->recordId)->update(['updated_at' => '2020-01-01 00:00:00']);
assert($listed($openTo([$page->recordId, $second])) === [$second, $page->recordId]);
assert(array_column($openTo([$page->recordId, $second])->pending(['site:main'], 1, 'user:reader'), 'record_id') === [$second]);
assert(array_column($openTo([$page->recordId])->pending(['site:main'], 1, 'user:reader'), 'record_id') === [$page->recordId]);
// Under a page: by the whole way up, at any depth, and only along an active place in the pages' tree.
$deep = $make('Глубокая');
$place = static function (string $record, string $parent, string $path) use ($connection, $schemaId): void {
    $connection->table('larena_storage_record_relations')->insert(['relation_id' => 'site_tree_parent|' . $record . '|' . $parent, 'relation_key' => 'site_tree_parent',
        'schema_id' => $schemaId, 'from_record_id' => $record, 'to_record_id' => $parent, 'kind' => 'tree_parent', 'tree_child_key' => $record, 'path' => $path,
        'depth' => substr_count($path, '/') + 1, 'order_index' => 0, 'delete_policy' => 'restrict', 'status' => 'active', 'created_by' => 'user:test',
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
};
$place($second, $page->recordId, $page->recordId . '/' . $second);
$place($deep, $second, $page->recordId . '/' . $second . '/' . $deep);
$sorted = static function (array $ids): array {
    sort($ids);

    return $ids;
};
assert($sorted($listed($openTo([$page->recordId]))) === $sorted([$page->recordId, $second, $deep]));
assert($sorted($listed($openTo([$second]))) === $sorted([$second, $deep]) && $listed($openTo([$deep])) === [$deep]);
$connection->table('larena_storage_record_relations')->where('from_record_id', $deep)->update(['status' => 'detached']);
assert($listed($openTo([$second])) === [$second]);
// A list reads the heads in one query and the titles together; the number is one query. Whatever waits.
$titles = array_column($openTo(null)->pending(['site:main'], actor: 'user:reader'), 'title', 'record_id');
assert($titles[$second] === 'Вторая новая' && $titles[$deep] === 'Глубокая новая');
$heads = $openTo(null)->heads(['site:main'], actor: 'user:reader');
$fields = static fn (array $row): array => array_keys($row);
assert(count($heads) === 3 && !in_array('title', $fields($heads[0]), true) && $openTo(null)->titled($heads) === $openTo(null)->pending(['site:main'], actor: 'user:reader'));
$queries = static function (Closure $ask) use ($connection): int {
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    $ask();
    $connection->disableQueryLog();

    return count($connection->getQueryLog());
};
$few = [$queries(static fn (): int => $openTo([$page->recordId])->count(['site:main'], 'user:reader')),
    $queries(static fn (): array => $openTo([$page->recordId])->pending(['site:main'], actor: 'user:reader'))];
$more = array_map(static fn (int $i): string => $make('Ещё ' . $i), range(1, 30));
foreach ($more as $record) {
    $place($record, $page->recordId, $page->recordId . '/' . $record);
}
assert(count($listed($openTo([$page->recordId]))) === 32);
assert($few === [$queries(static fn (): int => $openTo([$page->recordId])->count(['site:main'], 'user:reader')),
    $queries(static fn (): array => $openTo([$page->recordId])->pending(['site:main'], actor: 'user:reader'))]);
// Each row says whether the person may put it out, when the queue is told how to ask: by that right's own pages, at any
// depth; one query more at most, and none where the right opens the whole list or nothing.
assert(!array_key_exists('may_publish', $openTo(null)->heads(['site:main'], actor: 'user:reader')[0]));
/** @param list<string>|null $roots */
$area = static fn (?array $roots): ?array => $roots === null ? null : ['schemas' => $roots === [] ? [] : [$schemaId], 'roots' => $roots];
/**
 * @param list<string>|null $open
 * @param list<string>|null $publishable
 */
$putOut = static fn (?array $open, ?array $publishable): StoragePublicationQueue => new StoragePublicationQueue($connection, static fn (): bool => true,
    static fn (): ?array => $area($open), static fn (): ?array => $area($publishable));
/**
 * @param list<string>|null $open
 * @param list<string>|null $publishable
 */
$publishes = static fn (?array $open, ?array $publishable): array => $sorted(array_column(array_filter($putOut($open, $publishable)->pending(['site:main'], actor: 'user:reader'),
    static fn (array $row): bool => $row['may_publish'] ?? throw new LogicException('the row does not say it')), 'record_id'));
$everything = $sorted([$page->recordId, $second, ...$more]);
assert($publishes([$page->recordId], [$page->recordId]) === $everything && $publishes([$page->recordId], null) === $everything);
assert($publishes([$page->recordId], []) === [] && $publishes(null, []) === []);
assert($publishes([$page->recordId], [$second]) === [$second] && $publishes(null, [$second, $deep]) === $sorted([$second, $deep]));
assert($publishes([$second], [$page->recordId]) === [$second], 'a row the list does not have is not added');
/** @param list<string>|null $publishable */
$asked = static fn (?array $publishable): int => $queries(static fn (): array => $putOut([$page->recordId], $publishable)->heads(['site:main'], actor: 'user:reader'));
assert($asked([$page->recordId]) === $asked(null) && $asked([]) === $asked(null) && $asked([$second]) === $asked(null) + 1);
$failed = false;
try {
    (new StoragePublicationQueue($connection, static fn (): bool => true, static fn (): array => throw new RuntimeException('unread')))->pending(['site:main']);
} catch (RuntimeException) {
    $failed = true;
}
assert($failed);
foreach ([$second, $deep, ...$more] as $record) {
    $lifecycle->publish($schemaId, $record, 'site:main', 'ru', 2, $admin);
}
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

// «Сохранить» of a new record (Z-027): the administrator creates it and it is out at once in the site's main language.
$newPage = static fn (string $title, string $slug) => static function () use ($workbench, $scope, $admin, $title, $slug): array {
    $record = $workbench->createRecord($scope, 'workbench.pages', ['title' => $title, 'slug' => $slug], $admin);

    return [$record->recordId, $record->revision];
};
$created = $saver->create($admin, $schemaId, 'site:main', $newPage('Контакты', 'contacts'));
assert($created['outcome'] === StoragePublishOnSave::PUBLISHED && $created['locales'] === ['ru'] && $created['revision'] === 1);
assert($head->publishedRevision($created['record_id'], 'ru') === 1 && $head->of($created['record_id'], 'en') === null);
assert($workbench->readRecord($scope, 'workbench.pages', $created['record_id'], $admin)->values['title'] === 'Контакты');
// Whoever may not publish creates a draft: the record is there and nothing of it is out.
$createdDraft = $saver->create($editor, $schemaId, 'site:main', $newPage('Черновик', 'draft'));
assert($createdDraft['outcome'] === StoragePublishOnSave::SENT && $createdDraft['locales'] === []);
assert($head->of($createdDraft['record_id'], 'ru') === null);
assert($workbench->readRecord($scope, 'workbench.pages', $createdDraft['record_id'], $admin)->revision === 1);
// «Проверять перед публикацией»: the administrator's new record is a draft too.
$review->on = true;
$createdChecked = $saver->create($admin, $schemaId, 'site:main', $newPage('На проверке', 'checked'));
assert($createdChecked['outcome'] === StoragePublishOnSave::SENT && $head->of($createdChecked['record_id'], 'ru') === null);
$review->on = false;
// A refused publication keeps the new record, a draft, with the reason.
$refuse->reason = 'storage_publication_guard_refused';
$createdHeld = $saver->create($admin, $schemaId, 'site:main', $newPage('Отказано', 'refused'));
assert($createdHeld['outcome'] === StoragePublishOnSave::HELD && $createdHeld['reason'] === 'storage_publication_guard_refused'
    && $createdHeld['locales'] === [] && $head->publishedRevision($createdHeld['record_id'], 'ru') === null);
assert($workbench->readRecord($scope, 'workbench.pages', $createdHeld['record_id'], $admin)->revision === 1);
$refuse->reason = null;
// Whether the person may publish could not be read: saved, a draft, with that as the reason, never as not theirs. The
// same for «позже», and for the check of the operation itself; while the site checks changes first it is not asked.
$unreadable = new class {
    public bool $on = true;
};
$unread = new StoragePublishOnSave($publication, static fn (string $actor, string $operation): bool => !$unreadable->on, $execute, $review, null, static fn (): bool => $unreadable->on);
foreach ([null, $later] as $when) {
    $why = $when === null ? StoragePublishOnSave::UNREADABLE : StoragePublishOnSave::UNSCHEDULED;
    $kept = $unread->create($admin, $schemaId, 'site:main', $newPage('Право не прочитано', 'unread-'.($when === null ? 'now' : 'later')), [], $when);
    assert($kept['outcome'] === StoragePublishOnSave::HELD && $kept['reason'] === $why && $kept['locales'] === [] && $head->of($kept['record_id'], 'ru') === null);
    $kept = $unread->save($admin, $schemaId, $created['record_id'], 'site:main', $write($admin, $created['record_id'], 'Контакты '.($when ?? 'сейчас')), [], $when);
    assert($kept['outcome'] === StoragePublishOnSave::HELD && $kept['reason'] === $why && $head->of($created['record_id'], 'ru')?->scheduledRevision === null);
    assert($head->publishedRevision($created['record_id'], 'ru') === 1 && $workbench->readRecord($scope, 'workbench.pages', $created['record_id'], $admin)->revision === $kept['revision']);
}
assert($unread->publishNow($admin, $schemaId, $created['record_id'], 'site:main', 'ru', $kept['revision']) === StoragePublishOnSave::UNREADABLE);
$review->on = true;
$kept = $unread->save($admin, $schemaId, $created['record_id'], 'site:main', $write($admin, $created['record_id'], 'Контакты на проверке'));
assert($kept['outcome'] === StoragePublishOnSave::SENT && !isset($kept['reason']));
$review->on = false;
$unreadable->on = false;
$refuse->reason = StoragePublishOnSave::UNREADABLE;
$kept = $unread->save($admin, $schemaId, $created['record_id'], 'site:main', $write($admin, $created['record_id'], 'Контакты при сбое операции'));
assert($kept['outcome'] === StoragePublishOnSave::HELD && $kept['reason'] === StoragePublishOnSave::UNREADABLE && $head->publishedRevision($created['record_id'], 'ru') === 1);
$kept = $unread->save($admin, $schemaId, $created['record_id'], 'site:main', $write($admin, $created['record_id'], 'Контакты при сбое времени'), [], $later);
assert($kept['outcome'] === StoragePublishOnSave::HELD && $kept['reason'] === StoragePublishOnSave::UNSCHEDULED);
$refuse->reason = null;
// «Опубликовать позже»: refused before anything is created for whoever may not schedule; scheduled for who may.
$before = $connection->table('larena_storage_records')->count();
try {
    $saver->create($editor, $schemaId, 'site:main', $newPage('x', 'x'), [], $later);
    throw new LogicException('whoever may not schedule does not create');
} catch (StorageRejected $refused) {
    assert($refused->reasonCode === 'storage_publication_schedule_denied');
}
assert($connection->table('larena_storage_records')->count() === $before);
$createdLater = $saver->create($admin, $schemaId, 'site:main', $newPage('Завтра', 'tomorrow'), [], $later);
assert($createdLater['outcome'] === StoragePublishOnSave::SCHEDULED && $head->of($createdLater['record_id'], 'ru')?->state->value === 'scheduled'
    && $head->publishedRevision($createdLater['record_id'], 'ru') === null);

// The Storage section's «Сохранить» of a new record (record.create of the gateway) goes the same way and its receipt
// says where the record went, for the page's notice.
$rights = new class {
    public bool $publish = true;
};
// The storage is bound to a publishable role in the site (the registry's own tables, as the migration makes them).
$connection->getSchemaBuilder()->create(DatabaseStructureRoleRegistry::ROLES_TABLE, static function (\Illuminate\Database\Schema\Blueprint $table): void {
    $table->string('role_ref', 140)->primary();
    $table->string('role_code', 120);
    $table->unsignedInteger('role_version')->default(1);
    $table->string('title', 191);
    $table->json('required_fields');
    $table->json('optional_fields');
    $table->json('required_relations');
    $table->string('lifecycle', 24);
    $table->string('owner_package', 120);
    $table->string('status', 16)->default('active');
    $table->string('created_by', 191);
    $table->string('correlation_id', 191)->nullable();
    $table->timestamps();
});
$connection->getSchemaBuilder()->create(DatabaseStructureRoleRegistry::BINDINGS_TABLE, static function (\Illuminate\Database\Schema\Blueprint $table): void {
    $table->string('binding_id', 190)->primary();
    $table->string('role_ref', 140);
    $table->string('schema_id', 120);
    $table->string('scope_ref', 80);
    $table->string('status', 16)->default('active');
    $table->timestamp('conformance_checked_at')->nullable();
    $table->string('bound_by', 191);
    $table->string('correlation_id', 191)->nullable();
    $table->timestamps();
});
$roles = new DatabaseStructureRoleRegistry($connection);
(new StarterStructureRoles($roles))->install($admin);
$connection->table(DatabaseStructureRoleRegistry::BINDINGS_TABLE)->insert(['binding_id' => 'binding-pages', 'role_ref' => StarterStructureRoles::SITE_RECORD_REF,
    'schema_id' => $schemaId, 'scope_ref' => 'site:main', 'status' => 'active', 'bound_by' => $admin]);
assert($publication->siteOf($schemaId) === 'site:main');
$container = new \Illuminate\Container\Container();
$container->instance(StoragePublishOnSave::class, new StoragePublishOnSave($publication,
    static fn (string $actor, string $operation): bool => $rights->publish, $execute, $review));
$previous = \Illuminate\Container\Container::getInstance();
\Illuminate\Container\Container::setInstance($container);
$gateway = new StorageSectionGateway(
    new class implements ActorOperationAuthorizer {
        public function assertAllowed(string $actor, string $operation): void
        {
        }
    },
    new class ($scope) implements StorageSectionScope {
        public function __construct(private readonly string $scope)
        {
        }

        public function scopeForActor(string $actor): string
        {
            return $this->scope;
        }

        public function fileBelongsToScope(string $logicalRef, string $scopeRef): bool
        {
            return false;
        }
    },
    $workbench,
    new class implements PersistentLogicalFileInspector {
        public function inspect(string $logicalRef): PersistentLogicalFileInspection
        {
            throw new RuntimeException('not_used');
        }
    },
);
$dispatch = static fn (string $title, string $slug, array $more = []): array => $gateway->dispatch($admin, null, 'record.create',
    ['structure_id' => 'workbench.pages', 'values' => ['title' => $title, 'slug' => $slug]] + $more);
$viaGateway = $dispatch('Услуги', 'services');
assert($viaGateway['status'] === 'ok' && $viaGateway['redirect']['publication'] === StoragePublishOnSave::PUBLISHED);
assert($head->publishedRevision($viaGateway['redirect']['record_id'], 'ru') === 1);
// Without the right to publish: a draft.
$rights->publish = false;
$viaGateway = $dispatch('Цены', 'prices');
assert($viaGateway['status'] === 'ok' && $viaGateway['redirect']['publication'] === StoragePublishOnSave::SENT);
assert($head->of($viaGateway['redirect']['record_id'], 'ru') === null);
assert($workbench->readRecord($scope, 'workbench.pages', $viaGateway['redirect']['record_id'], $admin)->values['title'] === 'Цены');
$rights->publish = true;
// «Проверять перед публикацией»: a draft.
$review->on = true;
$viaGateway = $dispatch('Отзывы', 'reviews');
assert($viaGateway['redirect']['publication'] === StoragePublishOnSave::SENT && $head->of($viaGateway['redirect']['record_id'], 'ru') === null);
$review->on = false;
// A time that is not ahead is refused and nothing is created.
$before = $connection->table('larena_storage_records')->count();
$viaGateway = $dispatch('Вчера', 'yesterday', ['publish_at' => '2000-01-01 00:00:00']);
assert($viaGateway['status'] === 'rejected' && $connection->table('larena_storage_records')->count() === $before);
// A storage the site does not publish: the record is only created, and the receipt says nothing of a publication.
$workbench->createStructure($scope, ['structure_id' => 'workbench.notes', 'label' => 'Notes', 'fields' => [
    publishedSiteViewField('title', 10, 'string', 'public', ['max_length' => 200], true),
]], $admin);
$note = $gateway->dispatch($admin, null, 'record.create', ['structure_id' => 'workbench.notes', 'values' => ['title' => 'Заметка']]);
assert($note['status'] === 'ok' && !array_key_exists('publication', $note['redirect']) && is_string($note['redirect']['record_id']));

// What the section's form says after «Сохранить» (the record card says the same, both through publicationWords()), in the
// package's own words: each outcome its own, and a refused publication of an existing record «saved, not published», with
// why when the refusal has words (the form used to say the plain «Запись сохранена»).
$words = static function (string $locale) {
    $lines = require __DIR__.'/../../resources/lang/'.$locale.'/admin.php';

    return new class ($lines) implements \Illuminate\Contracts\Translation\Translator {
        /** @param array<string, mixed> $lines */
        public function __construct(private readonly array $lines)
        {
        }

        public function get($key, array $replace = [], $locale = null): mixed
        {
            $value = $this->lines;
            foreach (explode('.', substr((string) $key, strlen('larena-storage::admin.'))) as $part) {
                if (!is_array($value) || !array_key_exists($part, $value)) {
                    return $key;
                }
                $value = $value[$part];
            }

            return $value;
        }

        public function choice($key, $number, array $replace = [], $locale = null): string { return (string) $key; }
        public function getLocale(): string { return 'ru'; }
        public function setLocale($locale): void {}
    };
};
$ru = $words('ru');
$en = $words('en');
$update = static fn (string $recordId, string $title): array => $gateway->dispatch($admin, null, 'record.update', ['structure_id' => 'workbench.pages',
    'record_id' => $recordId, 'expected_revision' => $workbench->readRecord($scope, 'workbench.pages', $recordId, $admin)->revision,
    'values' => ['title' => $title, 'slug' => 'offers']]);
$servicesId = $dispatch('Предложения', 'offers')['redirect']['record_id'];
$saidPublished = $update($servicesId, 'Услуги: опубликовано');
assert($saidPublished['status'] === 'ok' && $saidPublished['redirect']['publication'] === StoragePublishOnSave::PUBLISHED && !isset($saidPublished['redirect']['publication_reason']));
assert(StorageSectionGateway::publicationWords($ru, 'record.update', $saidPublished['redirect']) === 'Сохранено и опубликовано.');
// Refused with a reason of its own words: saved, the earlier revision stays out, and the form says both.
$refuse->reason = 'site_record_address_taken';
$saidHeld = $update($servicesId, 'Услуги: отказ');
assert($saidHeld['status'] === 'ok' && $saidHeld['redirect']['publication'] === StoragePublishOnSave::HELD && $saidHeld['redirect']['publication_reason'] === 'site_record_address_taken');
assert($head->publishedRevision($servicesId, 'ru') === 2 && $workbench->readRecord($scope, 'workbench.pages', $servicesId, $admin)->revision === 3);
assert(StorageSectionGateway::publicationWords($ru, 'record.update', $saidHeld['redirect'])
    === 'Сохранено, но не опубликовано: изменение ждёт в «Изменениях к публикации», на сайте прежняя версия. Этот адрес уже занят другой записью этого хранилища или страницей её раздела.');
assert(str_starts_with((string) StorageSectionGateway::publicationWords($en, 'record.update', $saidHeld['redirect']), 'Saved, not published:'));
// Refused without words of its own: «saved, not published» alone, never the plain notice.
$refuse->reason = 'some_other_reason';
$saidHeld = $update($servicesId, 'Услуги: отказ без слов');
assert($saidHeld['redirect']['publication'] === StoragePublishOnSave::HELD && $saidHeld['redirect']['publication_reason'] === StoragePublishOnSave::REFUSED);
assert(StorageSectionGateway::publicationWords($ru, 'record.update', $saidHeld['redirect'])
    === 'Сохранено, но не опубликовано: изменение ждёт в «Изменениях к публикации», на сайте прежняя версия.');
// The right that could not be read: one sentence for a save and for a new record, and none of a missing right.
$refuse->reason = StoragePublishOnSave::UNREADABLE;
foreach (['record.update' => $update($servicesId, 'Услуги: право не прочитано'), 'record.create' => $dispatch('Право не прочитано', 'offers-unread')] as $action => $kept) {
    assert($kept['status'] === 'ok' && $kept['redirect']['publication_reason'] === StoragePublishOnSave::UNREADABLE);
    assert(StorageSectionGateway::publicationWords($ru, $action, $kept['redirect']) === 'Сохранено черновиком. Опубликовать не удалось, попробуйте ещё раз.');
    assert(StorageSectionGateway::publicationWords($en, $action, $kept['redirect']) === 'Saved as a draft. It could not be published, try again.');
}
foreach (['record.update', 'record.create'] as $action) {
    $kept = ['publication' => StoragePublishOnSave::HELD, 'publication_reason' => StoragePublishOnSave::UNSCHEDULED];
    assert(StorageSectionGateway::publicationWords($ru, $action, $kept) === 'Сохранено черновиком. Время публикации не назначено, попробуйте ещё раз.');
    assert(StorageSectionGateway::publicationWords($en, $action, $kept) === 'Saved as a draft. The time of publication is not set, try again.');
}
$refuse->reason = null;
$kept = $dispatch('Право назначить не прочитано', 'offers-unscheduled', ['publish_at' => $later]);
assert($kept['redirect']['publication'] === StoragePublishOnSave::SCHEDULED);
$refuse->reason = StoragePublishOnSave::UNREADABLE;
$kept = $dispatch('Время не назначено', 'offers-no-time', ['publish_at' => $later]);
assert($kept['status'] === 'ok' && $kept['redirect']['publication_reason'] === StoragePublishOnSave::UNSCHEDULED);
// A new record refused: created, a draft, with why.
$refuse->reason = 'site_record_slug_taken';
$saidHeld = $dispatch('Новая с отказом', 'offers-two');
assert(StorageSectionGateway::publicationWords($ru, 'record.create', $saidHeld['redirect'])
    === 'Запись создана, но не опубликована: она осталась черновиком. Этот адрес уже есть у другой записи этого хранилища.');
$refuse->reason = null;
// The other outcomes, each in its own words, for a save, a «Вернуть» and a new record, in both languages.
foreach ([$ru, $en] as $said) {
    $texts = [];
    foreach ([['record.update', StoragePublishOnSave::PUBLISHED], ['record.update', StoragePublishOnSave::SCHEDULED], ['record.update', StoragePublishOnSave::SENT],
        ['record.update', StoragePublishOnSave::SAVED], ['record.update', StoragePublishOnSave::HELD], ['record.create', StoragePublishOnSave::PUBLISHED],
        ['record.create', StoragePublishOnSave::SCHEDULED], ['record.create', StoragePublishOnSave::SENT], ['record.create', StoragePublishOnSave::HELD]] as [$action, $outcome]) {
        $text = StorageSectionGateway::publicationWords($said, $action, ['publication' => $outcome]);
        assert(is_string($text) && $text !== '' && !str_contains($text, 'larena-storage::'));
        $texts[] = $text;
    }
    assert(count(array_unique($texts)) === count($texts));
    assert(StorageSectionGateway::publicationWords($said, 'record.revert', ['publication' => StoragePublishOnSave::HELD]) === $texts[4]);
}
// Nothing to say of a publication: a storage the site does not publish, another action, a new record's SAVED.
assert(StorageSectionGateway::publicationWords($ru, 'record.update', []) === null);
assert(StorageSectionGateway::publicationWords($ru, 'record.archive', ['publication' => StoragePublishOnSave::PUBLISHED]) === null);
assert(StorageSectionGateway::publicationWords($ru, 'record.create', ['publication' => StoragePublishOnSave::SAVED]) === null);
\Illuminate\Container\Container::setInstance($previous);

echo "StoragePublishOnSaveTest passed.\n";
