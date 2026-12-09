<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Larena\Core\Contracts\ScopeRefResolver;
use Larena\Core\Contracts\ScopeResourceBindings;
use Larena\Filesystem\Services\SafeFileService;
use Throwable;

/**
 * The address a visitor's page draws a media reference of its document at. A page document names a picture or a
 * file the site keeps as `media:<id>` (the Document port's form, written by the page editor's upload); the id is the
 * kept file's, and no address is stored.
 *
 * A visitor is given an address only for a public file kept for the page's own site. Anything else has none: a
 * reference that is no id, a file that is not there, a file of another site, and a file that is not public (private,
 * or protected for a closed space). The answer for all of them is the same null, so a page tells nothing about a
 * file its visitor may not have; the place of the picture stays empty. The file itself is served by the file
 * service's own public address, which checks the file again when it is asked for.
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
    ) {
    }

    /** The public address of the file a reference names, for a page of the site; null when the visitor has none. */
    public function address(string $siteScopeRef, string $reference): ?string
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
            if ($file->visibility !== 'public' || !$this->resources->belongsTo(self::FILE, $id, $site->ref)) {
                return null;
            }
            $address = $this->files->publicUrl($file);

            return $address !== '' ? $address : null;
        } catch (Throwable) {
            // A file the service does not know, a site with no public file address, a store that does not answer.
            return null;
        }
    }
}
