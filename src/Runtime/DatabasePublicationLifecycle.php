<?php

declare(strict_types=1);

namespace Larena\Storage\Runtime;

use Illuminate\Database\Connection;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Storage\Audit\PublicationAuditEventCatalog;
use Larena\Storage\Contracts\LocaleFallbackChain;
use Larena\Storage\Contracts\PublicationGuard;
use Larena\Storage\Contracts\PublicationGuardTogether;
use Larena\Storage\Contracts\PublicationIndex;
use Larena\Storage\Contracts\PublicationIndexTogether;
use Larena\Storage\Contracts\PublicationObserver;
use Larena\Storage\Contracts\PublicationObserverTogether;
use Larena\Storage\Contracts\PublicationLifecycle;
use Larena\Storage\Contracts\PublicationState;
use Larena\Storage\Contracts\PublicationTransition;
use Larena\Storage\Contracts\StorageSecurityEvent;
use Larena\Storage\Contracts\StorageSecurityEventSink;
use Larena\Storage\Enums\PublicationStateValue as State;
use Larena\Storage\Enums\PublicationTransitionValue as Transition;
use Larena\Storage\Exceptions\PublicationRejected;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\PackageSchemas\PackageSchemaRights;
use Larena\Storage\Sites\SchemaSites;
use Larena\Storage\View\Site\PublishedSiteViewIndex;
use Larena\Storage\View\Site\PublishedSiteViewRegistry;

/**
 * Publication per record, scope and locale.
 *
 * Three rules shape this class.
 *
 * A transition is legal only from the states the matrix lists, and an illegal one
 * writes nothing. The matrix is data rather than a chain of conditions so that the
 * legal moves can be read in one place.
 *
 * Every transition writes the state row and appends exactly one log row inside the
 * same transaction. A state change that is not in the log would be a change nobody
 * can account for.
 *
 * Publishing never touches a revision, its values or its localized values. It changes
 * only which revision is the head — which is what makes an immutable revision worth
 * having.
 *
 * Every transition is audited from here, inside the same transaction, whatever the
 * caller: an operation, the sweep or a direct call. A transition whose audit event
 * cannot be written does not happen. A caller without a correlation id gets a fresh
 * one, shared by every transition of one sweep.
 *
 * The derived indexes (the published-key table, the site витрина) move with the head
 * in the same transaction, after the log row (an entry's projection version counts
 * it). An index the lifecycle was built without cannot follow the change, so its
 * sets or slots of the storage and scope stop answering until they are rebuilt.
 *
 * A schedule on a published record keeps it published: the head goes on serving the
 * site and the state row carries the pending revision (`scheduled_revision`,
 * `scheduled_at`) until the sweep promotes it with a `sweep_publish` transition, which
 * the derived indexes and observers see like any publish. Scheduling again replaces the
 * pending schedule; a publish, an unpublish or an archive clears it. A schedule on a
 * record that is not published makes it `scheduled`, which is not live.
 */
final class DatabasePublicationLifecycle implements PublicationLifecycle
{
    public const STATES_TABLE = 'larena_storage_publication_states';

    public const LOG_TABLE = 'larena_storage_publication_log';

    public const SWEEP_LIMIT = 200;

    /**
     * Which states each transition may start from. Anything else is refused.
     *
     * @var array<string, list<State>>
     */
    private const ALLOWED_FROM = [
        Transition::Publish->value => [State::Draft, State::Scheduled, State::Published, State::Archived],
        Transition::Unpublish->value => [State::Published, State::Scheduled],
        Transition::Schedule->value => [State::Draft, State::Scheduled, State::Published],
        Transition::Archive->value => [State::Draft, State::Scheduled, State::Published, State::Archived],
        // From published only with a pending schedule: the revision waiting behind the live head.
        Transition::SweepPublish->value => [State::Scheduled, State::Published],
    ];

    /** Rows of one statement of publishTogether(). */
    private const TOGETHER = 200;

    private ?PublishedKeyTable $keyTable = null;
    private ?PublishedSiteViewRegistry $siteViews = null;
    private bool $scheduledRevisionColumn = false;

