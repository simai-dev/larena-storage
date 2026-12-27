<?php

declare(strict_types=1);

namespace Larena\Storage\SiteRedirect;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Larena\Storage\Contracts\PublicationLifecycle;
use Larena\Storage\Contracts\StorageWorkbench;
use Larena\Storage\Contracts\StorageWorkbenchRecord;
use Larena\Storage\Exceptions\StorageRejected;
use Larena\Storage\Runtime\StorageTransaction;

/**
 * The redirects other steps write for a site (a page's address changed, the languages' scheme switched): ensure()
 * keeps one automatic rule per path and match, written through the workbench like a person's (so it is checked,
 * collapses chains and drops the site's map) and published at once, since an automatic rule needs no review.
 *
 * A rule goes into the site's «Переадресации» storage (SiteRedirectsStorage), the oldest when an import added more.
 */
final readonly class SiteRedirects
{
    public const CREATED = 'created';

    public const UPDATED = 'updated';

    public const PUBLISHED = 'published';

    public const UNCHANGED = 'unchanged';

    /**
     * @param Closure(string): string $defaultLocale the language a new rule of a site is published in
     * @param (Closure(string): ?SiteRedirectPack)|null $pack what one move of the person named changes these by; without
     *        it, or when it is null, every rule is changed on its own
     */
    public function __construct(
        private ConnectionInterface $database,
        private StorageWorkbench $workbench,
        private PublicationLifecycle $publication,
        private SiteRedirectRules $rules,
        private SiteRedirectValidator $validator,
        private Closure $defaultLocale,
        private ?Closure $pack = null,
    ) {
    }

    /**
     * Makes the site send $from to $to with $code, an automatic rule with $reason as its note, and publishes it.
     * An existing rule of the path and match (manual or automatic) is updated to it; one that already says so and is
     * published at its current revision is left as it is. Refused like a person's write of the rule, or with
     * `site_redirect_code_invalid`, `site_redirect_match_invalid` or `site_redirects_storage_missing`.
     *
     * @return array{state: string, schema_id: string, record_id: string, revision: int, from_address: string, to_address: string, locales: list<string>}
     */
    public function ensure(string $siteRef, string $from, string $to, int $code, string $match, string $reason, string $actor, ?string $correlationId = null): array
    {
        return $this->write($siteRef, $from, $to, $code, $match, $reason, $actor, $correlationId);
    }

    /**
     * A page went from $from to $to: release() of the address it took up, then, when it had one before, ensure() that
     * the old address leads to the new one. The site's rules are read once for both. They are two steps, each with every
     * right of its own asked once before its first write: a person who may take rules off the site and may not write new
     * ones still frees the address, since a rule left there would answer instead of the page.
     */
    public function follow(string $siteRef, ?string $from, string $to, string $match, string $reason, string $actor, ?string $correlationId = null): void
    {
        $storages = $this->storages($siteRef);
        $current = $this->rules->current($siteRef);
        $released = self::released($to, $storages, $current);
        $left = array_values(array_filter($current, static fn (SiteRedirectRule $rule): bool => !in_array($rule, $released, true)));
        $pack = $this->pack === null ? null : ($this->pack)($actor);
        $within = $pack === null ? $this : new self($this->database, $pack->workbench, $pack->publication, $this->rules, $pack->validator, $this->defaultLocale);

        if ($released !== []) {
            if ($pack !== null) {
                // In a transaction of its own, as every write asks: the journal keeps a refusal the way it does there.
                StorageTransaction::run($this->database, static fn () => $within->askRelease($pack, $siteRef, $released, $storages));
                $within->holdReleased($released);
            }
            $within->releaseAll($siteRef, $released, $storages, $actor, $correlationId);
        }
        if ($from === null) {
            return;
        }
        if ($pack !== null) {
            StorageTransaction::run($this->database, static fn () => $within->askWrite($pack, $siteRef, $from, $to, $match, $reason, $actor, $storages, $left));
        }
        $within->write($siteRef, $from, $to, 301, $match, $reason, $actor, $correlationId, $storages, $left);
    }

    /**
     * Every right the release of the rules will need, in its order: of each storage of rules, its own. The first that is
     * missing refuses the release with its own code, and no rule is written.
     *
     * @param list<SiteRedirectRule> $released
     * @param array<string, array{scope_ref: string, structure_id: string, schema_id: string}> $storages
     */
    private function askRelease(SiteRedirectPack $pack, string $siteRef, array $released, array $storages): void
    {
        foreach ($released as $rule) {
            if ($this->rules->anyPublished($rule->schemaId, [$rule->recordId], $siteRef)) {
                $pack->askPublication($rule->schemaId, $siteRef);
            }
            $pack->ask($storages[$rule->schemaId], 'read', 'archive');
        }
    }

    /**
     * Every right the rule from the old address and those that led to it will need, as askRelease() asks for the first
     * step. A refusal here leaves that step as it is.
     *
     * @param array<string, array{scope_ref: string, structure_id: string, schema_id: string}> $storages
     * @param list<SiteRedirectRule> $left the site's current rules but the released ones
     */
    private function askWrite(SiteRedirectPack $pack, string $siteRef, string $from, string $to, string $match, string $reason, string $actor, array $storages, array $left): void
    {
        if ($storages === []) {
            return;
        }
        $values = self::values($from, $to, 301, $match, $reason);
        $existing = self::existing($left, $values['from_address'], $match, $storages);
        $storage = $existing === null ? array_values($storages)[0] : $storages[$existing->schemaId];
        try {
            $target = SiteRedirectValidator::targetAmong($left, $values['to_address'], $existing?->schemaId, $existing?->recordId);
        } catch (StorageRejected) {
            // The rules come back on themselves: the write says so.
            $target = $values['to_address'];
        }
        if ($existing === null) {
            $pack->ask($storage, 'create');
        } else {
            $pack->ask($storage, 'read');
            // Only a rule that reads like the wanted one may need no change; its values say whether it does.
            $standing = $existing->to === $target && $existing->code === 301 && $existing->origin === SiteRedirectRule::ORIGIN_AUTO
                ? $this->standing($siteRef, $storage, $existing, ['to_address' => $target] + $values, $actor) : null;
            if ($standing !== null && $standing['same']) {
                if (!$standing['published']) {
                    $pack->askPublication($storage['schema_id'], $siteRef);
                }

                return;
            }
            $pack->ask($storage, 'update');
        }
        $rule = new SiteRedirectRule($storage['schema_id'], $existing === null ? '' : $existing->recordId, $values['from_address'], $target, 301, $match, SiteRedirectRule::ORIGIN_AUTO);
        try {
            $led = SiteRedirectValidator::led($rule, [$rule, ...array_filter($left, static fn (SiteRedirectRule $other): bool => $other !== $existing)]);
        } catch (StorageRejected) {
            $led = [];
        }
        $records = [];
        foreach ($led as [$other]) {
            $records[$other->schemaId][] = $other->recordId;
        }
        foreach ($records as $schemaId => $recordIds) {
            if (isset($storages[$schemaId])) {
                $pack->ask($storages[$schemaId], 'read', 'update');
                if ($this->rules->anyPublished($schemaId, $recordIds, $siteRef)) {
                    $pack->askPublication($schemaId, $siteRef);
                }
            }
        }
        $pack->askPublication($storage['schema_id'], $siteRef);
    }

    /**
     * @param array<string, array{scope_ref: string, structure_id: string, schema_id: string}>|null $storages the site's, when read already
     * @param list<SiteRedirectRule>|null $current the site's current rules, when read already
     * @return array{state: string, schema_id: string, record_id: string, revision: int, from_address: string, to_address: string, locales: list<string>}
     */
    private function write(string $siteRef, string $from, string $to, int $code, string $match, string $reason, string $actor, ?string $correlationId, ?array $storages = null, ?array $current = null): array
    {
        if (!in_array($code, [301, 302], true)) {
            throw new StorageRejected('site_redirect_code_invalid');
        }
        if (!in_array($match, SiteRedirectPath::MATCHES, true)) {
            throw new StorageRejected('site_redirect_match_invalid');
        }
        $values = self::values($from, $to, $code, $match, $reason);
        $storages ??= $this->storages($siteRef);
        if ($storages === []) {
            throw new StorageRejected('site_redirects_storage_missing');
        }
        $existing = self::existing($current ?? $this->rules->current($siteRef), $values['from_address'], $match, $storages);

        return $this->database->transaction(function () use ($siteRef, $storages, $existing, $values, $actor, $correlationId): array {
            if ($existing === null) {
                $storage = array_values($storages)[0];
                $record = $this->workbench->createRecord($storage['scope_ref'], $storage['structure_id'], $values, $actor, $correlationId);
                $state = self::CREATED;
                $locales = [];
            } else {
                $storage = $storages[$existing->schemaId];
                ['record' => $read, 'locales' => $locales, 'same' => $same, 'published' => $published] = $this->standing($siteRef, $storage, $existing,
                    ['to_address' => $this->validator->target($siteRef, $values['to_address'], $existing->schemaId, $existing->recordId)] + $values, $actor);
                if ($same && $published) {
                    return self::receipt(self::UNCHANGED, $storage['schema_id'], $read->recordId, $read->revision, $read->values, $locales);
                }
                if ($same) {
                    $record = $read;
                    $state = self::PUBLISHED;
                } else {
                    $record = $this->workbench->updateRecord($storage['scope_ref'], $storage['structure_id'], $existing->recordId, $read->revision, $values, $actor, $correlationId);
                    $state = self::UPDATED;
                }
            }
            $locales = $locales === [] ? [($this->defaultLocale)($siteRef)] : $locales;
            foreach ($locales as $locale) {
                $this->publication->publish($storage['schema_id'], $record->recordId, $siteRef, $locale, $record->revision, $actor, $correlationId);
            }

            return self::receipt($state, $storage['schema_id'], $record->recordId, $record->revision, $record->values, $locales);
        });
    }

    /**
     * How a rule stands to the values wanted of it: whether it has them, and whether it is published so.
     *
     * @param array{scope_ref: string, structure_id: string, schema_id: string} $storage
     * @param array<string, string> $wanted
     * @return array{record: StorageWorkbenchRecord, locales: list<string>, same: bool, published: bool}
     */
    private function standing(string $siteRef, array $storage, SiteRedirectRule $rule, array $wanted, string $actor): array
    {
        $record = $this->workbench->readRecord($storage['scope_ref'], $storage['structure_id'], $rule->recordId, $actor);
        $current = array_filter($record->values, static fn (string|int $key): bool => !str_starts_with((string) $key, 'larena_'), ARRAY_FILTER_USE_KEY);
        ksort($current);
        ksort($wanted);
        $locales = $this->rules->publishedLocales($rule->schemaId, $rule->recordId, $siteRef);
        $published = $current === $wanted && $locales !== [];
        foreach ($locales as $locale) {
            $published = $published && $this->publication->head($rule->schemaId, $rule->recordId, $siteRef, $locale)?->publishedRevision === $record->revision;
        }

        return ['record' => $record, 'locales' => $locales, 'same' => $current === $wanted, 'published' => $published];
    }

    /** @return array{from_address: string, to_address: string, status_code: string, match: string, origin: string, note?: string} */
    private static function values(string $from, string $to, int $code, string $match, string $reason): array
    {
        $note = trim($reason);

        return ['from_address' => SiteRedirectPath::from($from), 'to_address' => SiteRedirectPath::to($to, $match), 'status_code' => (string) $code, 'match' => $match,
            'origin' => SiteRedirectRule::ORIGIN_AUTO] + ($note === '' ? [] : ['note' => $note]);
    }

    /**
     * @param list<SiteRedirectRule> $current
     * @param array<string, array{scope_ref: string, structure_id: string, schema_id: string}> $storages
     */
    private static function existing(array $current, string $from, string $match, array $storages): ?SiteRedirectRule
    {
        foreach ($current as $rule) {
            if ($rule->from === $from && $rule->match === $match && isset($storages[$rule->schemaId])) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * Frees an address a page has taken up again (a rename back): the automatic rules from it are taken off the site and
     * sent to the archive, so the page answers and a rule back to it is no cycle. A person's own rule stays: it is theirs
     * to change. Returns how many rules went.
     */
    public function release(string $siteRef, string $from, string $actor, ?string $correlationId = null): int
    {
        $storages = $this->storages($siteRef);
        $released = self::released($from, $storages, $this->rules->current($siteRef));
        $this->releaseAll($siteRef, $released, $storages, $actor, $correlationId);

        return count($released);
    }

    /** @return array<string, array{scope_ref: string, structure_id: string, schema_id: string}> the site's storages of rules, by schema */
    private function storages(string $siteRef): array
    {
        return array_column($this->rules->storages($siteRef), null, 'schema_id');
    }

    /**
     * @param list<SiteRedirectRule> $released
     * @param array<string, array{scope_ref: string, structure_id: string, schema_id: string}> $storages
     */
    private function releaseAll(string $siteRef, array $released, array $storages, string $actor, ?string $correlationId): void
    {
        foreach ($released as $rule) {
            $storage = $storages[$rule->schemaId];
            $this->database->transaction(function () use ($rule, $storage, $siteRef, $actor, $correlationId): void {
                foreach ($this->rules->publishedLocales($rule->schemaId, $rule->recordId, $siteRef) as $locale) {
                    $this->publication->unpublish($rule->schemaId, $rule->recordId, $siteRef, $locale, $actor, $correlationId);
                }
                $read = $this->workbench->readRecord($storage['scope_ref'], $storage['structure_id'], $rule->recordId, $actor);
                $this->workbench->archiveRecord($storage['scope_ref'], $storage['structure_id'], $rule->recordId, $read->revision, $actor, $correlationId);
            });
        }
    }

    /**
     * The records of the rules that will go are locked before their publications are: every write takes a record first
     * and its publication after it, in the order of the ids. Only inside the caller's transaction, which keeps the lock.
     *
     * @param list<SiteRedirectRule> $released
     */
    private function holdReleased(array $released): void
    {
        if ($this->database->transactionLevel() === 0) {
            return;
        }
        $records = [];
        foreach ($released as $rule) {
            $records[$rule->schemaId][] = $rule->recordId;
        }
        foreach ($records as $schemaId => $recordIds) {
            $this->database->table('larena_storage_records')->where('schema_id', $schemaId)->whereIn('record_id', $recordIds)
                ->orderBy('record_id')->lockForUpdate()->get(['record_id']);
        }
    }

    /**
     * @param array<string, array{scope_ref: string, structure_id: string, schema_id: string}> $storages
     * @param list<SiteRedirectRule> $current
     * @return list<SiteRedirectRule> the automatic rules from an address
     */
    private static function released(string $from, array $storages, array $current): array
    {
        $from = SiteRedirectPath::from($from);

        return array_values(array_filter($current, static fn (SiteRedirectRule $rule): bool => $rule->from === $from
            && $rule->origin === SiteRedirectRule::ORIGIN_AUTO && isset($storages[$rule->schemaId])));
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $locales
     * @return array{state: string, schema_id: string, record_id: string, revision: int, from_address: string, to_address: string, locales: list<string>}
     */
    private static function receipt(string $state, string $schemaId, string $recordId, int $revision, array $values, array $locales): array
    {
        return [
            'state' => $state,
            'schema_id' => $schemaId,
            'record_id' => $recordId,
            'revision' => $revision,
            'from_address' => is_string($values['from_address'] ?? null) ? $values['from_address'] : '',
            'to_address' => is_string($values['to_address'] ?? null) ? $values['to_address'] : '',
            'locales' => $locales,
        ];
    }
}
