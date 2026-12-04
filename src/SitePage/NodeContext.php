<?php

declare(strict_types=1);

namespace Larena\Storage\SitePage;

/**
 * What a dynamic node's address said (the site model's prototype, contract between storage and layout): the node's page,
 * the state the tail is in (`root` with no tail, else the name of the last parameter that came) and each parameter that
 * came, with the record it names. The page's assembly gets it beside its current record; a block reads a parameter's
 * record by `{"$node": "<name>"}`.
 */
final readonly class NodeContext
{
    /**
     * @param array<string, array{structure_id: string, record_id: string, slug: string}> $params in the template's order
     */
    public function __construct(
        public string $nodeRecordId,
        public string $state,
        public array $params = [],
    ) {
    }

    /** The record of the last parameter that came: the page's current record; null in the root state. */
    public function current(): ?string
    {
        if ($this->params === []) {
            return null;
        }
        $last = $this->params[array_key_last($this->params)];

        return $last['record_id'];
    }

    /** A parameter's record, or null when it did not come. */
    public function recordOf(string $name): ?string
    {
        return $this->params[$name]['record_id'] ?? null;
    }

    /** @return array{node_record_id: string, state: string, params: array<string, array{structure_id: string, record_id: string, slug: string}>} */
    public function toArray(): array
    {
        return ['node_record_id' => $this->nodeRecordId, 'state' => $this->state, 'params' => $this->params];
    }
}
