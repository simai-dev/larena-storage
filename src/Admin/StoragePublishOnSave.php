<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Closure;
use Larena\Admin\Runtime\StructureEditorOperations;
use Larena\Storage\Contracts\PublicationReview;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\PublicationFileWords;
use Larena\Storage\SitePage\SitePageRules;

/**
 * «Сохранить» publishes (owner decision 2026-12-07, journal 68, larena-specs admin-navigation piece 5): a record of a
 * storage bound to a publishable role in a site, saved by a person who may publish (storage.publication.publish) while
 * the site does not check changes first (PublicationReview), is written and then put out in one step, through the
 * declared storage.publication.* operations, so the rights, the audit and the guards are the ones «Опубликовать» goes
 * through. «Опубликовать позже» schedules the new revision the same way.
 *
 * The write and the publication are not one database transaction: a declared operation never joins a transaction
 * someone else opened (Core's ConnectionOperationTransactionBoundary, `ambient_operation_transaction_forbidden`), so its
 * audit and rollback stay its own. A refused publication keeps the save (nothing the person wrote is lost) and answers
 * HELD with the reason: the new revision waits in «Изменения к публикации» with the old one out.
 *
 * Whoever may not publish, and everyone while the site checks changes first, saves a draft: it waits in «Изменения к
 * публикации» (StoragePublicationQueue).
 *
 * The languages put out are those the record is out (or scheduled) in, the languages the save wrote, and the site's
 * main language for a record never put out; a language taken back from the site stays back.
 */
