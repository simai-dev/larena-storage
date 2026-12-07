<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Closure;
use Illuminate\Database\Connection;
use Larena\Admin\Runtime\StructureEditorOperations;
use Larena\Storage\Contracts\PublicationReview;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\SitePage\SitePageRules;

/**
 * «Сохранить» publishes (owner decision 2026-12-07, journal 68, larena-specs admin-navigation piece 5): a record of a
 * storage bound to a publishable role in a site, saved by a person who may publish (storage.publication.publish) while
 * the site does not check changes first (PublicationReview), is written and put out in one transaction, through the
 * declared storage.publication.* operations, so the rights, the audit and the guards are the ones «Опубликовать» goes
 * through. A refused publication rolls the write back. «Опубликовать позже» schedules the new revision the same way.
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

    /** The publication of a save was refused: nothing of it is kept. */
    public const REFUSED = 'storage_publication_refused';

    /** Saved, and nothing to put out: the record was taken back from the site. */
    public const SAVED = 'saved';

    /** Saved as a draft: «Отправлено на публикацию». */
    public const SENT = 'sent';

    /**
     * @param Closure(string, string): bool $allowed whether the person may run a declared operation
     * @param Closure(string, string, array<string, mixed>): ?string $execute runs one, answering why it was refused
     */
    public function __construct(
        private Connection $database,
        private StorageSectionPublication $publication,
        private Closure $allowed,
        private Closure $execute,
        private ?PublicationReview $review = null,
        private ?SitePageRules $pages = null,
    ) {
    }

    public static function over(Connection $database, StorageSectionPublication $publication, StructureEditorOperations $operations,
        ?PublicationReview $review = null, ?SitePageRules $pages = null): self
    {
        return new self($database, $publication,
            static fn (string $actor, string $operation): bool => $operations->allowed($actor, $operation),
            static function (string $actor, string $operation, array $input) use ($operations): ?string {
                $result = $operations->execute($actor, $operation, $input);

                return $result->successful() ? null : $result->decision->reasonCode;
            }, $review, $pages);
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
     * Writes and, by the rules above, puts the new revision out (or schedules it for $later, UTC «Y-m-d H:i:s»), all in
     * one transaction: a refused publication undoes the write (StorageRejected with its reason).
     *
     * @param Closure(): int $write the save; answers the record's new revision
     * @param list<string> $written the languages the save wrote
     * @return array{revision: int, outcome: string, locales: list<string>}
     *
     * @throws StorageRejected
     */
    public function save(string $actor, string $schemaId, string $recordId, string $site, Closure $write, array $written = [], ?string $later = null): array
    {
        if ($later !== null && !$this->schedules($actor)) {
            throw new StorageRejected('storage_publication_schedule_denied');
        }
        if ($later === null && !$this->publishesNow($actor, $site)) {
            return ['revision' => $write(), 'outcome' => self::SENT, 'locales' => []];
        }

        return $this->database->transaction(function () use ($actor, $schemaId, $recordId, $site, $write, $written, $later): array {
            $revision = $write();
            $locales = $this->locales($schemaId, $recordId, $site, $written);
            foreach ($locales as $locale) {
                $why = $this->putOut($actor, $schemaId, $recordId, $site, $locale, $revision, $later);
                if ($why !== null) {
                    // A page's own refusal (its address) keeps its words; any other is the publication's.
                    throw new StorageRejected(str_starts_with($why, 'site_') || str_starts_with($why, 'storage_publication_') ? $why : self::REFUSED);
                }
            }

            // A record taken back from the site in every language is only saved: it stays back.
            return ['revision' => $revision, 'outcome' => $locales === [] ? self::SAVED : ($later === null ? self::PUBLISHED : self::SCHEDULED), 'locales' => $locales];
        });
    }

    /**
     * «Опубликовать» of «Изменения к публикации»: the record's revision goes out in one language now (a scheduled one
     * without waiting). Null when done, else why not.
     */
    public function publishNow(string $actor, string $schemaId, string $recordId, string $site, string $locale, int $revision): ?string
    {
        if (!($this->allowed)($actor, 'storage.publication.publish')) {
            return 'access_denied';
        }

        return $this->putOut($actor, $schemaId, $recordId, $site, $locale, $revision, null);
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