    /**
     * @param callable(string $schemaId, string $recordId, int $revision): bool|null $revisionExists
     *        an optional check that a revision really belongs to the record; absent in
     *        a package test, bound in the composed application
     * @param PublicationIndex|null $index a derived index written in the transition's own
     *        transaction, such as the published-key table or a PublicationIndexChain of it and
     *        the site витрина; it may refuse the transition
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly mixed $revisionExists = null,
        private readonly ?PublicationObserver $observer = null,
        private readonly ?StorageSecurityEventSink $securityEvents = null,
        private readonly ?PublicationGuard $guard = null,
        private readonly ?PublicationIndex $index = null,
        // Whether the record takes a write (RecordWriteRules: an archived space): asked before every transition, the
        // sweep's too, whose schedule then stays scheduled until the space is restored.
        private readonly RecordWriteRules $rules = new RecordWriteRules(),
        // Whose storage and whose site: asked of whoever publishes, whatever path called it. The sweep carries out what was
        // scheduled and is not asked again.
        private readonly SchemaSites $sites = new SchemaSites(),
    ) {
    }

    /** The same lifecycle, with the sites asked by $sites. */
    public function withSites(SchemaSites $sites): self
    {
        return new self($this->connection, $this->revisionExists, $this->observer, $this->securityEvents, $this->guard, $this->index, $this->rules, $sites);
    }

    /** The question every publication asks of its person, asked beforehand. */
    public function assertMayWork(string $actorId, string $schemaId, string $scopeRef): void
    {
        $this->assertWorksIn($actorId, $schemaId, $scopeRef);
    }

    /**
     * Where records of a storage are published in a scope now, for {@see self::publishTogether()}: the states by
     * record, each in the order of its languages. Null when a publication of its own asks what this one does not: a
     * check that looks at the storage, a schedule waiting, an archived space, an index or observer that takes one at a time.
     *
     * @param list<string> $recordIds
     * @return array<string, list<PublicationState>>|null
     */
    public function publishedTogether(string $schemaId, array $recordIds, string $scopeRef): ?array
    {
        $this->assertSchema();
        if (($this->guard !== null && (!$this->guard instanceof PublicationGuardTogether || $this->guard->guards($schemaId, $scopeRef)))
            || !$this->index instanceof PublicationIndexTogether
            || PublicationIndexChain::member($this->index, PublishedKeyIndex::class) === null
            || PublicationIndexChain::member($this->index, PublishedSiteViewIndex::class) === null
            || $this->rules->whyNotWritable($schemaId, ...$recordIds) !== null) {
            return null;
        }
        $published = array_fill_keys($recordIds, []);
        foreach ($this->connection->table(self::STATES_TABLE)
            ->where('schema_id', $schemaId)
            ->whereIn('record_id', $recordIds)
            ->where('scope_ref', $scopeRef)
            ->where('state', State::Published->value)
            ->orderBy('record_id')
            ->orderBy('locale')
            ->lockForUpdate()
            ->get() as $row) {
            $row = (array) $row;
            if ($row['scheduled_at'] !== null) {
                return null;
            }
            $published[(string) $row['record_id']][] = $this->hydrate($row);
        }

        return $published;
    }

