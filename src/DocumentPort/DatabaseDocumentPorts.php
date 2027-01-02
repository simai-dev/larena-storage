<?php

declare(strict_types=1);

namespace Larena\Storage\DocumentPort;

use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use Larena\Property\Runtime\CompositionDocument;
use Larena\Storage\Contracts\LocalizedValues;
use Larena\Storage\Contracts\PublicationLifecycle;
use Larena\Storage\Contracts\StorageWorkbench;
use Larena\Storage\Contracts\StorageWorkbenchRecord;
use Larena\Storage\Contracts\StorageWorkbenchStructure;
use Larena\Storage\Exceptions\StorageConflict;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\FirstRun\SitePagesStorage;
use Larena\Storage\Runtime\PublicationFileWords;
use Larena\Storage\SitePage\SitePageBlocksGuard;
use Larena\Storage\SitePage\SitePageBlocksTranslation;
use Psr\Log\LoggerInterface;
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
 * A site page's document (SitePagesStorage::DOCUMENT_FIELD) in a language where the page shows its own content, «Блоки
 * страницы» or «Текст» (SitePageBlocksGuard::languages(): the editor does not read it), is neither saved nor published:
 * both are refused `invalid` with the diagnostic `replaces-page-blocks` or `replaces-page-text`, nothing is written and
 * the page's content stays as it is; a load names those languages in `not_shown`, as it names a block the site would not
 * show.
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
        private ?LoggerInterface $log = null,
        private ?PublicationFileWords $files = null,
    ) {
    }

    /**
     * The languages in which this element is a site page's document over content of its own the page shows (kept()).
     *
     * @return list<string>
     */
    public function blocksKept(DocumentPortBinding $binding, string $actor): array
    {
        return array_keys($this->kept($binding, $actor));
    }

    /**
     * The languages in which this element is a site page's document over the page's own content, and which: there no
     * document is saved or published (SitePageBlocksGuard). Empty for any other element, or when it cannot be read. A
     * «Текст» is a page's content only in a storage with the site page's content form: a `body` beside a `document` in
     * another storage is a field of its own.
     *
     * @return array<string, SitePageBlocksGuard::BLOCKS|SitePageBlocksGuard::TEXT>
     */
    public function kept(DocumentPortBinding $binding, string $actor): array
    {
        if ($this->blocks === null || $binding->fieldKey !== SitePagesStorage::DOCUMENT_FIELD) {
            return [];
        }
        try {
            $record = $this->workbench->readRecord($binding->scopeRef, $binding->structureId, $binding->recordId, $actor);
            $structure = $this->workbench->readStructure($binding->scopeRef, $binding->structureId, $actor);
            $kept = $this->blocks->languages($structure->schema->schemaId, $binding->recordId, $record->revision, $binding->siteScopeRef, $binding->languages);

            return self::hasContentMode($structure) ? $kept : array_filter($kept, static fn (string $shown): bool => $shown === SitePageBlocksGuard::BLOCKS);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * «Перевести»: the page's own content in one language as the editor's document, kept as a new draft of the record
     * (SitePageBlocksTranslation). Nothing is published: the person checks the draft in the editor and publishes it.
     *
     * Only the language's document is written: the content form, the blocks and the text stay in the record and in its
     * history as they were, so another language goes on showing its own. The site shows a document before any of them,
     * and the guard remembers the content as moved (SitePageBlocksGuard::moved()).
     *
     * Without $language it is the first one held, the main one before the others.
     *
     * Refused, nothing written: `access-denied` for a reader who may not save the page's document (or an archived
     * record), `not-blocks` where the page does not show content of its own in the language, `draft-exists` where the
     * record already holds a document in that language and the person did not ask to replace it, the translation's own
     * reasons (`SitePageBlocksTranslation`: a block of another type, a picture, a table cell, too many nodes),
     * `too-big` past the element's bytes, `invalid` with the host's diagnostics where the host would not keep or show
     * the document, `stale-revision` when the record moved meanwhile.
     *
     * @return array{answer: 'translated', revision: string, nodes: int, language: string, content: string}|array{answer: 'refused', reason: string, nodes?: int, block?: string, diagnostics?: list<array<string, mixed>>}
     */
    public function translateBlocks(DocumentPortBinding $binding, string $actor, bool $replace, ?string $language = null): array
    {
        $refused = static fn (string $reason, array $more = []): array => ['answer' => 'refused', 'reason' => $reason] + $more;
        if ($this->blocks === null || $binding->fieldKey !== SitePagesStorage::DOCUMENT_FIELD || $binding->languages === []) {
            return $refused('not-blocks');
        }
        try {
            $rights = $this->rights->rights($binding, $actor);
            if ($rights === null || $rights['save'] !== true) {
                return $refused('access-denied');
            }
            $record = $this->workbench->readRecord($binding->scopeRef, $binding->structureId, $binding->recordId, $actor);
            $structure = $this->workbench->readStructure($binding->scopeRef, $binding->structureId, $actor);
        } catch (Throwable) {
            return $refused('access-denied');
        }
        if ($record->state !== 'active') {
            return $refused('access-denied');
        }
        $values = $record->values;
        if (!self::hasContentMode($structure)) {
            // Only a storage of site pages shows a document in the place of its blocks or text.
            return $refused('not-blocks');
        }
        $schemaId = $structure->schema->schemaId;
        $kept = $this->kept($binding, $actor);
        $language ??= array_key_first($kept) ?? $binding->languages[0];
        $shown = $kept[$language] ?? null;
        if ($shown === null) {
            return $refused('not-blocks');
        }
        $field = is_array($values[$binding->fieldKey] ?? null) ? $values[$binding->fieldKey] : [];
        if (!$replace && is_array($field[$language] ?? null) && $field[$language] !== []) {
            return $refused('draft-exists');
        }
        $documentId = SitePageBlocksTranslation::documentId((string) ($binding->target['ref'] ?? ''));
        $content = $this->blocks->contentAt($schemaId, $binding->recordId, $record->revision, $language, $shown);
        $made = is_string($content)
            ? SitePageBlocksTranslation::of($content, $documentId, $language, $binding->limits['max_nodes'])
            : SitePageBlocksTranslation::document($content, $documentId, $language, $binding->limits['max_nodes']);
        if (!isset($made['document'])) {
            return $refused($made['reason'], array_diff_key($made, ['reason' => true]));
        }
        $document = $made['document'];
        if ($this->saveCheck instanceof DocumentSaveCanonical) {
            $document = $this->saveCheck->canonical($binding, $actor, $language, $document);
        }
        if (CompositionDocument::bytes($document) > $binding->limits['max_bytes']) {
            return $refused('too-big');
        }
        $diagnostics = [...($this->saveCheck?->refusals($binding, $actor, $language, $document, $field) ?? []),
            ...($this->publishCheck?->refusals($binding, $language, $document) ?? [])];
        if ($diagnostics !== []) {
            return $refused('invalid', ['diagnostics' => $diagnostics]);
        }
        $field[$language] = $document;
        $next = $values;
        $next[$binding->fieldKey] = $field;
        $guard = $this->blocks;
        try {
            $written = $this->database->transaction(function () use ($guard, $binding, $record, $next, $actor, $shown, $schemaId, $language): StorageWorkbenchRecord {
                $written = $this->workbench->updateRecord($binding->scopeRef, $binding->structureId, $binding->recordId,
                    $record->revision, $next, $actor, 'site-page-' . $shown . '-translation');
                $guard->moved($schemaId, $binding->recordId, $record->revision, $language, $shown, $actor);

                return $written;
            });
        } catch (StorageConflict) {
            return $refused('stale-revision');
        } catch (StorageRejected $rejected) {
            if ($rejected->reasonCode === 'storage_workbench_record_revision_conflict') {
                return $refused('stale-revision');
            }
            // The person reads words; the code is Storage's and goes to the log (security review of 1.7.91).
            $this->log?->warning('storage_page_blocks_translation_refused', ['reason' => $rejected->reasonCode,
                'structure' => $binding->structureId, 'record' => $binding->recordId, 'language' => $language]);

            return $refused('invalid',
                ['diagnostics' => [['code' => 'invalid', 'path' => '/values/' . $language, 'message' => $this->word('translate.refused')]]]);
        } catch (Throwable) {
            return $refused('storage-unavailable');
        }

        return ['answer' => 'translated', 'revision' => (string) $written->revision, 'nodes' => $made['nodes'], 'language' => $language, 'content' => $shown];
    }

    /** Whether the record's storage has the site page's content form (SitePagesStorage: «Текст» or «Блоки»). */
    private static function hasContentMode(StorageWorkbenchStructure $structure): bool
    {
        foreach ($structure->fields as $field) {
            if (($field['key'] ?? null) === 'content_mode') {
                return true;
            }
        }

        return false;
    }

    /**
     * «Убрать черновик документа» (review of 1.7.88): the editor's document is taken out of the page's draft in the
     * languages where the page shows its own content, blocks or text (blocksKept()), so the page is published again with
     * it. Only who may save the page does it; that content, the other languages and the revision out on the site are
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
        $kept = $this->kept($binding, $actor);
        // A draft without a document: where the page shows its earlier content, the person is told that it is that content
        // which stands in the way; else that there is nothing to publish yet.
        $nothing = fn (array $languages): array => [['code' => DocumentPort::NOTHING_TO_PUBLISH, 'path' => '/values', 'message' => $this->word('nothing_to_publish')]];
        if ($kept !== []) {
            // The page's own content stays: no document is kept or put out in its place, whatever else the host checks.
            $refusal = fn (string $language): array => [$kept[$language] === SitePageBlocksGuard::TEXT
                ? ['code' => SitePageBlocksGuard::PORT_CODE_TEXT, 'path' => '/values/' . $language,
                    'reason' => SitePageBlocksGuard::REPLACES_TEXT, 'message' => $this->word('text_refused')]
                : ['code' => SitePageBlocksGuard::PORT_CODE, 'path' => '/values/' . $language,
                    'reason' => SitePageBlocksGuard::REPLACES_BLOCKS, 'message' => $this->word('blocks_kept')]];
            $nothing = static function (array $languages) use ($kept, $refusal, $nothing): array {
                $held = array_values(array_filter($languages, static fn (string $language): bool => isset($kept[$language])));

                return $held === [] ? $nothing($languages)
                    : array_merge(...array_map(static fn (string $language): array => array_map(static fn (array $entry): array => $entry + ['language' => $language], $refusal($language)), $held));
            };
            $publishing = static fn (string $language, array $document): array => isset($kept[$language])
                ? $refusal($language) : ($check === null ? [] : $check->refusals($binding, $language, $document));
            $keeping = static fn (string $language, array $document, array $current): array => isset($kept[$language])
                ? $refusal($language) : ($saving === null ? [] : $saving->refusals($binding, $actor, $language, $document, $current));
        }

        $store = new DatabaseDocumentPortStore($this->database, $this->workbench, $this->publications, $binding, $actor, $this->translations, $this->blocks);
        $files = $this->files;

        return DocumentPort::bound($element, $store,
            $publishing, $keeping,
            $saving instanceof DocumentSaveCanonical ? static fn (string $language, array $document): array => $saving->canonical($binding, $actor, $language, $document) : null,
            $nothing,
            $files === null ? null : static fn (string $revision, array $languages): string => $files->of($actor, static fn (): array => $store->outgoing($revision, $languages)));
    }

    /** The words a person is told, in the reader's language; the key itself where no translator answers. */
    private function word(string $key): string
    {
        $full = 'larena-storage::admin.section.document_editor.' . $key;
        $word = $this->translator?->get($full);

        return is_string($word) && $word !== $full ? $word : $key;
    }
}
