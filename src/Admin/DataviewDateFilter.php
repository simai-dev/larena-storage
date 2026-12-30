<?php

declare(strict_types=1);

namespace Larena\Storage\Admin;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use Throwable;

/**
 * A list's condition on a date or a date-time field as Storage reads it: a named period («this-week»), «last N days»
 * and «next N days», the earlier today, week and month, and a day given to a date-time field.
 *
 * Whose day it is: the request says (`context.timeZone`, `context.weekStart`: 0 Sunday to 6 Saturday), otherwise the
 * site's time zone and the first day of the week of the page's language, otherwise UTC and Monday. The language of
 * the date library never decides. Storage keeps a date-time as the site's local time to the second, so a day of it
 * runs from its first second to the last one before the next day, turned into the site's zone.
 */
final readonly class DataviewDateFilter
{
    public const TYPES = ['date', 'datetime'];
    /** The conditions resolved when the list is read, besides Storage's own comparisons. */
    public const OPERATORS = ['period', 'last_days', 'next_days', 'today', 'week', 'month'];
    public const PERIODS = ['today', 'yesterday', 'this-week', 'last-week', 'last-7-days', 'this-month', 'last-month', 'this-year',
        'tomorrow', 'next-week', 'next-month'];
    public const MAX_DAYS = 366;

    private const EARLIER = ['today' => 'today', 'week' => 'this-week', 'month' => 'this-month'];
    private const COMPARISONS = ['eq', 'lt', 'lte', 'gt', 'gte', 'between'];

    public function __construct(
        private DateTimeImmutable $now,
        private DateTimeZone $zone,
        private DateTimeZone $siteZone,
        private int $weekStart = 1,
    ) {}

    /**
     * The rule of one request.
     *
     * @param mixed $context the request's {timeZone, weekStart}, as sent; a zone or a day that is none is refused
     */
    public static function of(mixed $context, string $siteZone): self
    {
        $context = is_array($context) ? $context : [];
        $zone = $context['timeZone'] ?? $siteZone;
        $weekStart = $context['weekStart'] ?? self::pageWeekStart();
        if (! is_string($zone) || ! is_int($weekStart) || $weekStart < 0 || $weekStart > 7) {
            throw new InvalidArgumentException('dataview_list_filter_context_invalid');
        }
        try {
            $asked = new DateTimeZone($zone);
        } catch (Throwable) {
            throw new InvalidArgumentException('dataview_list_filter_context_invalid');
        }

        return new self(Date::now('UTC')->toDateTimeImmutable(), $asked, new DateTimeZone($siteZone), $weekStart % 7);
    }

    /** Whether this rule reads the condition; any other one is Storage's own. @param array<mixed> $filter */
    public static function reads(string $type, array $filter): bool
    {
        $operator = $filter['operator'] ?? null;
        if (! in_array($type, self::TYPES, true)) {
            return false;
        }

        return in_array($operator, self::OPERATORS, true) || ($operator === 'between' && self::oneBound($filter) !== null)
            || ($type === 'datetime' && in_array($operator, self::COMPARISONS, true)
                && array_filter(self::given($filter), self::isDay(...)) !== []);
    }

    /**
     * @param array<mixed> $filter
     * @return array{operator: string, value?: string, values?: list<string>}
     */
    public function condition(string $type, array $filter): array
    {
        $operator = (string) $filter['operator'];
        if (in_array($operator, self::OPERATORS, true)) {
            [$from, $to] = $this->days($operator, $filter['value'] ?? null);

            return ['operator' => 'between', 'values' => $type === 'datetime' ? [$this->start($from), $this->end($to)] : [$from, $to]];
        }
        $one = $operator === 'between' ? self::oneBound($filter) : null;
        if ($one !== null) {
            return $type === 'datetime' && self::isDay($one['value']) ? $this->condition($type, $one) : $one;
        }
        $days = self::given($filter);
        if (count($days) !== ($operator === 'between' ? 2 : 1) || array_filter($days, self::isDay(...)) !== $days) {
            throw new InvalidArgumentException('dataview_list_filter_invalid');
        }

        return match ($operator) {
            'eq' => ['operator' => 'between', 'values' => [$this->start($days[0]), $this->end($days[0])]],
            'between' => ['operator' => 'between', 'values' => [$this->start($days[0]), $this->end($days[1])]],
            'lt', 'gte' => ['operator' => $operator, 'value' => $this->start($days[0])],
            default => ['operator' => $operator, 'value' => $this->end($days[0])],
        };
    }

    /**
     * The first and the last day of a period, both in it.
     *
     * @return array{string, string}
     */
    public function days(string $operator, mixed $value): array
    {
        $today = $this->now->setTimezone($this->zone)->setTime(0, 0);
        if ($operator === 'last_days' || $operator === 'next_days') {
            $count = is_int($value) || (is_string($value) && preg_match('/\A[1-9][0-9]{0,2}\z/', $value) === 1) ? (int) $value : 0;
            if ($count < 1 || $count > self::MAX_DAYS) {
                throw new InvalidArgumentException('dataview_list_filter_invalid');
            }

            return $operator === 'last_days'
                ? self::pair($today->modify('-'.($count - 1).' days'), $today) : self::pair($today, $today->modify('+'.($count - 1).' days'));
        }
        $week = $today->modify('-'.((7 + (int) $today->format('w') - $this->weekStart) % 7).' days');
        $month = $today->modify('first day of this month');

        return match (self::EARLIER[$operator] ?? $value) {
            'today' => self::pair($today, $today),
            'yesterday' => self::pair($today->modify('-1 day'), $today->modify('-1 day')),
            'tomorrow' => self::pair($today->modify('+1 day'), $today->modify('+1 day')),
            'this-week' => self::pair($week, $week->modify('+6 days')),
            'last-week' => self::pair($week->modify('-7 days'), $week->modify('-1 day')),
            'next-week' => self::pair($week->modify('+7 days'), $week->modify('+13 days')),
            'last-7-days' => self::pair($today->modify('-6 days'), $today),
            'this-month' => self::pair($month, $month->modify('last day of this month')),
            'last-month' => self::pair($month->modify('-1 month'), $month->modify('-1 day')),
            'next-month' => self::pair($month->modify('+1 month'), $month->modify('last day of next month')),
            'this-year' => [$today->format('Y').'-01-01', $today->format('Y').'-12-31'],
            default => throw new InvalidArgumentException('dataview_list_filter_invalid'),
        };
    }

    /** @return array{string, string} */
    private static function pair(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return [$from->format('Y-m-d'), $to->format('Y-m-d')];
    }

    /** The first second of a day, in the site's zone. */
    private function start(string $day): string
    {
        return (new DateTimeImmutable($day.' 00:00:00', $this->zone))->setTimezone($this->siteZone)->format('Y-m-d\TH:i:s');
    }

    /** The last second of a day, in the site's zone. */
    private function end(string $day): string
    {
        $next = (new DateTimeImmutable($day, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');

        return (new DateTimeImmutable($next.' 00:00:00', $this->zone))->setTimezone($this->siteZone)->modify('-1 second')->format('Y-m-d\TH:i:s');
    }

    /**
     * «From … to …» with one end left empty: a comparison with the other end.
     *
     * @param array<mixed> $filter
     * @return array{operator: 'gte'|'lte', value: string}|null
     */
    private static function oneBound(array $filter): ?array
    {
        $ends = self::given($filter);

        return match (true) {
            count($ends) !== 2 => null,
            in_array($ends[1], ['', null], true) && is_string($ends[0]) && $ends[0] !== '' => ['operator' => 'gte', 'value' => $ends[0]],
            in_array($ends[0], ['', null], true) && is_string($ends[1]) && $ends[1] !== '' => ['operator' => 'lte', 'value' => $ends[1]],
            default => null,
        };
    }

    /** @param array<mixed> $filter @return list<mixed> */
    private static function given(array $filter): array
    {
        return is_array($filter['values'] ?? null) ? array_values($filter['values']) : [$filter['value'] ?? null];
    }

    private static function isDay(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    /** The first day of the week of the page's language (Larena's regional settings); Monday when nobody can say. */
    private static function pageWeekStart(): int
    {
        try {
            $container = Container::getInstance();

            return $container->make('Larena\Lang\Contracts\RegionalSettings')->profile($container->make('translator')->getLocale())->firstDayOfWeek();
        } catch (Throwable) {
            return 1;
        }
    }
}
