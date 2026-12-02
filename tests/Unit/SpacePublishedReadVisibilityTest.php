<?php

declare(strict_types=1);

use Larena\Access\Runtime\SpaceReadDecision;
use Larena\Core\Contracts\ScopeRecord;
use Larena\Core\Enums\ScopeKind;
use Larena\Core\Enums\ScopeStatus;
use Larena\Core\Enums\SpaceReading;
use Larena\Core\Scope\ScopeRef;
use Larena\Storage\SitePage\SpacePublishedReadVisibility;

require_once __DIR__ . '/../../vendor/autoload.php';

// Closed spaces on every published read (stage «Э1»): a record passes the wrapped visibility first, then the space it
// lies in; a page outside every space follows the wrapped visibility alone; each space is asked once per filter.

$site = ScopeRef::of(ScopeKind::Site, 'main');
$space = static fn (string $id, SpaceReading $reading, ScopeStatus $status = ScopeStatus::Active): ScopeRecord => new ScopeRecord(
    ScopeRef::of(ScopeKind::Space, $id),
    ScopeKind::Space,
    $site,
    $id,
    $status,
    'actor:installer',
    reading: $reading,
);
$records = [
    'space:record-open' => $space('record-open', SpaceReading::Public),
    'space:record-staff' => $space('record-staff', SpaceReading::SignedIn),
    'space:record-gone' => $space('record-gone', SpaceReading::Public, ScopeStatus::Archived),
];
$pages = ['p-open' => 'space:record-open', 'p-staff' => 'space:record-staff', 'p-gone' => 'space:record-gone', 'p-site' => null, 'p-lost' => 'space:record-missing', 'p-staff-2' => 'space:record-staff'];
$asked = new stdClass();
$asked->refs = [];
$spaceOf = static fn (string $id): ?string => $pages[$id] ?? null;
$read = static function (string $ref) use ($records, $asked): ?ScopeRecord {
    $asked->refs[] = $ref;

    return $records[$ref] ?? null;
};
// Members are never asked here: the members branch is access's own test (AdminAreaTest).
$decision = (new ReflectionClass(SpaceReadDecision::class))->newInstanceWithoutConstructor();

$anonymous = SpacePublishedReadVisibility::narrow(null, $spaceOf, $read, $decision, SpaceReadDecision::ANONYMOUS);
assert($anonymous('p-site') === true, 'a page outside every space follows its site');
assert($anonymous('p-open') === true, 'a public space is read by everyone');
assert($anonymous('p-staff') === false, 'a signed_in space is not read without sign-in');
assert($anonymous('p-gone') === false, 'an archived space is read by nobody');
assert($anonymous('p-lost') === false, 'a space scope that no longer exists closes its pages');

$signedIn = SpacePublishedReadVisibility::narrow(null, $spaceOf, $read, $decision, 'user:admin_identity:2');
$before = count($asked->refs);
assert($signedIn('p-staff') === true && $signedIn('p-staff-2') === true, 'a signed_in space is read by a signed-in reader');
assert(array_slice($asked->refs, $before) == ['space:record-staff'], 'each space is asked once per filter');

$hidden = SpacePublishedReadVisibility::narrow(static fn (string $id): bool => $id !== 'p-open', $spaceOf, $read, $decision, 'user:admin_identity:2');
assert($hidden('p-open') === false, 'the wrapped visibility still hides what it hides');
assert($hidden('p-site') === true, 'and lets through what it lets through');

// Nested spaces (Э1+): every space on the way up must be read.
$nested = ['p-in-open' => ['space:record-staff', 'space:record-open'], 'p-under-staff' => ['space:record-open', 'space:record-staff'], 'p-open-in-open' => ['space:record-open', 'space:record-open']];
$pathOf = static fn (string $id): array => $nested[$id] ?? [];
$anonymousPath = SpacePublishedReadVisibility::narrow(null, $pathOf, $read, $decision, SpaceReadDecision::ANONYMOUS);
assert($anonymousPath('p-in-open') === false, 'a closed space inside a public one closes its pages');
assert($anonymousPath('p-under-staff') === false, 'a public space inside a closed one stays closed');
assert($anonymousPath('p-open-in-open') === true && $anonymousPath('p-site') === true, 'public all the way, or no space, is read');
$signedInPath = SpacePublishedReadVisibility::narrow(null, $pathOf, $read, $decision, 'user:admin_identity:2');
assert($signedInPath('p-in-open') === true && $signedInPath('p-under-staff') === true, 'a signed-in reader reads through both');

echo "SpacePublishedReadVisibilityTest passed.\n";
