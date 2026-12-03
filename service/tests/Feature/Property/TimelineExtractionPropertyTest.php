<?php

namespace Tests\Feature\Property;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\InvestigationsPlugin;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use NewSolari\Investigations\Services\TimelineService;
use Tests\TestCase;
use Tests\Unit\Property\Support\SeededRandom;

/**
 * TimelineService::extractTimeline() on generated canvases (INVS-03): event records with dates
 * across month ends, leap days and New Year (years 1000-9999, what a DATE column holds), some the
 * viewer's, some another user's public ones, some another user's private ones (restricted on the
 * canvas), and nodes whose record does not resolve.
 *
 *  - the events are exactly the start_date and end_date of every record the viewer may read (none
 *    of a restricted or unresolved node's), each as ISO 8601 UTC midnight (a date cast in the app's
 *    zone, UTC);
 *  - sorted by instant; date_range is their first and last date, span_days the days between;
 *  - GET /{id}/timeline answers the same, and its week / month / year / day groups hold every event
 *    once (TimelinePropertyTest has the groups' math);
 *  - with a date range (start_date, end_date, either or both; FIXUP-6), GET /{id}/timeline lists
 *    exactly the events from start_date's midnight to end_date's, both included, and its groups hold
 *    exactly those (the groups were made before the filter: events outside the range stayed in them).
 */
class TimelineExtractionPropertyTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $viewer;

    private IdentityUser $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-tl-p1', 'name' => 'P1', 'description' => 't']);
        foreach (['viewer', 'other'] as $role) {
            $this->{$role} = IdentityUser::create([
                'record_id' => "inv-tl-{$role}", 'partition_id' => $this->partition->record_id, 'username' => "invtl{$role}",
                'email' => "invtl{$role}@example.com", 'password_hash' => 'password', 'is_active' => true,
            ]);
        }
        $this->viewer->assignPermission(Permission::create([
            'record_id' => (string) Str::uuid(), 'name' => 'investigations.read', 'display_name' => 'Investigations read',
            'description' => 'investigations.read', 'permission_type' => 'action', 'entity_type' => 'investigations',
            'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
        ]));
    }

    public function test_the_timeline_holds_exactly_the_readable_records_dates_in_order(): void
    {
        $r = SeededRandom::fromEnvironment(21);
        $iterations = SeededRandom::iterations(25);
        $service = new TimelineService(new InvestigationsPlugin());
        $readableEvents = 0;
        $restrictedNodes = 0;
        $filteredRequests = 0;
        $filteredOut = 0;
        for ($i = 0; $i < $iterations; $i++) {
            $investigation = Investigation::create([
                'title' => "Timeline {$i}", 'case_number' => "CASE-TL-{$i}", 'partition_id' => $this->partition->record_id,
                'created_by' => $this->viewer->record_id, 'is_public' => false,
            ]);
            $expected = [];
            for ($n = $r->int(0, min(8, 1 + intdiv($i, 3))); $n > 0; $n--) {
                $kind = $r->pick(['own', 'public', 'private', 'unresolved']);
                if ($kind === 'unresolved') {
                    $this->node($investigation, $r->pick(['event', 'person']), $r->uuid());
                    $restrictedNodes++;

                    continue;
                }
                $start = $this->day($r);
                $end = $r->chance(40) ? $start : $start->modify('+'.$r->int(0, 400).' days');
                $event = Event::create([
                    'title' => "Event {$n}", 'description' => 'x', 'start_date' => $start->format('Y-m-d'), 'end_date' => $end->format('Y-m-d'),
                    'partition_id' => $this->partition->record_id,
                    'created_by' => $kind === 'own' ? $this->viewer->record_id : $this->other->record_id,
                    'is_public' => $kind === 'public',
                ]);
                $node = $this->node($investigation, 'event', $event->record_id);
                if ($kind === 'private') {
                    $restrictedNodes++;

                    continue;
                }
                foreach (['start_date' => $start, 'end_date' => $end] as $field => $date) {
                    $expected[] = [$node->record_id, $field, $date->format('Y-m-d').'T00:00:00+00:00'];
                }
            }

            $investigation = Investigation::with('nodes')->findOrFail($investigation->record_id);
            $timeline = $service->extractTimeline($investigation, $this->viewer);
            $context = "iteration {$i} (seed {$r->seed})";

            $actual = array_map(fn (array $e): array => [$e['node_id'], $e['date_field'], $e['date']], $timeline['events']);
            $this->assertEqualsCanonicalizing($expected, $actual, "the readable records' dates, nothing else: {$context}");
            $instants = array_map(fn (array $e): int => (new DateTimeImmutable($e['date']))->getTimestamp(), $timeline['events']);
            $sorted = $instants;
            sort($sorted);
            $this->assertSame($sorted, $instants, "sorted by date: {$context}");
            $this->assertSame(count($expected), $timeline['count'], $context);
            if ($expected === []) {
                $this->assertSame(['min' => null, 'max' => null, 'span_days' => 0], $timeline['date_range'], $context);
            } else {
                $dates = array_column($expected, 2);
                usort($dates, fn (string $a, string $b): int => strtotime($a) <=> strtotime($b));
                $this->assertSame($dates[0], $timeline['date_range']['min'], $context);
                $this->assertSame($dates[count($dates) - 1], $timeline['date_range']['max'], $context);
                $this->assertEqualsWithDelta((strtotime($dates[count($dates) - 1]) - strtotime($dates[0])) / 86400, $timeline['date_range']['span_days'], 1e-9, $context);
            }
            $readableEvents += count($expected);

            if ($i % 3 === 0) {
                $period = $r->pick(['day', 'week', 'month', 'year']);
                $query = "group_by={$period}";
                $dates = array_column($timeline['events'], 'date');
                $expectedDates = $dates;
                // a date range on about two requests in three (FIXUP-6): the bounds drawn from the
                // events' own days (inclusive at both ends) or another day; either, or both
                if ($dates !== [] && $r->chance(67)) {
                    $bound = fn (): string => $r->chance(75) ? substr($r->pick($dates), 0, 10) : $this->day($r)->format('Y-m-d');
                    $from = $r->chance(70) ? $bound() : null;
                    $to = ($from === null || $r->chance(60)) ? $bound() : null;
                    $query .= ($from !== null ? "&start_date={$from}" : '').($to !== null ? "&end_date={$to}" : '');
                    $expectedDates = array_values(array_filter($dates, fn (string $date): bool => $this->within($date, $from, $to)));
                    $filteredOut += count($dates) - count($expectedDates);
                    $filteredRequests++;
                }
                $response = $this->authenticateAs($this->viewer, $this->partition->record_id)
                    ->getJson("/api/investigations/{$investigation->record_id}/timeline?{$query}");
                $response->assertStatus(200);
                $this->assertSame($expectedDates, array_column($response->json('result.events'), 'date'), "{$query}: {$context}");
                $this->assertSame(count($expectedDates), $response->json('result.count'), "{$query}: {$context}");
                // the groups hold exactly the events the response lists, the range applied (they
                // were made before the filter: events outside the range stayed in them)
                $grouped = array_merge([], ...array_column($response->json('result.grouped'), 'events'));
                $this->assertEqualsCanonicalizing($expectedDates, array_column($grouped, 'date'), "{$query} groups: {$context}");
            }
        }
        $this->assertGreaterThan($iterations, $readableEvents, 'non-vacuous: readable events');
        $this->assertGreaterThan(0, $restrictedNodes, 'non-vacuous: restricted and unresolved nodes');
        $this->assertGreaterThan(0, $filteredRequests, 'non-vacuous: requests with a date range');
        $this->assertGreaterThan(0, $filteredOut, 'non-vacuous: a date range left events out');
    }

    /**
     * The reference of the date-range filter: $date (ISO 8601, UTC) is on or after $from's midnight
     * and on or before $to's (Y-m-d days, in UTC: the app's zone), each bound if given.
     */
    private function within(string $date, ?string $from, ?string $to): bool
    {
        $utc = new DateTimeZone('UTC');
        $instant = (new DateTimeImmutable($date))->getTimestamp();

        return ($from === null || $instant >= (new DateTimeImmutable($from, $utc))->getTimestamp())
            && ($to === null || $instant <= (new DateTimeImmutable($to, $utc))->getTimestamp());
    }

    private function node(Investigation $investigation, string $type, string $entityId): InvestigationNode
    {
        return InvestigationNode::create([
            'investigation_id' => $investigation->record_id, 'entity_type' => $type, 'entity_id' => $entityId,
            'x' => 0, 'y' => 0, 'partition_id' => $this->partition->record_id,
        ]);
    }

    private function day(SeededRandom $r): DateTimeImmutable
    {
        $y = $r->pick([1000, 2000, 2020, 2024, 2025, 2026, 9997]); // + 400 days stays in 9999
        $day = match ($r->int(0, 3)) {
            0 => sprintf('%04d-12-%02d', $y, $r->int(28, 31)),
            1 => sprintf('%04d-01-%02d', $y, $r->int(1, 4)),
            2 => sprintf('%04d-02-%02d', $y, $r->int(27, (int) (new DateTimeImmutable("{$y}-02-01"))->format('t'))),
            default => sprintf('%04d-%02d-%02d', $y, $r->int(1, 12), $r->int(1, 28)),
        };

        return new DateTimeImmutable($day, new DateTimeZone('UTC'));
    }
}
