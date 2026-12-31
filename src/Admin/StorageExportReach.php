<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Storage\SitePage\SpaceRecordArea;

/**
 * What a person's list of a storage is taken from: the scope they work in, the spaces they are limited to and the
 * fields a file carries. A background export keeps it beside its file, and the file is given out while everything it was
 * made from is still open to the person: compared by what the server selects by, never by the names of roles.
 */
final readonly class StorageExportReach
{
    private const LIST = 'storage.workbench.record.list';

    public function __construct(private ActorOperationAuthorizer $authorizer, private ?SpaceRecordArea $area = null)
    {
    }

    /**
     * Asks for the right to the list first: no spaces to be limited to is also what a person without the right has.
     *
     * @param list<string> $columns
     * @return array{scope_ref: string, spaces: list<string>|null, columns: list<string>} spaces: null when not limited to any
     *
     * @throws AccessMutationRejected without the right to the list
     */
    public function of(string $actor, string $scopeRef, array $columns): array
    {
        $this->authorizer->assertAllowed($actor, self::LIST);

        return ['scope_ref' => $scopeRef, 'spaces' => $this->area?->spacesOf($actor, self::LIST), 'columns' => $columns];
    }

    /**
     * Whether all of what a file was made from is within what is open now; what was not kept is not.
     *
     * @param array{scope_ref: string, spaces: list<string>|null, columns: list<string>} $now
     */
    public static function covers(mixed $kept, array $now): bool
    {
        if (!is_array($kept) || !array_key_exists('spaces', $kept) || !is_array($kept['columns'] ?? null)
            || ($kept['scope_ref'] ?? null) !== $now['scope_ref'] || array_diff($kept['columns'], $now['columns']) !== []) {
            return false;
        }

        return $now['spaces'] === null || (is_array($kept['spaces']) && array_diff($kept['spaces'], $now['spaces']) === []);
    }

    /**
     * Whether what is open now is neither less nor more than what was kept.
     *
     * @param array{scope_ref: string, spaces: list<string>|null, columns: list<string>} $now
     */
    public static function same(mixed $kept, array $now): bool
    {
        return self::covers($kept, $now) && is_array($kept) && ($kept['spaces'] === null
            ? $now['spaces'] === null : $now['spaces'] !== null && array_diff($now['spaces'], $kept['spaces']) === []);
    }
}