    /**
     * publish() of records of one storage in one scope, each where it is published already ({@see self::publishedTogether()})
     * and at the revision its caller has just written, in the caller's transaction and in a number of queries that does
     * not grow with them. The events are returned for the caller to send in the order of its own change; the observers
     * hear of the publications when the caller says so ({@see self::tellTogether()}).
     *
     * @param array<string, list<PublicationState>> $published
     * @param array<string, int> $revisions by record
     * @return array{events: array<string, list<StorageSecurityEvent>>, changes: list<array{state: PublicationState, transition: int}>}
     */
    public function publishTogether(string $schemaId, string $scopeRef, array $published, array $revisions, string $actorId, ?string $correlationId): array
    {
        $this->assertWorksIn($actorId, $schemaId, $scopeRef);
        $now = $this->now();
        $states = [];
        $logs = [];
        $next = [];
        foreach ($published as $recordId => $places) {
            foreach ($places as $from) {
                $to = $this->applyTransition(Transition::Publish, $from, $revisions[$recordId], null, $now, $from->publicationId, $schemaId, $recordId, $scopeRef, $from->locale);
                $correlation = $correlationId ?? self::newCorrelationId();
                $next[] = [$from, $to, $correlation];
                $states[] = ['publication_id' => $to->publicationId, 'created_at' => $now] + $this->stateRow($to, $actorId, $correlation, $now);
                $logs[] = $this->logRow(Transition::Publish, $from->state, $to, $revisions[$recordId], null, $actorId, $correlation, $now);
            }
        }
        if ($next === []) {
            return ['events' => [], 'changes' => []];
        }
        foreach (array_chunk($states, self::TOGETHER) as $chunk) {
            // The rows are there, held since publishedTogether() read them, so none is made here: the date each was made on stays.
            $this->connection->table(self::STATES_TABLE)->upsert($chunk, ['publication_id'], array_values(array_diff(array_keys($chunk[0]), ['publication_id', 'created_at'])));
        }
        foreach (array_chunk($logs, self::TOGETHER) as $chunk) {
            $this->connection->table(self::LOG_TABLE)->insert($chunk);
        }
        $logged = [];
        foreach (array_chunk(array_column($states, 'publication_id'), self::TOGETHER) as $chunk) {
            $logged += $this->connection->table(self::LOG_TABLE)->whereIn('publication_id', $chunk)
                ->groupBy('publication_id')->selectRaw('publication_id, max(id) as last_id')->pluck('last_id', 'publication_id')->all();
        }
        if ($this->index instanceof PublicationIndexTogether) {
            $this->index->publicationsWritten(array_column($next, 1));
        }
        $events = [];
        $changes = [];
        foreach ($next as [$from, $to, $correlation]) {
            $logId = (int) $logged[$to->publicationId];
            $events[$to->recordId][] = $this->event(Transition::Publish, $from->state, $to, $to->publishedRevision, null, $actorId, $correlation, $logId);
            $changes[] = ['state' => $to, 'transition' => $logId];
        }

        return ['events' => $events, 'changes' => $changes];
    }

    /** @param list<array{state: PublicationState, transition: int}> $changes of one storage and scope */
    public function tellTogether(string $schemaId, array $changes): void
    {
        if ($this->observer === null || $changes === []) {
            return;
        }
        try {
            $versions = ProjectionVersion::together($this->connection, $schemaId, $changes);
            $heard = array_map(static fn (array $change, int $version): array => [$change['state'], $version], $changes, $versions);
            if ($this->observer instanceof PublicationObserverTogether) {
                $this->observer->publicationsChanged($heard);

                return;
            }
        } catch (\Throwable $failure) {
            StorageTransaction::assertStands($this->connection, $failure);

            return;
        }
        foreach ($heard as [$state, $version]) {
            try {
                $this->observer->publicationChanged($state, $version);
            } catch (\Throwable $failure) {
                StorageTransaction::assertStands($this->connection, $failure);
            }
        }
    }

    /** The actor works with the schema's records and in the site they are published in. */
    private function assertWorksIn(string $actorId, string $schemaId, string $scopeRef): void
    {
        try {
            $this->sites->assertSchema($actorId, $schemaId, PackageSchemaRights::CHANGE);
            $this->sites->assertScope($actorId, $scopeRef);
        } catch (StorageRejected|AccessMutationRejected $refused) {
            throw new PublicationRejected($refused->reasonCode, 'The storage or the site of the publication is not there.');
        }
    }

    /** @phpstan-impure */
    public function publish(
        string $schemaId,
        string $recordId,
        string $scopeRef,
        string $locale,
        int $revision,
        string $actorId,
        ?string $correlationId = null,
    ): PublicationState {
        $this->assertWorksIn($actorId, $schemaId, $scopeRef);

        return $this->transition(
            Transition::Publish,
            $schemaId,
            $recordId,
            $scopeRef,
            $locale,
            $revision,
            null,
            $actorId,
            $correlationId,
        );
    }

    /** @phpstan-impure */
    public function unpublish(
        string $schemaId,
        string $recordId,
        string $scopeRef,
        string $locale,
        string $actorId,
        ?string $correlationId = null,
    ): PublicationState {
        $this->assertWorksIn($actorId, $schemaId, $scopeRef);

        return $this->transition(
            Transition::Unpublish,
            $schemaId,
            $recordId,
            $scopeRef,
            $locale,
            null,
            null,
            $actorId,
            $correlationId,
        );
    }

