<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Larena\Core\Contracts\ScopeRefResolver;
use Larena\Core\Contracts\ScopeRegistry;
use Larena\Core\Contracts\ScopeResourceBindings;
use Larena\Filesystem\Services\SafeFileService;
use Throwable;

/**
 * The address a visitor's page draws a media reference of its document at. A page document names a picture or a
 * file the site keeps as `media:<id>` (the Document port's form, written by the page editor's upload); the id is the
 * kept file's, and no address is stored.
 *
 * A visitor is given an address only for a file kept for the page's own site: a public one, or one protected for a
 * space the page lies in (stage «Э2», T-041: the picture an author put on a page of a closed space) — the visitor of
 * that page reads every space on its way up already, or the page would not be drawn for them. Anything else has none:
 * a reference that is no id, a file that is not there, a file of another site, a private file, and a file protected
 * for a space the page does not lie in. The answer for all of them is the same null, so a page tells nothing about a
 * file its visitor may not have; the place of the picture stays empty. The file itself is served by the file
 * service's own public address, which checks the file again when it is asked for (a protected one: only to the
 * readers of its space, 404 to everyone else).
 *
 * Where the file service, the scope resolver or the scope bindings are not installed, no reference has an address.
 */
final readonly class SitePageMedia
{
    public const PREFIX = 'media:';

    public const FILE = 'filesystem.logical_file';

    private const ID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D';

    public function __construct(
        private ?SafeFileService $files = null,
        private ?ScopeRefResolver $scopes = null,
        private ?ScopeResourceBindings $resources = null,
        // The site's page tree and its spaces: a file protected for a space is drawn on the pages of that space only.
        private ?SitePageTree $tree = null,
        private ?ScopeRegistry $registry = null,
    ) {
    }

    /**
     * The address of the file a reference names, for a page of the site ($page: its record id; without it, or without
     * the page tree, only a public file has one); null when the visitor has none.
     */
    public function address(string $siteScopeRef, string $reference, ?string $page = null): ?string
    {
        if ($this->files === null || $this->scopes === null || $this->resources === null || !str_starts_with($reference, self::PREFIX)) {
            return null;
        }
        $id = substr($reference, strlen(self::PREFIX));
        if (preg_match(self::ID, $id) !== 1) {
            return null;
        }
        try {
            $site = $this->scopes->resolve($siteScopeRef);
            if ($site === null) {
                return null;
            }
            $file = $this->files->require($id);
            if (!$this->resources->belongsTo(self::FILE, $id, $site->ref)) {
                return null;
            }
            if ($file->visibility !== 'public' && !($file->visibility === 'protected' && is_string($file->access_scope_ref)
                && in_array($file->access_scope_ref, $this->spacesOf($site->ref->toString(), $page), true))) {
                return null;
            }
            $address = $this->files->publicUrl($file);

            return $address !== '' ? $address : null;
        } catch (Throwable) {
            // A file the service does not know, a site with no public file address, a store that does not answer.
            return null;
        }
    }

    /**
     * The spaces a page of the site lies in, the innermost first (SitePageSpaces::readPathOf()); none without a page or
     * the page tree.
     *
     * @return list<string>
     */
    private function spacesOf(string $site, ?string $page): array
    {
        if ($page === null || $page === '' || $this->tree === null || $this->registry === null) {
            return [];
        }
        $schema = $this->tree->schemaOf($site);

        return $schema === null ? [] : (new SitePageSpaces($this->tree, $this->registry))->readPathOf($schema, $page);
    }
}
