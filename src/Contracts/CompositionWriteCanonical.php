<?php

declare(strict_types=1);

namespace Larena\Storage\Contracts;

/**
 * The host's form of a page document written to a record, whoever writes it and however (the record card, the
 * administration API, a restored version, a command): what an editor wrote in its own words the host keeps in its own
 * (Layout's source port: a block bound with the owner `host` is kept with the source's real owner). The host's
 * CompositionWriteCheck may also implement this.
 *
 * VersionedStorage asks it in the transaction of the write, for each language of a `composition` field whose document
 * the write changes, before the check, which then sees the document as it is kept; each field it changed is held to
 * its type again (a document's nodes and bytes, the field's constraints) and the record's values to their size cap. It changes the words of a document, never what the writer may keep: the check still decides.
 * A language the write leaves as it was is not asked.
 */
interface CompositionWriteCanonical
{
    /**
     * @param string $actor who writes
     * @param string $language the language of the document
     * @param array<string, mixed> $document the document as written
     * @return array<string, mixed> the document as it is kept
     */
    public function canonical(string $actor, string $language, array $document): array;
}
