<?php

namespace Tests\Unit\Property;

use DateTimeImmutable;
use DateTimeZone;
use NewSolari\Investigations\InvestigationsPlugin;
use NewSolari\Investigations\Services\TimelineService;
use Tests\TestCase;
use Tests\Unit\Property\Support\SeededRandom;

/**
 * TimelineService's date math (INVS-03, verification/coverage/investigations.md) over generated
 * events as extractTimeline() gives them: an ISO 8601 date in UTC (the app's zone, PLAN 10: the
 * only timeline dates are the event records' start_date / end_date, date casts, so UTC midnight;
 * times of day too), clustered on month ends, leap days, the days around New Year (ISO weeks 1, 52
 * and 53) and the European and American DST changes, plus text no date parser reads.
 * Independent reference: PHP's DateTimeImmutable in UTC, ISO weeks from 'o' and 'W'.
 *
 *  - groupEventsByPeriod(): every readable event in exactly one group; a group's start and end are
 *    the reference period of every event in it (so start <= date <= end), and no two groups share a
 *    period. Before 2026-12-02 a week was keyed 'Y-W' (calendar year, ISO week): 29-31 December in
 *    ISO week 1 of the next year joined that year's January week 1 (outside its start..end), and
 *    1-3 January in ISO week 53 split from the rest of their week;
 *  - filterByDateRange(): exactly the events whose instant is >= the start and <= the end (both
 *    inclusive, as the code compares them; a date-only bound is its midnight), in their order;
 *    unreadable dates are left out;
 *  - calculateTimelinePositions(): each node within [startX, endX], monotone in date, the first at
 *    startX and the last at endX; evenly spaced (no division by zero) for one event or one date.
 */
class TimelinePropertyTest extends TestCase
{
    private const PERIODS = ['day', 'week', 'month', 'year'];

    private TimelineService $timeline;

    /** the calendar year the generated days cluster in (it changes now and then) */
    private int $year = 2024;

    protected function setUp(): void
    {
        parent::setUp();
        $this->timeline = new TimelineService(new InvestigationsPlugin());
    }

    public function test_every_event_is_in_exactly_one_period_that_contains_it(): void
    {
        $r = SeededRandom::fromEnvironment(11);
        $iterations = SeededRandom::iterations(200);
        $grouped = 0;
        $sharedWeeks = 0;
        for ($i = 0; $i < $iterations; $i++) {
            $events = $this->events($r, $i);
            foreach (self::PERIODS as $period) {
                $groups = $this->timeline->groupEventsByPeriod($events, $period);
                $context = "{$period}, iteration {$i} (seed {$r->seed}): ".SeededRandom::show(array_column($events, 'date'));

                $readable = array_values(array_filter($events, fn (array $e): bool => $this->instant($e['date']) !== null));
                $inGroups = array_merge([], ...array_column($groups, 'events'));
                $this->assertEqualsCanonicalizing(array_column($readable, 'node_id'), array_column($inGroups, 'node_id'),
                    "every readable event in exactly one group: {$context}");

                $periods = [];
                foreach ($groups as $group) {
                    $this->assertSame(count($group['events']), $group['count'], $context);
                    $this->assertNotEmpty($group['events'], $context);
                    foreach ($group['events'] as $event) {
                        [$start, $end, $from, $to] = $this->period($event['date'], $period);
                        $this->assertSame([$start, $end], [$group['start_date'], $group['end_date']],
                            "event {$event['date']} in group {$group['period']}: {$context}");
                        $at = $this->instant($event['date']);
                        $this->assertTrue($from <= $at && $at <= $to, $context);
                    }
                    $this->assertNotContains($group['start_date'], $periods, "two groups for one period: {$context}");
                    $periods[] = $group['start_date'];
                    $grouped++;
                    if ($period === 'week' && count(array_unique(array_map(fn (array $e): string => substr($e['date'], 0, 4), $group['events']))) > 1) {
                        $sharedWeeks++;
                    }
                }
            }
        }
        $this->assertGreaterThan($iterations, $grouped, 'non-vacuous: groups were made');
        $this->assertGreaterThan(0, $sharedWeeks, 'non-vacuous: weeks across New Year were generated');
    }