    /** @phpstan-impure */
    public function schedule(
        string $schemaId,
        string $recordId,
        string $scopeRef,
        string $locale,
        int $revision,
        string $scheduledAt,
        string $actorId,
        ?string $correlationId = null,
    ): PublicationState {
        $this->assertWorksIn($actorId, $schemaId, $scopeRef);

        return $this->transition(
            Transition::Schedule,
            $schemaId,
            $recordId,
            $scopeRef,
            $locale,
            $revision,
            $scheduledAt,
            $actorId,
            $correlationId,
        );
    }

    /** @phpstan-impure */
    public function archive(
        string $schemaId,
        string $recordId,
        string $scopeRef,
        string $locale,
        string $actorId,
        ?string $correlationId = null,
    ): PublicationState {
        $this->assertWorksIn($actorId, $schemaId, $scopeRef);

        return $this->transition(
            Transition::Archive,
            $schemaId,
            $recordId,
            $scopeRef,
            $locale,
            null,
            null,
            $actorId,
            $correlationId,
        );
    }

    /**
     * @return array<string, mixed>
     * @phpstan-impure
     */
    public function sweep(string $actorId, ?string $now = null, int $limit = self::SWEEP_LIMIT, ?string $correlationId = null): array
    {
        $this->assertSchema();

        if ($limit < 1) {
            throw new PublicationRejected('invalid_limit', 'A sweep limit must be a positive integer.');
        }

        $moment = $now ?? $this->now();
        $published = [];
        $refusedSchedules = [];
        $correlationId ??= self::newCorrelationId();

        foreach ($this->dueSchedules($moment, $limit) as $state) {
            // The scheduled revision is the one the schedule recorded: on the state row
            // beside the head (never as the head), or in the log for a schedule written
            // before the row kept it.
            $scheduledRevision = $state->scheduledRevision;
            if ($scheduledRevision === null) {
                continue;
            }

            try {
                $this->transition(
                    Transition::SweepPublish,
                    $state->schemaId,
                    $state->recordId,
                    $state->scopeRef,
                    $state->locale,
                    $scheduledRevision,
                    null,
                    $actorId,
                    $correlationId,
                );
            } catch (PublicationRejected $refused) {
                // A schedule the guard refuses stays scheduled and does not stop the
                // rest of the sweep; the editor sees why in the result.
                $refusedSchedules[] = [
                    'publication_id' => $state->publicationId,
                    'revision' => $scheduledRevision,
                    'reason_code' => $refused->reasonCode,
                ];

                continue;
            }

            $published[] = [
                'publication_id' => $state->publicationId,
                'revision' => $scheduledRevision,
            ];
        }

        return [
            'swept_at' => $moment,
            'published' => $published,
            'published_count' => count($published),
            'refused' => $refusedSchedules,
            'limit' => min($limit, self::SWEEP_LIMIT),
        ];
    }

    /**
     * @return list<PublicationState>
     * @phpstan-impure
     */
    public function dueSchedules(?string $now = null, int $limit = self::SWEEP_LIMIT): array
    {
        $this->assertSchema();

        if ($limit < 1) {
            throw new PublicationRejected('invalid_limit', 'A due-schedule limit must be a positive integer.');
        }

        // A scheduled record, or a published one with a newer revision waiting: only a
        // pending schedule has `scheduled_at`.
        $rows = $this->connection->table(self::STATES_TABLE)
            ->whereIn('state', [State::Scheduled->value, State::Published->value])
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', $now ?? $this->now())
            ->orderBy('scheduled_at')
            ->limit(min($limit, self::SWEEP_LIMIT))
            ->get();

        $states = [];
        foreach ($rows as $row) {
            $states[] = $this->hydrate((array) $row);
        }

        return $states;
    }

    /** @phpstan-impure */
    public function head(string $schemaId, string $recordId, string $scopeRef, string $locale): ?PublicationState
    {
        $this->assertSchema();

        $row = $this->connection->table(self::STATES_TABLE)
            ->where('publication_id', PublicationState::identity($schemaId, $recordId, $scopeRef, $locale))
            ->first();

        return $row === null ? null : $this->hydrate((array) $row);
    }

