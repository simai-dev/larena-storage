<?php

declare(strict_types=1);

namespace Larena\Storage\DocumentPort;

/**
 * The host's form of a document as it is kept, for the person who saves it: what an editor writes in its own words
 * the host keeps in its own (Layout's source port: a block bound by the Framework's editor with the owner `host` is
 * kept with the source's real owner). Storage knows nothing of what its blocks read; the host's DocumentSaveCheck may
 * also implement this.
 *
 * Asked for each language a save writes, after the port's checks of the document as sent; the document it returns
 * is held to the element's limits of nodes and bytes again (one document, then all languages together) and then to
 * the host's DocumentSaveCheck, which see the document as it would be kept. It changes the words of the document, never what the person may keep: the
 * check still decides. A host without it keeps the document as sent.
 */
interface DocumentSaveCanonical
{
    /**
     * @param DocumentPortBinding $binding the record field being saved
     * @param string $actor the person who saves
     * @param string $language the language of the document
     * @param array<string, mixed> $document the document as the person sent it
     * @return array<string, mixed> the document as it is kept
     */
    public function canonical(DocumentPortBinding $binding, string $actor, string $language, array $document): array;
}
