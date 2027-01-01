<?php

declare(strict_types=1);

use Larena\Access\Contracts\ActorOperationAuthorizer;
use Larena\Access\Exceptions\AccessMutationRejected;
use Larena\Storage\Admin\StorageExportReach;

require __DIR__.'/../../vendor/autoload.php';

// A background export's file is given out while everything it was made from is open to the person.
$of = static fn (?array $spaces, array $columns = ['title', 'phone'], string $scope = 'scope:own'): array => ['scope_ref' => $scope, 'spaces' => $spaces, 'columns' => $columns];
$cases = [
    // kept, now, given out, the very same selection
    'nothing changed' => [$of(null), $of(null), true, true],
    'the same spaces' => [$of(['space:a', 'space:b']), $of(['space:a', 'space:b']), true, true],
    'a space taken away' => [$of(['space:a', 'space:b']), $of(['space:a']), false, false],
    'a space added' => [$of(['space:a']), $of(['space:a', 'space:b']), true, false],
    'limited to a space since' => [$of(null), $of(['space:a']), false, false],
    'nothing open any more' => [$of(['space:a']), $of([]), false, false],
    'limited, with nothing open, since' => [$of(null), $of([]), false, false],
    'no longer limited' => [$of(['space:a']), $of(null), true, false],
    'nothing was open' => [$of([]), $of(null), true, false],
    'another scope' => [$of(null), $of(null, scope: 'scope:other'), false, false],
    'a field hidden since' => [$of(null), $of(null, ['title']), false, false],
    'a field added since' => [$of(null), $of(null, ['title', 'phone', 'city']), true, true],
    'nothing kept' => [null, $of(null), false, false],
    'kept without its spaces' => [['scope_ref' => 'scope:own', 'columns' => []], $of(null), false, false],
    'kept as something else' => [['scope_ref' => 'scope:own', 'columns' => [], 'spaces' => 'space:a'], $of(['space:a']), false, false],
];
foreach ($cases as $case => [$kept, $now, $covers, $same]) {
    assert(StorageExportReach::covers($kept, $now) === $covers, 'given out: '.$case);
    assert(StorageExportReach::same($kept, $now) === $same, 'the same: '.$case);
}
// The right to the list is asked for first: without it nobody is «not limited».
$right = new class () implements ActorOperationAuthorizer {
    public bool $held = true;

    public function assertAllowed(string $actor, string $operation): void
    {
        if ($operation !== 'storage.workbench.record.list' || !$this->held) {
            throw new AccessMutationRejected('access_actor_forbidden');
        }
    }
};
$reach = new StorageExportReach($right);
assert($reach->of('user:admin_identity:1', 'scope:own', ['title']) === $of(null, ['title']));
$right->held = false;
$refused = null;
try {
    $reach->of('user:admin_identity:1', 'scope:own', ['title']);
} catch (AccessMutationRejected $rejected) {
    $refused = $rejected->reasonCode;
}
assert($refused === 'access_actor_forbidden');

echo "StorageExportReachTest passed.\n";
