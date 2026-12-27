<?php

declare(strict_types=1);

namespace Larena\Storage\SiteRedirect;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Larena\Storage\Contracts\StorageSecurityEvent;
use Larena\Storage\Contracts\StorageSecurityEventSink;
use Larena\Storage\Contracts\StorageSecurityEventsTogether;
use Larena\Storage\Contracts\StructureRoleRecordValidator;
use Larena\Storage\Contracts\StructureRoleRecordWrite;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\PackageSchemas\ShortTokenSchemas;
use Larena\Storage\Runtime\DatabasePublicationLifecycle;
use Larena\Storage\Runtime\DatabaseStorageWorkbench;
use Larena\Storage\Runtime\StarterStructureRoles;
use Larena\Storage\Sites\SchemaSites;

/**
 * The redirects one move of a page changes on one site for one person ({@see SiteRedirects::follow()}): each right is
 * asked once ({@see RightsAskedOnce}), those of a step before its first write, and the rules that led to the old
 * address are rewritten together. Made for the move and dropped with it.
 *
 * What depends on a rule itself is asked of every rule as before: that it is the site's, open to the person, unchanged
 * since it was read, and no cycle. Whatever asks more than that is left to the change of one rule at a time.
 */
final readonly class SiteRedirectPack
{
    public DatabaseStorageWorkbench $workbench;

    public DatabasePublicationLifecycle $publication;

    public SiteRedirectValidator $validator;

    /** @param Closure(): SiteRedirectCache $cache the request's map cache */
    public function __construct(
        ConnectionInterface $database,
        private SiteRedirectRules $rules,
        DatabaseStorageWorkbench $workbench,
        DatabasePublicationLifecycle $publication,
        ShortTokenSchemas $schemas,
        SchemaSites $sites,
        private StorageSecurityEventSink $events,
        Closure $cache,
        private string $actor,
    ) {
        $rights = new RightsAskedOnce($actor);
        $sites = $sites->askedOnce($rights);
        $this->publication = $publication->withSites($sites);
        $validator = $this->validator = new SiteRedirectValidator($database, $rules, $this->publication, $cache, $this);
        $this->workbench = $workbench->askedOnce($rights, $schemas->withSites($sites), static fn (): array => array_map(
            static fn (StructureRoleRecordValidator $asked): StructureRoleRecordValidator => $asked->roleRef() === $validator->roleRef() ? $validator : $asked,
            $workbench->recordValidators(),
        ));
    }

    /**
     * @param array{scope_ref: string, structure_id: string, schema_id: string} $storage
     * @param 'read'|'create'|'update'|'archive' ...$operations
     */
    public function ask(array $storage, string ...$operations): void
    {
        foreach ($operations as $operation) {
            $this->workbench->assertMayWork($storage['scope_ref'], $storage['schema_id'], $this->actor, $operation);
        }
    }

    public function askPublication(string $schemaId, string $siteRef): void
    {
        $this->publication->assertMayWork($this->actor, $schemaId, $siteRef);
    }

    /**
     * Sends each rule of $led to its new target and publishes it where it was, in the transaction of the rule that
     * changed: the same rows, revisions and events in the same order as one after another. False, with nothing
     * written, when that is not certain; the caller then rewrites them one by one.
     *
     * @param list<array{0: SiteRedirectRule, 1: string}> $led {@see SiteRedirectValidator::led()}
     * @param list<SiteRedirectRule> $current the site's current rules
     * @param array<string, array{scope_ref: string, structure_id: string, schema_id: string}> $storages by schema
     */
    public function rewrite(string $siteRef, array $led, array $current, array $storages, ?string $correlationId): bool
    {
        $records = [];
        foreach ($led as [$rule]) {
            $records[$rule->schemaId][] = $rule->recordId;
        }
        $locked = [];
        $published = [];
        foreach ($records as $schemaId => $recordIds) {
            $storage = $storages[$schemaId];
            $together = $this->workbench->lockTogether($storage['scope_ref'], $storage['structure_id'], $recordIds, StarterStructureRoles::SITE_REDIRECT_REF, $siteRef, $this->actor);
            $places = $together === null ? null : $this->publication->publishedTogether($schemaId, $recordIds, $siteRef);
            if ($together === null || $places === null) {
                return false;
            }
            $locked[$schemaId] = $together;
            $published[$schemaId] = $places;
        }

        $live = [];
        foreach ($current as $rule) {
            $live[$rule->schemaId . '|' . $rule->recordId] = $rule;
        }
        $values = [];
        foreach ($led as [$rule, $target]) {
            $storage = $storages[$rule->schemaId];
            $kept = array_filter($locked[$rule->schemaId]->records[$rule->recordId]->values, static fn (string|int $key): bool => !str_starts_with((string) $key, 'larena_'), ARRAY_FILTER_USE_KEY);
            $write = new StructureRoleRecordWrite(StarterStructureRoles::SITE_REDIRECT_REF, $siteRef, $storage['scope_ref'], $storage['structure_id'],
                $rule->schemaId, $rule->recordId, ['to_address' => $target] + $kept, $this->actor, $correlationId);
            try {
                $this->workbench->assertValues($write->values);
                $next = SiteRedirectValidator::validated($write, static fn (): array => array_values($live));
                $this->workbench->assertValues($next);
                $now = SiteRedirectRule::fromValues($rule->schemaId, $rule->recordId, $next);
                if ($now === null) {
                    return false;
                }
                $live[$rule->schemaId . '|' . $rule->recordId] = $now;
                // A rule that led to this one is a change of its own, made between the two.
                if (SiteRedirectValidator::led($now, array_values($live)) !== []) {
                    return false;
                }
            } catch (StorageRejected) {
                return false;
            }
            $values[$rule->schemaId][$rule->recordId] = $next;
        }

        $events = [];
        $changes = [];
        foreach ($records as $schemaId => $recordIds) {
            $written = $this->workbench->updateTogether($locked[$schemaId], $values[$schemaId], $this->actor, $correlationId);
            $out = $this->publication->publishTogether($schemaId, $siteRef, $published[$schemaId], $written['revisions'], $this->actor, $correlationId);
            foreach ($recordIds as $recordId) {
                array_push($events, $written['events'][$recordId], ...($out['events'][$recordId] ?? []));
            }
            $changes[$schemaId] = $out['changes'];
        }
        $this->send($events);
        foreach ($changes as $schemaId => $told) {
            $this->publication->tellTogether($schemaId, $told);
        }

        return true;
    }

    /** @param list<StorageSecurityEvent> $events */
    private function send(array $events): void
    {
        if ($this->events instanceof StorageSecurityEventsTogether) {
            $this->events->emitAll($events);

            return;
        }
        foreach ($events as $event) {
            $this->events->emit($event);
        }
    }
}