    /**
     * @return list<PublicationTransition>
     * @phpstan-impure
     */
    public function history(string $schemaId, string $recordId, string $scopeRef, string $locale, int $limit = 100): array
    {
        $this->assertSchema();

        if ($limit < 1) {
            throw new PublicationRejected('invalid_limit', 'A history limit must be a positive integer.');
        }

        $rows = $this->connection->table(self::LOG_TABLE)
            ->where('publication_id', PublicationState::identity($schemaId, $recordId, $scopeRef, $locale))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $transitions = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $transitions[] = new PublicationTransition(
                publicationId: (string) $row['publication_id'],
                transition: Transition::from((string) $row['transition']),
                fromState: State::from((string) $row['from_state']),
                toState: State::from((string) $row['to_state']),
                revision: $row['revision'] === null ? null : (int) $row['revision'],
                actorId: (string) $row['actor_id'],
                createdAt: (string) $row['created_at'],
                scheduledAt: $row['scheduled_at'] === null ? null : (string) $row['scheduled_at'],
                correlationId: $row['correlation_id'] === null ? null : (string) $row['correlation_id'],
            );
        }

        return $transitions;
    }

    /**
     * @return array<string, mixed>
     * @phpstan-impure
     */
    public function explain(string $schemaId, string $recordId, string $scopeRef, string $locale): array
    {
        $state = $this->head($schemaId, $recordId, $scopeRef, $locale);
        $transitions = $state === null ? [] : $this->history($schemaId, $recordId, $scopeRef, $locale);

        return [
            'publication_id' => PublicationState::identity($schemaId, $recordId, $scopeRef, $locale),
            'exists' => $state !== null,
            'state' => $state?->state->value,
            'published_revision' => $state?->publishedRevision,
            'previous_published_revision' => $state?->previousPublishedRevision,
            'scheduled_at' => $state?->scheduledAt,
            'scheduled_revision' => $state?->scheduledRevision,
            'has_pending_revision' => $state?->hasPendingRevision() ?? false,
            'transition_count' => count($transitions),
            'allowed_transitions' => $state === null
                ? [Transition::Publish->value, Transition::Schedule->value, Transition::Archive->value]
                : $this->allowedFrom($state),
            'audit_events' => PublicationAuditEventCatalog::all(),
        ];
    }

    /**
     * @return list<string>
     */
    private function allowedFrom(PublicationState $state): array
    {
        $allowed = [];
        foreach (self::ALLOWED_FROM as $transition => $states) {
            if ($transition === Transition::SweepPublish->value && $state->scheduledAt === null) {
                continue;
            }
            if (in_array($state->state, $states, true)) {
                $allowed[] = $transition;
            }
        }

        return $allowed;
    }

    /** @phpstan-impure */
    private function transition(
        Transition $transition,
        string $schemaId,
        string $recordId,
        string $scopeRef,
        string $locale,
        ?int $revision,
        ?string $scheduledAt,
        string $actorId,
        ?string $correlationId,
    ): PublicationState {
        $this->assertSchema();
        LocaleFallbackChain::assertLocale($locale);

        $publicationId = PublicationState::identity($schemaId, $recordId, $scopeRef, $locale);
        if (strlen($publicationId) > PublicationState::ID_MAX_LENGTH) {
            throw new PublicationRejected('publication_identity_too_long', 'Publication identity exceeds 190 characters.');
        }

        if ($revision !== null) {
            if ($revision < 1) {
                throw new PublicationRejected('invalid_revision', 'A revision must be a positive integer.');
            }

            // A head pointing at a revision that does not exist would be worse than no
            // head at all: a reader would ask for it and get nothing.
            if (is_callable($this->revisionExists)
                && ($this->revisionExists)($schemaId, $recordId, $revision) !== true) {
                throw new PublicationRejected(
                    'unknown_revision',
                    'Revision ' . $revision . ' does not exist for this record.',
                );
            }
        }

        $why = $this->rules->whyNotWritable($schemaId, $recordId);
        if ($why !== null) {
            throw new PublicationRejected($why, 'The record lies in an archived space: nothing is written to it until the space is restored.');
        }

        $existing = $this->head($schemaId, $recordId, $scopeRef, $locale);
        // A record nobody has published yet is a draft in every sense that matters.
        $from = $existing === null ? State::Draft : $existing->state;

        if (!in_array($from, self::ALLOWED_FROM[$transition->value], true)) {
            throw new PublicationRejected(
                'invalid_transition',
                $transition->value . ' is not allowed from ' . $from->value . '.',
            );
        }

        // The sweep promotes only the schedule that is still pending: one an editor
        // published, unpublished, archived or replaced since the due list was read is
        // not swept over the editor's change.
        if ($transition === Transition::SweepPublish
            && ($existing?->scheduledAt === null
                || ($existing->scheduledRevision !== null && $existing->scheduledRevision !== $revision))) {
            throw new PublicationRejected('schedule_not_pending', 'Nothing is scheduled for this revision any more.');
        }

        // A new head must pass the guard, such as key uniqueness, before anything
        // is written.
        if ($this->guard !== null && $revision !== null
            && in_array($transition, [Transition::Publish, Transition::SweepPublish], true)) {
            $this->guard->assertMayPublish($schemaId, $recordId, $scopeRef, $locale, $revision);
        }

        $result = null;
        $logId = 0;
        $correlationId ??= self::newCorrelationId();

        // A publication may need the storage's site table, which MySQL cannot create inside
        // a transaction: it is made first, when no transaction is open (best effort).
        $site = PublicationIndexChain::member($this->index, PublishedSiteViewIndex::class);
        if ($site !== null && in_array($transition, [Transition::Publish, Transition::SweepPublish], true)
            && $this->connection->transactionLevel() === 0) {
            $site->prepare($schemaId);
        }

        $this->connection->transaction(function () use (
            $transition,
            $schemaId,
            $recordId,
            $scopeRef,
            $locale,
            $revision,
            $scheduledAt,
            $actorId,
            $correlationId,
            $publicationId,
            $existing,
            $from,
            $site,
            &$result,
            &$logId
        ): void {
            $now = $this->now();

            $next = $this->applyTransition($transition, $existing, $revision, $scheduledAt, $now, $publicationId, $schemaId, $recordId, $scopeRef, $locale);
            $payload = $this->stateRow($next, $actorId, $correlationId, $now);

            if ($existing === null) {
                $this->connection->table(self::STATES_TABLE)->insert(
                    ['publication_id' => $publicationId, 'created_at' => $now] + $payload,
                );
            } else {
                $this->connection->table(self::STATES_TABLE)
                    ->where('publication_id', $publicationId)
                    ->update($payload);
            }

            // One log row per transition, in the same transaction as the state write:
            // a state change nobody can account for is not acceptable in a system whose
            // whole point is sanitized attribution.
            $logId = (int) $this->connection->table(self::LOG_TABLE)->insertGetId(
                $this->logRow($transition, $from, $next, $revision, $scheduledAt, $actorId, $correlationId, $now),
            );

            // The derived indexes move with the head, in this transaction, after the log row
            // (the projection version of an entry counts it): a key another publish took in
            // the meantime refuses the transition here. An index this lifecycle lacks cannot
            // follow the change, so it stops answering for this storage and scope until it
            // is rebuilt: key reads scan, site reads take the exact path.
            $this->index?->publicationWritten($next);
            if (PublicationIndexChain::member($this->index, PublishedKeyIndex::class) === null) {
                ($this->keyTable ??= new PublishedKeyTable($this->connection))->silenceScope($schemaId, $scopeRef);
            }
            if ($site === null) {
                ($this->siteViews ??= new PublishedSiteViewRegistry($this->connection, 0.0))->silenceScope($schemaId, $scopeRef);
            }

            $this->securityEvents?->emit($this->event($transition, $from, $next, $revision, $scheduledAt, $actorId, $correlationId, $logId));

            $result = $next;
        });

        $result ?? throw new PublicationRejected('transition_failed', 'The publication transition produced no state.');
        // The derived index learns of the change at once; it never blocks the change.
        if ($this->observer !== null && $logId > 0) {
            try {
                $this->observer->publicationChanged(
                    $result,
                    ProjectionVersion::of($this->connection, $schemaId, $recordId, $scopeRef, $locale),
                );
            } catch (\Throwable $failure) {
                StorageTransaction::assertStands($this->connection, $failure);
            }
        }

        return $result;
    }

    private static function auditEvent(Transition $transition): string
    {
        return match ($transition) {
            Transition::Publish => PublicationAuditEventCatalog::PUBLISHED,
            Transition::Unpublish => PublicationAuditEventCatalog::UNPUBLISHED,
            Transition::Schedule => PublicationAuditEventCatalog::SCHEDULED,
            Transition::Archive => PublicationAuditEventCatalog::ARCHIVED,
            Transition::SweepPublish => PublicationAuditEventCatalog::SWEPT,
        };
    }

    private static function newCorrelationId(): string
    {
        return 'storage-publication:' . bin2hex(random_bytes(16));
    }

    private function applyTransition(
        Transition $transition,
        ?PublicationState $existing,
        ?int $revision,
        ?string $scheduledAt,
        string $now,
        string $publicationId,
        string $schemaId,
        string $recordId,
        string $scopeRef,
        string $locale,
    ): PublicationState {
        $currentHead = $existing?->publishedRevision;
        $live = $existing !== null && $existing->isPublished();

        return match ($transition) {
            Transition::Publish, Transition::SweepPublish => new PublicationState(
                publicationId: $publicationId,
                schemaId: $schemaId,
                recordId: $recordId,
                scopeRef: $scopeRef,
                locale: $locale,
                state: State::Published,
                publishedRevision: $revision,
                // The head it replaced, kept so that a later unpublish can say what it
                // took down without reading the log.
                previousPublishedRevision: $currentHead,
                scheduledAt: null,
                publishedAt: $now,
                archivedAt: null,
            ),
            Transition::Unpublish => new PublicationState(
                publicationId: $publicationId,
                schemaId: $schemaId,
                recordId: $recordId,
                scopeRef: $scopeRef,
                locale: $locale,
                state: State::Draft,
                publishedRevision: null,
                previousPublishedRevision: $currentHead ?? $existing?->previousPublishedRevision,
                scheduledAt: null,
                publishedAt: $existing?->publishedAt,
                archivedAt: null,
            ),
            // Scheduling records an intention and leaves the head alone. A published
            // record stays published, its head live, with the newer revision pending; a
            // record that is not published is scheduled, which is not live. Scheduling
            // again replaces the pending schedule.
            Transition::Schedule => new PublicationState(
                publicationId: $publicationId,
                schemaId: $schemaId,
                recordId: $recordId,
                scopeRef: $scopeRef,
                locale: $locale,
                state: $live ? State::Published : State::Scheduled,
                publishedRevision: $currentHead,
                previousPublishedRevision: $existing?->previousPublishedRevision,
                scheduledAt: $scheduledAt,
                publishedAt: $existing?->publishedAt,
                archivedAt: null,
                scheduledRevision: $revision,
            ),
            Transition::Archive => new PublicationState(
                publicationId: $publicationId,
                schemaId: $schemaId,
                recordId: $recordId,
                scopeRef: $scopeRef,
                locale: $locale,
                state: State::Archived,
                publishedRevision: null,
                previousPublishedRevision: $currentHead ?? $existing?->previousPublishedRevision,
                scheduledAt: null,
                publishedAt: $existing?->publishedAt,
                archivedAt: $now,
            ),
        };
    }

    /** @phpstan-impure */
    private function scheduledRevision(string $publicationId): ?int
    {
        $row = $this->connection->table(self::LOG_TABLE)
            ->where('publication_id', $publicationId)
            ->where('transition', Transition::Schedule->value)
            ->orderByDesc('id')
            ->first();

        if ($row === null) {
            return null;
        }

        $revision = ((array) $row)['revision'] ?? null;

        return $revision === null ? null : (int) $revision;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): PublicationState
    {
        $scheduledRevision = ($row['scheduled_revision'] ?? null) === null ? null : (int) $row['scheduled_revision'];
        if ($scheduledRevision === null && $row['scheduled_at'] !== null) {
            // A schedule written before the state row kept its revision.
            $scheduledRevision = $this->scheduledRevision((string) $row['publication_id']);
        }

        return new PublicationState(
            publicationId: (string) $row['publication_id'],
            schemaId: (string) $row['schema_id'],
            recordId: (string) $row['record_id'],
            scopeRef: (string) $row['scope_ref'],
            locale: (string) $row['locale'],
            state: State::from((string) $row['state']),
            publishedRevision: $row['published_revision'] === null ? null : (int) $row['published_revision'],
            previousPublishedRevision: $row['previous_published_revision'] === null
                ? null
                : (int) $row['previous_published_revision'],
            scheduledAt: $row['scheduled_at'] === null ? null : (string) $row['scheduled_at'],
            publishedAt: $row['published_at'] === null ? null : (string) $row['published_at'],
            archivedAt: $row['archived_at'] === null ? null : (string) $row['archived_at'],
            scheduledRevision: $scheduledRevision,
        );
    }

    /** @return array<string, int|string|null> the state row but its identity and the date it was made on */
    private function stateRow(PublicationState $next, string $actorId, string $correlationId, string $now): array
    {
        $row = [
            'schema_id' => $next->schemaId,
            'record_id' => $next->recordId,
            'scope_ref' => $next->scopeRef,
            'locale' => $next->locale,
            'state' => $next->state->value,
            'published_revision' => $next->publishedRevision,
            'previous_published_revision' => $next->previousPublishedRevision,
            'scheduled_at' => $next->scheduledAt,
            'published_at' => $next->publishedAt,
            'archived_at' => $next->archivedAt,
            'updated_by' => $actorId,
            'correlation_id' => $correlationId,
            'updated_at' => $now,
        ];

        return $this->scheduledRevisionColumn ? $row + ['scheduled_revision' => $next->scheduledRevision] : $row;
    }

    /** @return array<string, int|string|null> a schedule on a published record stays published: the log says so */
    private function logRow(Transition $transition, State $from, PublicationState $next, ?int $revision, ?string $scheduledAt, string $actorId, string $correlationId, string $now): array
    {
        return [
            'publication_id' => $next->publicationId,
            'schema_id' => $next->schemaId,
            'record_id' => $next->recordId,
            'scope_ref' => $next->scopeRef,
            'locale' => $next->locale,
            'transition' => $transition->value,
            'from_state' => $from->value,
            'to_state' => $next->state->value,
            'revision' => $revision,
            'scheduled_at' => $scheduledAt,
            'actor_id' => $actorId,
            'correlation_id' => $correlationId,
            'created_at' => $now,
        ];
    }

    private function event(Transition $transition, State $from, PublicationState $next, ?int $revision, ?string $scheduledAt, string $actorId, string $correlationId, int $logId): StorageSecurityEvent
    {
        return new StorageSecurityEvent('publication', self::auditEvent($transition), $actorId, 'storage-record:' . $next->recordId, $correlationId, [
            'schema_id' => $next->schemaId,
            'record_id' => $next->recordId,
            'scope_ref' => $next->scopeRef,
            'locale' => $next->locale,
            'transition' => $transition->value,
            'from_state' => $from->value,
            'to_state' => $next->state->value,
            'revision' => $revision,
            'published_revision' => $next->publishedRevision,
            'previous_published_revision' => $next->previousPublishedRevision,
            'scheduled_at' => $scheduledAt,
            'scheduled_revision' => $next->scheduledRevision,
            'log_id' => $logId,
        ]);
    }

    /** @phpstan-impure */
    private function assertSchema(): void
    {
        if (!KnownTables::has($this->connection, self::STATES_TABLE) || !KnownTables::has($this->connection, self::LOG_TABLE)) {
            throw new PublicationRejected('schema_missing', 'The publication tables are not migrated.');
        }
        // Tables migrated before the pending revision had a column keep it in the log only;
        // once the column is there it stays.
        $this->scheduledRevisionColumn = $this->scheduledRevisionColumn
            || $this->connection->getSchemaBuilder()->hasColumn(self::STATES_TABLE, 'scheduled_revision');
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
