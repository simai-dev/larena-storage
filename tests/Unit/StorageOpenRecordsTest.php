<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Larena\Access\ValueObjects\AdminArea;
use Larena\Access\ValueObjects\AdminAreaRoot;
use Larena\Storage\Admin\StorageOpenRecords;

// Which records are open to a person: by the right to read them or to put them out.
[$read, $publish] = StorageOpenRecords::RIGHTS;
$person = 'user:person';
$whole = AdminArea::whole($person);
$none = AdminArea::nodes($person, []);
$in = static fn (string ...$scopes): AdminArea => AdminArea::nodes('user:person', array_map(
    static fn (string $scope): AdminAreaRoot => new AdminAreaRoot($scope, 'plane-' . $scope, 'node', '/node', 'author', 'node:node', '/node'), array_values($scopes)));
/** @var ArrayObject<int, string> $asked the rights asked, in their order */
$asked = new ArrayObject();
/** @param array<string, AdminArea> $areas */
$records = static fn (array $areas): StorageOpenRecords => new StorageOpenRecords(
    static function (string $actor, string $right) use ($areas, $asked): AdminArea {
        $asked->append($right);

        return $areas[$right];
    },
    static fn (): array => ['space:a', 'space:b'],
    static fn (): array => ['pages'],
);
$of = static fn (array $areas, string $actor = 'user:person'): ?array => $records($areas)->of($actor);
$nothing = ['schemas' => [], 'roots' => []];

assert($of([$read => $whole, $publish => $none]) === null);
assert($of([$read => $none, $publish => $whole]) === null);
assert($of([$read => $none, $publish => $none]) === $nothing);
// Either right is enough: the pages of both, each space once.
assert($of([$read => $in('space:a'), $publish => $none]) === ['schemas' => ['pages'], 'roots' => ['a']]);
assert($of([$read => $in('space:a'), $publish => $in('space:a', 'space:b')]) === ['schemas' => ['pages'], 'roots' => ['a', 'b']]);
// A space that is not live opens nothing by itself, nor does a place that is no space.
assert($of([$read => $in('space:archived'), $publish => $in('site:main')]) === $nothing);
// Larena's own actor is no person.
assert($of([], 'system:scheduler') === null);

// Those the person may put out: by that right alone, whatever they may read.
$out = static fn (array $areas, string $actor = 'user:person'): ?array => $records($areas)->publishable($actor);
assert($out([$read => $none, $publish => $whole]) === null && $out([], 'system:scheduler') === null);
assert($out([$read => $whole, $publish => $none]) === $nothing && $out([$read => $in('space:b'), $publish => $none]) === $nothing);
assert($out([$read => $whole, $publish => $in('space:a')]) === ['schemas' => ['pages'], 'roots' => ['a']]);
$both = $records([$read => $in('space:a', 'space:b'), $publish => $in('space:a')]);
$answers = [$both->of($person), $both->publishable($person), $both->of($person)];
assert(array_column($answers, 'roots') === [['a', 'b'], ['a'], ['a', 'b']], 'one answer does not stand in for the other');

// Asked once for a person, however many times the answer is needed.
$asked->exchangeArray([]);
$once = $records([$read => $in('space:a'), $publish => $none]);
assert($once->of($person) === $once->of($person) && $asked->getArrayCopy() === [$read, $publish]);

// What could not be read is no empty answer, and it is not kept.
$failing = new StorageOpenRecords(static fn (): AdminArea => throw new RuntimeException('unread'), static fn (): array => [], static fn (): array => []);
foreach ([1, 2] as $time) {
    $said = null;
    try {
        $failing->of($person);
    } catch (RuntimeException $thrown) {
        $said = $thrown->getMessage();
    }
    assert($said === 'unread');
}

echo "StorageOpenRecordsTest: ok\n";