    public function test_the_date_range_filter_keeps_exactly_the_events_inside_its_bounds(): void
    {
        $r = SeededRandom::fromEnvironment(12);
        $iterations = SeededRandom::iterations(200);
        $kept = 0;
        $dropped = 0;
        for ($i = 0; $i < $iterations; $i++) {
            $events = $this->events($r, $i);
            $dates = array_values(array_filter(array_column($events, 'date'), fn (string $d): bool => $this->instant($d) !== null));
            // bounds as GET /timeline takes them ('date'): a day, a date and time, or one of the
            // events' own instants (an exact boundary)
            $bound = function () use ($r, $dates): ?string {
                return match ($r->int(0, 3)) {
                    0 => null,
                    1 => $dates !== [] ? $r->pick($dates) : null,
                    2 => $dates !== [] ? substr($r->pick($dates), 0, 10) : '2024-02-29',
                    default => $this->day($r)->format('Y-m-d H:i:s'),
                };
            };
            $start = $bound();
            $end = $bound();
            if ($start === null && $end === null) {
                $this->assertSame($events, $this->timeline->filterByDateRange($events, null, null));

                continue;
            }

            $expected = array_values(array_filter($events, function (array $e) use ($start, $end): bool {
                $at = $this->instant($e['date']);

                return $at !== null && ($start === null || $at >= $this->instant($start)) && ($end === null || $at <= $this->instant($end));
            }));
            $actual = $this->timeline->filterByDateRange($events, $start, $end);
            $this->assertSame($expected, $actual, 'iteration '.$i.' (seed '.$r->seed.'): '.SeededRandom::show([$start, $end, array_column($events, 'date')]));
            $kept += count($actual);
            $dropped += count($events) - count($actual);
        }
        $this->assertGreaterThan(0, $kept, 'non-vacuous');
        $this->assertGreaterThan(0, $dropped, 'non-vacuous');
    }

    public function test_timeline_positions_are_monotone_in_date_and_within_the_range(): void
    {
        $r = SeededRandom::fromEnvironment(13);
        $iterations = SeededRandom::iterations(200);
        for ($i = 0; $i < $iterations; $i++) {
            $events = array_values(array_filter($this->events($r, $i, unreadable: false), fn (array $e): bool => true));
            if ($r->chance(20) && $events !== []) {
                $one = $events[0]['date'];
                $events = array_map(fn (array $e): array => ['date' => $one] + $e, $events); // all on one date
            }
            usort($events, fn (array $a, array $b): int => $this->instant($a['date']) <=> $this->instant($b['date']));
            $startX = $r->float(-100000, 100000);
            $endX = $startX + ($r->chance(10) ? 0.0 : $r->float(0, 100000));
            $context = 'iteration '.$i.' (seed '.$r->seed.'): '.SeededRandom::show([$startX, $endX, array_column($events, 'date')]);

            $positions = $this->timeline->calculateTimelinePositions($events, $startX, $endX);

            $this->assertSame(array_column($events, 'node_id'), array_map('strval', array_keys($positions)), "every node, in order: {$context}");
            $previous = null;
            foreach ($events as $index => $event) {
                $x = $positions[$event['node_id']];
                $this->assertIsFloat($x, $context);
                $this->assertTrue(is_finite($x) && $x >= $startX - 1e-6 && $x <= $endX + 1e-6, "{$x} outside [{$startX}, {$endX}]: {$context}");
                if ($previous !== null) {
                    $this->assertGreaterThanOrEqual($previous - 1e-6, $x, "not monotone in date: {$context}");
                }
                $previous = $x;
            }
            if ($events !== []) {
                $this->assertEqualsWithDelta($startX, $positions[$events[0]['node_id']], 1e-6, "the first at startX: {$context}");
                if (count($events) > 1) {
                    $this->assertEqualsWithDelta($endX, $positions[$events[count($events) - 1]['node_id']], 1e-6, "the last at endX: {$context}");
                }
                $sameDate = count(array_unique(array_column($events, 'date'))) === 1;
                if ($sameDate && count($events) > 1) {
                    $step = ($endX - $startX) / (count($events) - 1);
                    foreach ($events as $index => $event) {
                        $this->assertEqualsWithDelta($startX + $index * $step, $positions[$event['node_id']], 1e-6, "evenly spaced on one date: {$context}");
                    }
                }
            }
        }
    }

