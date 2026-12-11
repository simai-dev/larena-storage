<?php

declare(strict_types=1);

namespace Larena\Storage\DocumentPort;

/**
 * The host's word on a document before it is saved, for the person who saves it: what in the document this person
 * may not put on the page. Storage keeps a document and knows nothing of what its blocks read; whoever answers the
 * blocks' data (Layout's source port, behind a bridge of the application) answers here, so a block bound to a source
 * the author may not choose is never kept.
 *
 * Asked for each language a save writes, after the port's own checks and before the write. A refusal keeps nothing:
 * the save is refused `invalid` with the check's diagnostics, and the draft stays as it was.
 *
 * No check bound: a save is not held back, as before.
 */
interface DocumentSaveCheck
{
    /**
     * @param DocumentPortBinding $binding the record field being saved
     * @param string $actor the person who saves
     * @param string $language the language of the document
     * @param array<string, mixed> $document the document as it would be kept
     * @param array<string, mixed> $current the documents the draft holds now, by language (what the person found)
     * @return list<array<string, mixed>> one diagnostic of the document port for each part the person may not keep:
     *         `code`, `path` and beside them what the host tells a person (`node`, `message`); empty when the document
     *         may be saved
     */
    public function refusals(DocumentPortBinding $binding, string $actor, string $language, array $document, array $current): array;
}
