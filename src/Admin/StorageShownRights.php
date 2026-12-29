<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use Larena\Storage\Admin\Contracts\StorageWorkbenchGateway;

/**
 * Which question about a right a screen of the Storage section asks: the strict one, which records a refusal, or the
 * one for display, which only says what the screen may offer.
 *
 * A screen that is shown asks for display. An action asks for display too, so that the answer it draws names every
 * button, and then asks strictly the one right it was refused for: one attempt leaves one record. What the caller is
 * doing is named by the code of the screen alone; nothing of the request says «for display».
 */
final readonly class StorageShownRights
{
    /**
     * The section's snapshot for a screen that is shown.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public static function shown(StorageWorkbenchGateway $gateway, string $actor, ?string $scope, array $query): array
    {
        return $gateway->snapshot($actor, $scope, ['display' => true] + $query);
    }

    /**
     * The section's snapshot for an action that needs every one of $needed: the first right not held is asked strictly.
     *
     * @param array<string, mixed> $query
     * @param list<string> $needed action names of {@see StorageSectionGateway::permissions()}
     * @return array<string, mixed>
     */
    public static function every(StorageWorkbenchGateway $gateway, string $actor, ?string $scope, array $query, array $needed): array
    {
        $state = self::shown($gateway, $actor, $scope, $query);
        foreach ($needed as $action) {
            if (self::refused($state, $action)) {
                self::record($gateway, $actor, $scope, $query, $action);

                break;
            }
        }

        return $state;
    }

    /**
     * The section's snapshot for an action any one of $needed allows: with none held the first is asked strictly.
     *
     * @param array<string, mixed> $query
     * @param non-empty-list<string> $needed
     * @return array<string, mixed>
     */
    public static function either(StorageWorkbenchGateway $gateway, string $actor, ?string $scope, array $query, array $needed): array
    {
        $state = self::shown($gateway, $actor, $scope, $query);
        foreach ($needed as $action) {
            if (!self::refused($state, $action)) {
                return $state;
            }
        }
        self::record($gateway, $actor, $scope, $query, $needed[0]);

        return $state;
    }

    /** @param array<string, mixed> $state */
    private static function refused(array $state, string $action): bool
    {
        return ($state['status'] ?? null) === 'ok' && is_array($state['permissions'] ?? null) && ($state['permissions'][$action] ?? false) !== true;
    }

    /** @param array<string, mixed> $query */
    private static function record(StorageWorkbenchGateway $gateway, string $actor, ?string $scope, array $query, string $action): void
    {
        $gateway->snapshot($actor, $scope, ['records' => 'skip', 'permissions' => [$action]]
            + array_intersect_key($query, ['surface' => true, 'structure_id' => true, 'include_archived_structures' => true]));
    }
}