    /**
     * Events as extractTimeline() makes them, each its own node: dates of one or two calendar
     * years, often on the days where period math goes wrong.
     *
     * @return list<array{node_id: string, entity_type: string, entity_id: string, date: string, date_field: string, label: string, x: float|null, y: float|null}>
     */
    private function events(SeededRandom $r, int $iteration, bool $unreadable = true): array
    {
        $events = [];
        for ($n = $r->int(0, min(14, 1 + intdiv($iteration, 6))); $n > 0; $n--) {
            $date = $unreadable && $r->chance(4)
                ? $r->pick(['not a date', 'sometime in spring', '2024-13-45'])
                : $this->day($r)->format('Y-m-d\TH:i:sP');
            $events[] = [
                'node_id' => $r->uuid(), 'entity_type' => 'event', 'entity_id' => $r->uuid(), 'date' => $date,
                'date_field' => $r->pick(['start_date', 'end_date']), 'label' => 'Event', 'x' => null, 'y' => null,
            ];
        }

        return $events;
    }

    /** A UTC instant: midnight (a date cast) or a time of day, on a day period math finds hard. */
    private function day(SeededRandom $r): DateTimeImmutable
    {
        if ($r->chance(30)) {
            $this->year = $r->pick([1000, 1999, 2000, 2004, 2015, 2020, 2021, 2024, 2025, 2026, 2027, 2100, 9999]);
        }
        $y = $r->chance(15) ? min(9999, $this->year + 1) : $this->year;
        $day = match ($r->int(0, 6)) {
            0 => sprintf('%04d-01-%02d', $y, $r->int(1, 7)),                    // ISO week 1 / 52 / 53
            1 => sprintf('%04d-12-%02d', $y, $r->int(24, 31)),
            2 => (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $r->int(1, 12)), new DateTimeZone('UTC')))->modify('last day of this month')->format('Y-m-d'),
            3 => sprintf('%04d-02-%02d', $y, $r->int(27, (int) (new DateTimeImmutable("{$y}-02-01", new DateTimeZone('UTC')))->format('t'))),
            4 => (new DateTimeImmutable("last sunday of march {$y}", new DateTimeZone('UTC')))->format('Y-m-d'),  // EU DST
            5 => (new DateTimeImmutable("second sunday of march {$y}", new DateTimeZone('UTC')))->format('Y-m-d'), // US DST
            default => sprintf('%04d-%02d-%02d', $y, $r->int(1, 12), $r->int(1, 28)),
        };
        $time = $r->chance(60) ? '00:00:00' : sprintf('%02d:%02d:%02d', $r->pick([0, 1, 2, 3, 12, 22, 23]), $r->pick([0, 30, 59]), $r->pick([0, 59]));

        return new DateTimeImmutable("{$day} {$time}", new DateTimeZone('UTC'));
    }

    /**
     * The instant a date string names (UTC when it names no zone), or null when it is not a date:
     * PHP's own parser, as Carbon::parse() uses it.
     */
    private function instant(string $date): ?int
    {
        try {
            return (new DateTimeImmutable($date, new DateTimeZone('UTC')))->getTimestamp();
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * The reference period of a date: its first and last second, as ISO 8601 in UTC and as
     * instants (the week of 30 December 9999 ends in the year 10000, which no parser reads back).
     *
     * @return array{string, string, int, int}
     */
    private function period(string $date, string $period): array
    {
        $d = (new DateTimeImmutable($date, new DateTimeZone('UTC')))->setTime(0, 0);
        [$start, $end] = match ($period) {
            'day' => [$d, $d],
            'week' => [$monday = $d->setISODate((int) $d->format('o'), (int) $d->format('W'), 1), $monday->modify('+6 days')],
            'month' => [$d->modify('first day of this month'), $d->modify('last day of this month')],
            default => [$d->setDate((int) $d->format('Y'), 1, 1), $d->setDate((int) $d->format('Y'), 12, 31)],
        };
        $end = $end->setTime(23, 59, 59);

        return [$start->format('Y-m-d\TH:i:sP'), $end->format('Y-m-d\TH:i:sP'), $start->getTimestamp(), $end->getTimestamp()];
    }
}
