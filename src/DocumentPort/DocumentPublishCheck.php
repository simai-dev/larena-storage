<?php

declare(strict_types=1);

namespace Larena\Storage\DocumentPort;

/**
 * The host's last word before a document is published: what would keep the page from being shown where the
 * publication puts it. Storage keeps a document and does not draw it; whoever draws it (Layout's renderer, behind a
 * bridge of the application) answers here, so a page the site would not show is not put out.
 *
 * Asked before a publication and before a rollback alike: a publication that holds such a block is not put back.
 *
 * No check bound: a publication is not held back, as before.
 */
interface DocumentPublishCheck
{
    /**
     * @param DocumentPortBinding $binding the record field being published
     * @param string $language the language of the document
     * @param array<string, mixed> $document the document as the draft holds it
     * @return list<array<string, mixed>> one diagnostic of the document port for each block that keeps the page from
     *         being shown: `code`, `severity` (error), `path`, `language`, and beside them what the host tells a
     *         person (`node`, `type`, `block`: the block's name, `message`: the words in the reader's language);
     *         empty when the document may be published
     */
    public function refusals(DocumentPortBinding $binding, string $language, array $document): array;
}