final readonly class StoragePublishOnSave
{
    public const PUBLISHED = 'published';

    public const SCHEDULED = 'scheduled';

    /** A publication was refused for a reason that has no words of its own. */
    public const REFUSED = 'storage_publication_refused';

    /** Whether the person may publish could not be read: said by the admin's rights, and no refusal of the person. */
    public const UNREADABLE = 'access_role_rights_unreadable';

    /** The same of a save that was to go out later: no time is set. */
    public const UNSCHEDULED = 'storage_publication_unscheduled';

    /** Saved, and its publication was refused: the new revision waits, with the reason, while the old one is out. */
    public const HELD = 'held';

    /** Saved, and nothing to put out: the record was taken back from the site. */
    public const SAVED = 'saved';

    /** Saved as a draft: «Отправлено на публикацию». */
    public const SENT = 'sent';

    /**
     * The outcomes a new record's notice has words for (`notice_record_create_*`); SAVED, a site without languages,
     * reads as the plain «Запись создана».
     */
    public const CREATED = [self::PUBLISHED, self::SCHEDULED, self::SENT, self::HELD];

    /**
     * @param Closure(string, string): bool $allowed whether the person may run a declared operation
     * @param Closure(string, string, array<string, mixed>): ?string $execute runs one, answering why it was refused
     */
    public function __construct(
        private StorageSectionPublication $publication,
        private Closure $allowed,
        private Closure $execute,
        private ?PublicationReview $review = null,
        private ?SitePageRules $pages = null,
        /** @var (Closure(): bool)|null whether the rights asked about could not be read: a «no» of $allowed then says nothing of the person */
        private ?Closure $unreadable = null,
        private ?PublicationFileWords $files = null,
    ) {
    }

    public static function over(StorageSectionPublication $publication, StructureEditorOperations $operations,
        ?PublicationReview $review = null, ?SitePageRules $pages = null, ?PublicationFileWords $files = null): self
    {
        return new self($publication,
            static fn (string $actor, string $operation): bool => $operations->allowed($actor, $operation),
            static function (string $actor, string $operation, array $input) use ($operations): ?string {
                $result = $operations->execute($actor, $operation, $input);

                return $result->successful() ? null : $result->decision->reasonCode;
            }, $review, $pages, static fn (): bool => $operations->unreadable(), $files);
    }

    public function publication(): StorageSectionPublication
    {
        return $this->publication;
    }

    /** The site a schema is published in, or null for a storage without a publishable binding. */
    public function siteOf(string $schemaId): ?string
    {
        return $this->publication->siteOf($schemaId);
    }

    /** Whether the site keeps every save a draft until it is published from the queue. */
    public function reviewFirst(string $site): bool
    {
        return $this->review?->reviewFirst($site) === true;
    }

    /** Whether «Сохранить» of this person puts the record out now. */
    public function publishesNow(string $actor, string $site): bool
    {
        return !$this->reviewFirst($site) && ($this->allowed)($actor, 'storage.publication.publish');
    }

    /** Whether the person may put a saved revision out later (storage.publication.schedule). */
    public function schedules(string $actor): bool
    {
        return ($this->allowed)($actor, 'storage.publication.schedule');
    }

    /**
     * The languages a save puts out: those the record is out or scheduled in, those the save wrote, and the site's
     * main language for a record never put out. One taken back from the site (unpublished, archived) stays back.
     *
     * @param list<string> $written
     * @return list<string>
     *
     * @phpstan-impure
     */
    public function locales(string $schemaId, string $recordId, string $site, array $written = []): array
    {
        $locales = $this->publication->locales($site);
        $out = [];
        $touched = false;
        $back = [];
        foreach ($locales as $locale) {
            $head = $this->publication->head($schemaId, $recordId, $site, $locale);
            $touched = $touched || $head !== null;
            if ($head !== null && !in_array($head->state->value, ['published', 'scheduled'], true)) {
                $back[] = $locale;
            }
            if (in_array($head?->state->value, ['published', 'scheduled'], true)) {
                $out[] = $locale;
            }
        }
        foreach ($written as $locale) {
            if (in_array($locale, $locales, true) && !in_array($locale, $out, true) && !in_array($locale, $back, true)) {
                $out[] = $locale;
            }
        }
        if ($out === [] && !$touched && $locales !== []) {
            $out[] = $locales[0];
        }

        return array_values(array_intersect($locales, $out));
    }

    /**
     * Writes and, by the rules above, puts the new revision out (or schedules it for $later, UTC «Y-m-d H:i:s»). A
     * refused publication keeps the save: HELD, with the reason (a page's own refusal, its address, keeps its words;
     * any other is REFUSED). When it could not be read whether the person may publish, the save is kept a draft too:
     * HELD, UNREADABLE (UNSCHEDULED for $later). Whoever may not schedule is refused before anything is written.
     * `files`: what the person is told of the files in what went out or was given a time (PublicationFileWords), when
     * there is something to say.
     *
     * @param Closure(): int $write the save; answers the record's new revision
     * @param list<string> $written the languages the save wrote
     * @return array{revision: int, outcome: string, locales: list<string>, reason?: string, files?: string}
     *
     * @throws StorageRejected
     */
    public function save(string $actor, string $schemaId, string $recordId, string $site, Closure $write, array $written = [], ?string $later = null): array
    {
        $done = $this->written($actor, $schemaId, $site, static fn (): array => [$recordId, $write()], $written, $later);
        unset($done['record_id']);

        return $done;
    }

    /**
     * «Сохранить» of a new record (tester remark Z-027): created and, by the same rules as a save, put out in the
     * site's main language (or scheduled for $later). Whoever may not publish, and everyone while the site checks
     * changes first, creates a draft (SENT); a refused publication keeps the record a draft (HELD, with the reason).
     *
     * @param Closure(): array{0: string, 1: int} $write creates the record; answers its id and revision
     * @param list<string> $written the languages the write wrote
     * @return array{record_id: string, revision: int, outcome: string, locales: list<string>, reason?: string, files?: string}
     *
     * @throws StorageRejected
     */
    public function create(string $actor, string $schemaId, string $site, Closure $write, array $written = [], ?string $later = null): array
    {
        return $this->written($actor, $schemaId, $site, $write, $written, $later);
    }

    /**
     * @param Closure(): array{0: string, 1: int} $write answers the record's id and its new revision
     * @param list<string> $written
     * @return array{record_id: string, revision: int, outcome: string, locales: list<string>, reason?: string, files?: string}
     *
     * @throws StorageRejected
     */
    private function written(string $actor, string $schemaId, string $site, Closure $write, array $written, ?string $later): array
    {
        if (!($later !== null ? $this->schedules($actor) : $this->publishesNow($actor, $site))) {
            $unread = ($later !== null || !$this->reviewFirst($site)) && $this->unread();
            if ($later !== null && !$unread) {
                throw new StorageRejected('storage_publication_schedule_denied');
            }
            [$recordId, $revision] = $write();
            if ($unread) {
                return ['record_id' => $recordId, 'revision' => $revision, 'outcome' => self::HELD, 'locales' => [],
                    'reason' => $later === null ? self::UNREADABLE : self::UNSCHEDULED];
            }

            return ['record_id' => $recordId, 'revision' => $revision, 'outcome' => self::SENT, 'locales' => []];
        }
        [$recordId, $revision] = $write();
        $locales = $this->locales($schemaId, $recordId, $site, $written);
        $out = [];
        foreach ($locales as $locale) {
            $why = $this->putOut($actor, $schemaId, $recordId, $site, $locale, $revision, $later);
            if ($why !== null) {
                return ['record_id' => $recordId, 'revision' => $revision, 'outcome' => self::HELD, 'locales' => $out,
                    'reason' => match (true) {
                        $why === self::UNREADABLE => $later === null ? self::UNREADABLE : self::UNSCHEDULED,
                        str_starts_with($why, 'site_'), str_starts_with($why, 'storage_publication_') => $why,
                        default => self::REFUSED,
                    }];
            }
            $out[] = $locale;
        }

        $files = $this->files?->of($actor, array_map(static fn (string $locale): array => ['schema_id' => $schemaId, 'record_id' => $recordId,
            'site' => $site, 'locale' => $locale, 'revision' => $revision], $locales)) ?? '';

        // A record taken back from the site in every language is only saved: it stays back.
        return ['record_id' => $recordId, 'revision' => $revision,
            'outcome' => $locales === [] ? self::SAVED : ($later === null ? self::PUBLISHED : self::SCHEDULED), 'locales' => $locales]
            + ($files === '' ? [] : ['files' => $files]);
    }

    /**
     * «Опубликовать» of «Изменения к публикации»: the record's revision goes out in one language now (a scheduled one
     * without waiting). Null when done, else why not.
     */
    public function publishNow(string $actor, string $schemaId, string $recordId, string $site, string $locale, int $revision): ?string
    {
        if (!($this->allowed)($actor, 'storage.publication.publish')) {
            return $this->unread() ? self::UNREADABLE : 'access_denied';
        }

        return $this->putOut($actor, $schemaId, $recordId, $site, $locale, $revision, null);
    }

    /** @phpstan-impure */
    private function unread(): bool
    {
        return $this->unreadable !== null && ($this->unreadable)();
    }

    private function putOut(string $actor, string $schemaId, string $recordId, string $site, string $locale, int $revision, ?string $later): ?string
    {
        // The operation would keep a page's refusal to itself: asked first, so the person is told why.
        $why = $this->pages?->whyNotPublish($schemaId, $recordId, $site, $locale, $revision);
        if ($why !== null) {
            return $why;
        }
        $input = ['schema_id' => $schemaId, 'record_id' => $recordId, 'scope_ref' => $site, 'locale' => $locale, 'revision' => $revision];

        return $later === null
            ? ($this->execute)($actor, 'storage.publication.publish', $input)
            : ($this->execute)($actor, 'storage.publication.schedule', $input + ['scheduled_at' => $later]);
    }
}
