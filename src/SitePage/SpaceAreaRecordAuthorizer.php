<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

use Larena\Access\Contracts\ActorOperationAuthorizer;

/**
 * The record rights of the admin's storages for a person limited to spaces (stage «Э1»). The workbench reads and
 * writes records through the versioned storage, which asks storage.record.read, .create and .update: rights a node
 * grant never opens, because the versioned storage answers them everywhere (REST, commands, SitePack) unnarrowed. Only
 * the workbench's own copy of the versioned storage is given this authorizer: every workbench operation has asked its
 * own right and kept the record in the person's area (SpaceRecordArea) before it reaches a record, so for such a person
 * the record right is asked as the workbench's narrowed one. Anyone else is asked the record right as before.
 */
final readonly class SpaceAreaRecordAuthorizer implements ActorOperationAuthorizer
{
    /** The versioned storage's record rights and the workbench's narrowed ones asked in their place. */
    public const NARROWED = [
        'storage.record.read' => 'storage.workbench.record.read',
        'storage.record.create' => 'storage.workbench.record.create',
        'storage.record.update' => 'storage.workbench.record.update',
    ];

    public function __construct(
        private ActorOperationAuthorizer $inner,
        private SpaceRecordArea $area,
    ) {
    }

    public function assertAllowed(string $actor, string $operation): void
    {
        $narrowed = self::NARROWED[$operation] ?? null;
        // Limited for this very operation: a site's reader who is a space's author reads the whole site but writes the
        // space only, so the write is asked as the workbench's narrowed one and kept in the space (Stands, 1.7.55).
        $this->inner->assertAllowed($actor, $narrowed !== null && $this->area->isLimited($actor, $narrowed) ? $narrowed : $operation);
    }
}
