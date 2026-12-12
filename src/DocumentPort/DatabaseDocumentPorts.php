<?php

declare(strict_types=1);

namespace Larena\Storage\DocumentPort;

use Illuminate\Database\ConnectionInterface;
use Larena\Storage\Contracts\LocalizedValues;
use Larena\Storage\Contracts\PublicationLifecycle;
use Larena\Storage\Contracts\StorageWorkbench;
use Larena\Storage\Exceptions\StorageConflict;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\FirstRun\SitePagesStorage;
use Larena\Storage\SitePage\SitePageBlocksGuard;
use InvalidArgumentException;
use Throwable;

/**
 * Opens the document port of one bound record field for one reader, as each request does: no reader (the session
 * ended) is session-expired, a reader who may not read the record is access-denied, a record that is not there is
 * not-found, a store that cannot be reached is storage-unavailable; else the port over the record with the rights
 * of the reader (an archived record is not written). The element announces `history`, and `publish` when the binding
 * names a site; `levels` (area inheritance) comes later, so every page carries all of its areas. Where the host
 * binds a DocumentPublishCheck, a publication and a rollback ask it first: a document the site would not show is refused `invalid`
 * with the check's diagnostics, and the draft stays as saved. Where it binds a DocumentSaveCheck, a save asks it for the
 * person saving: what they may not keep refuses the save `invalid` with the check's diagnostics, and nothing is written.
 * A check that is also a DocumentSaveCanonical puts each document the save writes in the host's form first.
 *
 * A site page's document (SitePagesStorage::DOCUMENT_FIELD) in a language where the page shows its «Блоки страницы»
 * (SitePageBlocksGuard::languages(): the editor does not read them yet) is neither saved nor published: both are
 * refused `invalid` with the diagnostic `replaces-page-blocks`, nothing is written and the page's blocks stay as they
 * are; a load names those languages in `not_shown`, as it names a block the site would not show.
 */
