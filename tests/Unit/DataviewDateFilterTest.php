<?php

declare(strict_types=1);

use Larena\Storage\Admin\DataviewDateFilter;

require __DIR__ . '/../../vendor/autoload.php';

/** What a condition on a date finds: the examples a list of the Framework is checked by too (tests/fixtures/date-conditions.json). */
$cases = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/date-conditions.json'), true, 16, JSON_THROW_ON_ERROR);
assert(count($cases) === 192);
$utc = new DateTimeZone('UTC');

/** The last second before an exclusive end. */
$before = static fn (string $end): string => (new DateTimeImmutable($end, new DateTimeZone('UTC')))->modify('-1 second')->format('Y-m-d\TH:i:s');
$check = static function (array $condition, ?string $from, ?string $last, string $what): void {
    // Whether a value is found, at both edges and one step outside of them.
    [$low, $high] = match ($condition['operator']) {
        'between' => $condition['values'],
        'eq' => [$condition['value'], $condition['value']],
        'gte' => [$condition['value'], null],
        'lte' => [null, $condition['value']],
        'gt' => [['after', $condition['value']], null],
        'lt' => [null, ['before', $condition['value']]],
        default => throw new RuntimeException('an operator storage does not have'),
    };
    $step = static fn (string $value, int $by): string => strlen($value) === 10
        ? (new DateTimeImmutable($value, new DateTimeZone('UTC')))->modify($by . ' day')->format('Y-m-d')
        : (new DateTimeImmutable($value, new DateTimeZone('UTC')))->modify($by . ' second')->format('Y-m-d\TH:i:s');
    $low = is_array($low) ? $step($low[1], 1) : $low;
    $high = is_array($high) ? $step($high[1], -1) : $high;
    assert([$low, $high] === [$from, $last], $what . ': ' . json_encode([$condition, [$low, $high], [$from, $last]], JSON_UNESCAPED_UNICODE));
};

foreach ($cases as [$now, $zone, $weekStart, $input, $date, $local, $world, $about]) {
    $what = $about . ' ' . json_encode($input) . ' week from ' . $weekStart;
    $moment = new DateTimeImmutable($now);
    $there = new DateTimeZone($zone);
    $filter = is_array($input['value'] ?? null) ? ['operator' => $input['operator'], 'values' => $input['value']] : $input;

    // A site in the person's zone, and a site in UTC asked from that zone.
    $here = new DataviewDateFilter($moment, $there, $there, $weekStart);
    $far = new DataviewDateFilter($moment, $there, $utc, $weekStart);
    $dates = DataviewDateFilter::reads('date', $filter) ? $here->condition('date', $filter) : $filter;
    $check($dates, $date[0], $date[1], $what . ' (date)');
    assert(DataviewDateFilter::reads('datetime', $filter), $what);
    $check($here->condition('datetime', $filter), $local[0], $local[1] === null ? null : $before($local[1]), $what . ' (datetime)');
    $check($far->condition('datetime', $filter), $world[0] === null ? null : rtrim($world[0], 'Z'),
        $world[1] === null ? null : $before($world[1]), $what . ' (datetime, site in UTC)');
}

// A moment is Storage's own comparison; what is no period, no count of days and no day is refused, never guessed.
assert(! DataviewDateFilter::reads('datetime', ['operator' => 'gte', 'value' => '2026-12-31T10:00:00']));
assert(! DataviewDateFilter::reads('string', ['operator' => 'period', 'value' => 'today']));
$rule = new DataviewDateFilter(new DateTimeImmutable('2026-12-30T09:00:00Z'), $utc, $utc);
foreach ([['operator' => 'period', 'value' => 'next-year'], ['operator' => 'period'], ['operator' => 'last_days', 'value' => 0],
    ['operator' => 'last_days', 'value' => '7 '], ['operator' => 'next_days', 'value' => 367], ['operator' => 'last_days', 'value' => 1.5],
    ['operator' => 'between', 'values' => ['2026-12-01', '2026-12-31T10:00:00']]] as $wrong) {
    try {
        $rule->condition('datetime', $wrong);
        $refused = false;
    } catch (InvalidArgumentException) {
        $refused = true;
    }
    assert($refused, json_encode($wrong));
}
foreach ([['timeZone' => 'Mars/Base'], ['weekStart' => 8], ['weekStart' => '1'], ['timeZone' => 3]] as $wrong) {
    try {
        DataviewDateFilter::of($wrong, 'UTC');
        $refused = false;
    } catch (InvalidArgumentException) {
        $refused = true;
    }
    assert($refused, json_encode($wrong));
}

echo "DataviewDateFilterTest passed.\n";
