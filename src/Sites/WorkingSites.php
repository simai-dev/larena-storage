<?php

declare(strict_types=1);

namespace Larena\Storage\Sites;

/**
 * Where a person works, as Storage asks it: Access's Larena\Access\Contracts\WorkingSite and nothing beside it
 * ({@see AccessWorkingSites}). Whose storage a schema is, Storage answers itself ({@see SchemaSites}).
 */
interface WorkingSites
{
    /** @param string $siteRef a site's data reference (ScopeRecord::dataRef()) */
    public function worksIn(string $subjectRef, string $siteRef): bool;

    /** The administrator, or one who works across every organization. */
    public function worksInEverySite(string $subjectRef): bool;
}