final readonly class DatabaseDocumentPorts
{
    public function __construct(
        private ConnectionInterface $database,
        private StorageWorkbench $workbench,
        private PublicationLifecycle $publications,
        private DocumentPortRights $rights,
        private ?LocalizedValues $translations = null,
        private ?DocumentPublishCheck $publishCheck = null,
        private ?DocumentSaveCheck $saveCheck = null,
        private ?SitePageBlocksGuard $blocks = null,
        private ?\Illuminate\Contracts\Translation\Translator $translator = null,
    ) {
    }

    /**
     * The languages in which this element is a site page's document over «Блоки страницы» the page shows: there no
     * document is saved or published (SitePageBlocksGuard). Empty for any other element, or when it cannot be read.
     *
     * @return list<string>
     */
    public function blocksKept(DocumentPortBinding $binding, string $actor): array
    {
        if ($this->blocks === null || $binding->fieldKey !== SitePagesStorage::DOCUMENT_FIELD) {
            return [];
        }
        try {
            $record = $this->workbench->readRecord($binding->scopeRef, $binding->structureId, $binding->recordId, $actor);
            $schemaId = $this->workbench->readStructure($binding->scopeRef, $binding->structureId, $actor)->schema->schemaId;

            return $this->blocks->languages($schemaId, $binding->recordId, $record->revision, $binding->siteScopeRef, $binding->languages);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * «Убрать черновик документа» (review of 1.7.88): the editor's document is taken out of the page's draft in the
     * languages where the page shows its «Блоки страницы» (blocksKept()), so the page is published again with its
     * blocks. Only who may save the page does it; the blocks, the other languages and the revision out on the site are
     * not touched: the draft becomes a new revision without the document.
     *
     * @return array{answer: 'cleared', revision: string, languages: list<string>}|array{answer: 'refused', reason: string}
     */
    public function clearDraft(DocumentPortBinding $binding, string $actor): array
    {
        $refused = static fn (string $reason): array => ['answer' => 'refused', 'reason' => $reason];
        if ($this->blocks === null || $binding->fieldKey !== SitePagesStorage::DOCUMENT_FIELD) {
            return $refused('not-blocks');
        }
        try {
            $rights = $this->rights->rights($binding, $actor);
            if ($rights === null || $rights['save'] !== true) {
                return $refused('access-denied');
            }
            $record = $this->workbench->readRecord($binding->scopeRef, $binding->structureId, $binding->recordId, $actor);
        } catch (Throwable) {
            return $refused('access-denied');
        }
        if ($record->state !== 'active') {
            return $refused('access-denied');
        }
        $field = $record->values[$binding->fieldKey] ?? null;
        if (is_string($field) && $field !== '') {
            $field = json_decode($field, true);
        }
        $field = is_array($field) ? $field : [];
        $languages = array_values(array_filter($this->blocksKept($binding, $actor),
            static fn (string $language): bool => is_array($field[$language] ?? null) && $field[$language] !== []));
        if ($languages === []) {
            return $refused('no-draft');
        }
        foreach ($languages as $language) {
            unset($field[$language]);
        }
        $next = $record->values;
        if ($field === []) {
            unset($next[$binding->fieldKey]);
        } else {
            $next[$binding->fieldKey] = $field;
        }
        try {
            $written = $this->workbench->updateRecord($binding->scopeRef, $binding->structureId, $binding->recordId,
                $record->revision, $next, $actor, 'site-page-document-draft-cleared');
        } catch (StorageConflict) {
            return $refused('stale-revision');
        } catch (StorageRejected $rejected) {
            return $refused($rejected->reasonCode === 'storage_workbench_record_revision_conflict' ? 'stale-revision' : 'invalid');
        } catch (Throwable) {
            return $refused('storage-unavailable');
        }

        return ['answer' => 'cleared', 'revision' => (string) $written->revision, 'languages' => $languages];
    }

    public function open(DocumentPortBinding $binding, ?string $actor): DocumentPort
    {
        if ($actor === null || trim($actor) === '') {
            return DocumentPort::refusing('session-expired');
        }
        try {
            $rights = $this->rights->rights($binding, $actor);
            if ($rights === null) {
                return DocumentPort::refusing('access-denied');
            }
            $record = $this->workbench->readRecord($binding->scopeRef, $binding->structureId, $binding->recordId, $actor);
        } catch (StorageRejected $rejected) {
            $reason = DocumentPort::reason($rejected->reasonCode);

            return DocumentPort::refusing(in_array($reason, ['access-denied', 'not-found', 'storage-unavailable'], true) ? $reason : 'not-found');
        } catch (InvalidArgumentException) {
            // A record id or structure id the workbench does not accept names no record.
            return DocumentPort::refusing('not-found');
        } catch (Throwable) {
            return DocumentPort::refusing('storage-unavailable');
        }
        if ($record->state !== 'active') {
            $rights = ['save' => false, 'publish' => false];
        }
        $element = new DocumentPortElement($binding->target, $binding->languages, $binding->capabilities(), $binding->limits, $rights);

        $check = $this->publishCheck;
        $saving = $this->saveCheck;
        $publishing = $check === null ? null : static fn (string $language, array $document): array => $check->refusals($binding, $language, $document);
        $keeping = $saving === null ? null : static fn (string $language, array $document, array $current): array => $saving->refusals($binding, $actor, $language, $document, $current);
        $kept = $this->blocksKept($binding, $actor);
        if ($kept !== []) {
            // The page's blocks stay: no document is kept or put out in their place, whatever else the host checks.
            $refusal = fn (string $language): array => [['code' => SitePageBlocksGuard::PORT_CODE, 'path' => '/values/' . $language,
                'reason' => SitePageBlocksGuard::REPLACES_BLOCKS, 'message' => $this->word('blocks_kept')]];
            $publishing = static fn (string $language, array $document): array => in_array($language, $kept, true)
                ? $refusal($language) : ($check === null ? [] : $check->refusals($binding, $language, $document));
            $keeping = static fn (string $language, array $document, array $current): array => in_array($language, $kept, true)
                ? $refusal($language) : ($saving === null ? [] : $saving->refusals($binding, $actor, $language, $document, $current));
        }

        return DocumentPort::bound($element, new DatabaseDocumentPortStore($this->database, $this->workbench, $this->publications, $binding, $actor, $this->translations),
            $publishing, $keeping,
            $saving instanceof DocumentSaveCanonical ? static fn (string $language, array $document): array => $saving->canonical($binding, $actor, $language, $document) : null);
    }

    /** The words a person is told, in the reader's language; the key itself where no translator answers. */
    private function word(string $key): string
    {
        $full = 'larena-storage::admin.section.document_editor.' . $key;
        $word = $this->translator?->get($full);

        return is_string($word) && $word !== $full ? $word : $key;
    }
}
