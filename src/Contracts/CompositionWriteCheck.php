<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

/**
 * The host's word on a page document written to a record, whoever writes it and however: the page editor's document
 * port, the record card, the administration API, a command. Storage keeps a document and knows nothing of what its
 * blocks read; whoever answers the blocks' data (Layout's source port, behind a bridge of the application) answers here,
 * so a block bound to a source the writer may not choose is never kept (larena-specs `larena-page-assembly.md` §6.5).
 *
 * VersionedStorage asks it in the transaction of every record version it writes, for each language of a `composition`
 * field whose document the write changes; a language the write leaves as it was is not asked. A refusal refuses the
 * write as a whole: StorageValuesRejected with the rule `source_not_allowed` on the field (REST answers 422), and
 * nothing is kept. A record's history imported (VersionedStorage::importRecord(), a SitePack) is asked too, for the
 * importer: each version for the documents it changes from the version before, the first for all of them; a refusal
 * imports nothing.
 *
 * No check bound: a write is not held back, as before.
 */
interface CompositionWriteCheck
{
    /**
     * @param string $actor who writes
     * @param string $language the language of the document
     * @param array<string, mixed> $document the document as it would be kept
     * @param array<string, mixed> $kept the documents the field held before the write, by language: a block bound as it
     *        was there is kept whoever chose it
     * @return list<array<string, mixed>> one entry for each part the writer may not keep: `code` (the host's reason) and
     *         `path` (a JSON pointer in the document), and beside them what the host tells a person; empty when the
     *         document may be kept
     */
    public function refusals(string $actor, string $language, array $document, array $kept): array;
}
