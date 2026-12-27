<?php

declare(strict_types=1);

namespace Larena\Storage\Admin\Http\Controllers;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Container\Container;
use Larena\Storage\Admin\Http\Exceptions\StorageSignedOut;
use Larena\Storage\Admin\StorageSchemaDataviewPort;
use Larena\Storage\Admin\StorageSchemaScreens;
use Larena\Storage\Admin\StorageWorkbenchDataviewPort;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

final readonly class StorageWorkbenchDataviewPortController
{
    /** The data view port intents this list answers; column settings and saved views included. */
    private const INTENTS = [
        'query.change', 'bulk.apply_selected', 'bulk.apply_under_filter', 'record.open', 'record.mutate', 'view.create_record',
        'settings.save_personal', 'settings.save_shared', 'view.open', 'view.save', 'view.delete', 'view.save_shared',
        'preferences.save', 'filter.save', 'filter.update', 'filter.rename', 'filter.default', 'filter.share', 'filter.delete',
    ];

    public function __construct(private StorageWorkbenchDataviewPort $port, private Config $config,
        private ?Container $app = null) {}

    public function __invoke(Request $request): JsonResponse
    {
        $attribute = (string) $this->config->get('larena-auth.admin_entry.access_actor_attribute', 'larena_access_actor');
        $actor = $request->attributes->get($attribute);
        if (!is_string($actor) || trim($actor) === '' || strlen($actor) > 191) {
            throw new StorageSignedOut();
        }
        $scope = $request->input('scope_ref');
        $structureId = $request->input('structure_id');
        $intent = $request->input('intent');
        $payload = $request->input('payload');
        if (!$request->isJson() || strlen($request->getContent()) > 1_048_576
            || !is_string($scope) || preg_match('/^scope:[a-z][a-z0-9_.:-]{0,184}$/D', $scope) !== 1
            || !is_string($structureId) || (preg_match('/^workbench\.[a-z][a-z0-9_.:-]{0,109}$/D', $structureId) !== 1
                && preg_match(StorageSchemaScreens::SCHEMA_ID, $structureId) !== 1)
            || !is_string($intent) || !in_array($intent, self::INTENTS, true)
            || !is_array($payload) || ($payload !== [] && array_is_list($payload))) {
            return $this->response(['answer' => 'refused', 'reason' => 'port_request_invalid'], 422);
        }
        // With the Storage section off only the schemas packages declare are listed here (T-040).
        if (!(bool) $this->config->get('larena-admin.storage_section.enabled', false) && !$this->declaredSchema($structureId)) {
            return $this->response(['answer' => 'unavailable', 'reason' => 'storage_section_disabled'], 503);
        }
        try {
            // A schema a package declares has the same list over its own records (StorageSchemaScreens).
            $answer = str_starts_with($structureId, 'workbench.')
                ? $this->port->raise($actor, $scope, $structureId, $intent, $payload)
                : $this->schemaPort()?->raise($actor, $scope, $structureId, $intent, $payload)
                    ?? ['answer' => 'unavailable', 'reason' => 'collection_unavailable'];
            if (!in_array($answer['answer'] ?? null, ['applied', 'conflict', 'refused', 'unavailable'], true)) {
                throw new \UnexpectedValueException('storage_workbench_port_answer_invalid');
            }
        } catch (Throwable) {
            $answer = ['answer' => 'unavailable', 'reason' => 'port_failed'];
        }
        $status = match ($answer['answer']) {
            'applied' => 200, 'conflict' => 409, 'refused' => 422, default => 503,
        };
        return $this->response($answer, $status);
    }

    /** The declared schemas' list, built only for one of them; null where none is declared. */
    private function schemaPort(): ?StorageSchemaDataviewPort
    {
        $app = $this->app ?? Container::getInstance();

        return $app->bound(StorageSchemaScreens::class) ? $app->make(StorageSchemaDataviewPort::class) : null;
    }

    /** A schema a package declares (StorageSchemaScreens), never a workbench storage. */
    private function declaredSchema(string $structureId): bool
    {
        $app = $this->app ?? Container::getInstance();

        return !str_starts_with($structureId, 'workbench.') && $app->bound(StorageSchemaScreens::class)
            && $app->make(StorageSchemaScreens::class)->declared($structureId);
    }

    /** @param array<string,mixed> $answer */
    private function response(array $answer, int $status): JsonResponse
    {
        return new JsonResponse($answer, $status,
            ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
