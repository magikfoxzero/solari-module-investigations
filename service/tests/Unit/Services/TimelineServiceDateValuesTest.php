<?php

namespace Tests\Unit\Services;

use ArrayObject;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\InvestigationsPlugin;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Services\TimelineService;
use Tests\TestCase;

/**
 * TimelineService against a date-field map of its own (MUT8-INV, wave 8, 2026-12-12): the only
 * type with timeline dates today is the event (start_date, end_date: date casts, so a Carbon or
 * null), so the other kinds of value the service documents ("a date cast gives a Carbon, a text
 * column a string; anything else is no date") reach it only from a plugin whose map names other
 * fields. Also the even spacing calculateTimelinePositions() falls back to, its default range and
 * groupEventsByPeriod()'s fallback to a day for a period it does not know.
 */
class TimelineServiceDateValuesTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * A plugin whose date-field map, records and visible nodes are the test's; it logs every
     * record it is asked to resolve.
     *
     * @param  array<string, list<string>>  $dateFields
     * @param  array<string, BaseEntity>  $entities
     * @param  list<array<string, mixed>>  $nodes
     * @param  ArrayObject<int, string>  $resolved
     */
    private function service(array $dateFields, array $entities, array $nodes, ArrayObject $resolved): TimelineService
    {
        $plugin = new class($dateFields, $entities, $nodes, $resolved) extends InvestigationsPlugin
        {
            /**
             * @param  array<string, list<string>>  $probeDateFields
             * @param  array<string, BaseEntity>  $probeEntities
             * @param  list<array<string, mixed>>  $probeNodes
             * @param  ArrayObject<int, string>  $probeResolved
             */
            public function __construct(
                private array $probeDateFields,
                private array $probeEntities,
                private array $probeNodes,
                private ArrayObject $probeResolved,
            ) {
                parent::__construct();
            }

            public function getTimelineDateFields(): array
            {
                return $this->probeDateFields;
            }

            public function resolveEntity(string $entityType, string $entityId): ?BaseEntity
            {
                $this->probeResolved[] = "{$entityType}:{$entityId}";

                return $this->probeEntities[$entityId] ?? null;
            }

            public function getVisibleNodesForUser(Collection $nodes, IdentityUserContract $user): array
            {
                return $this->probeNodes;
            }
        };

        return new TimelineService($plugin);
    }

    /** @param  array<string, mixed>  $attributes */
    private function record(array $attributes): Investigation
    {
        $record = new Investigation;
        $record->setRawAttributes($attributes);

        return $record;
    }

    private function investigation(): Investigation
    {
        $investigation = new Investigation;
        $investigation->setRelation('nodes', new \Illuminate\Database\Eloquent\Collection);

        return $investigation;
    }

    public function test_a_date_field_gives_an_event_for_a_date_text_or_number_and_none_for_anything_else(): void
    {
        $resolved = new ArrayObject;
        $service = $this->service(
            [
                'probe' => ['when_null', 'when_text', 'when_int', 'when_float', 'when_bool', 'when_array', 'when_bad'],
                'blank' => [],
            ],
            [
                'rec-1' => $this->record([
                    'name' => 'Probe name', 'title' => 'Probe title',
                    'when_null' => null, 'when_text' => '2026-03-04', 'when_int' => 1700000000, 'when_float' => 1.5,
                    'when_bool' => true, 'when_array' => ['2026-03-04'], 'when_bad' => '###',
                ]),
                'rec-2' => $this->record(['name' => 'Second name', 'title' => 'Second title', 'when_text' => '2026-05-06']),
                'rec-3' => $this->record(['name' => 'Never read', 'when_text' => '2026-07-08']),
            ],
            [
                ['record_id' => 'node-1', 'entity_type' => 'probe', 'entity_id' => 'rec-1', 'label_override' => null, 'x' => 10, 'y' => '20.5', 'can_access' => true],
                ['record_id' => 'node-2', 'entity_type' => 'probe', 'entity_id' => 'rec-2', 'label_override' => 'Own label', 'x' => null, 'y' => null, 'can_access' => true],
                ['record_id' => 'node-3', 'entity_type' => 'blank', 'entity_id' => 'rec-3', 'label_override' => null, 'x' => null, 'y' => null, 'can_access' => true],
            ],
            $resolved,
        );

        $timeline = $service->extractTimeline($this->investigation(), new IdentityUser);

        $event = fn (string $node, string $type, string $id, string $date, string $field, string $label, ?float $x, ?float $y): array => [
            'node_id' => $node, 'entity_type' => $type, 'entity_id' => $id, 'date' => $date,
            'date_field' => $field, 'label' => $label, 'x' => $x, 'y' => $y,
        ];
        // a null skips its field, not the record's later fields; a text date is parsed, one that
        // does not parse is kept as it is; a number is its text; a boolean or a list is no date.
        // The label: the node's own, else the record's name, else its title. Sorted by the text.
        $this->assertSame([
            $event('node-1', 'probe', 'rec-1', '###', 'when_bad', 'Probe name', 10.0, 20.5),
            $event('node-1', 'probe', 'rec-1', '1.5', 'when_float', 'Probe name', 10.0, 20.5),
            $event('node-1', 'probe', 'rec-1', '1700000000', 'when_int', 'Probe name', 10.0, 20.5),
            $event('node-1', 'probe', 'rec-1', '2026-03-04T00:00:00+00:00', 'when_text', 'Probe name', 10.0, 20.5),
            $event('node-2', 'probe', 'rec-2', '2026-05-06T00:00:00+00:00', 'when_text', 'Own label', null, null),
        ], $timeline['events']);
        $this->assertSame(5, $timeline['count']);
        // the first date ('###') does not parse: no span (0), the range's ends as they are
        $this->assertSame(['min' => '###', 'max' => '2026-05-06T00:00:00+00:00', 'span_days' => 0], $timeline['date_range']);
        // a node whose type has no date fields is not looked up
        $this->assertSame(['probe:rec-1', 'probe:rec-2'], $resolved->getArrayCopy());
    }

    public function test_a_record_with_only_a_title_is_labelled_by_it_and_one_with_neither_is_unknown(): void
    {
        $resolved = new ArrayObject;
        $service = $this->service(
            ['probe' => ['when_text']],
            [
                'rec-1' => $this->record(['title' => 'Only title', 'when_text' => '2026-03-04']),
                'rec-2' => $this->record(['when_text' => '2026-03-05']),
            ],
            [
                ['record_id' => 'node-1', 'entity_type' => 'probe', 'entity_id' => 'rec-1', 'label_override' => null, 'x' => null, 'y' => null, 'can_access' => true],
                ['record_id' => 'node-2', 'entity_type' => 'probe', 'entity_id' => 'rec-2', 'label_override' => null, 'x' => null, 'y' => null, 'can_access' => true],
            ],
            $resolved,
        );

        $timeline = $service->extractTimeline($this->investigation(), new IdentityUser);

        $this->assertSame(['Only title', 'Unknown'], array_column($timeline['events'], 'label'));
        $this->assertSame(['min' => '2026-03-04T00:00:00+00:00', 'max' => '2026-03-05T00:00:00+00:00'], array_slice($timeline['date_range'], 0, 2));
        $this->assertEquals(1.0, $timeline['date_range']['span_days']);
    }

    public function test_a_period_it_does_not_know_groups_by_day(): void
    {
        $service = new TimelineService(new InvestigationsPlugin);
        $events = [
            ['node_id' => 'a', 'date' => '2026-03-04T10:00:00+00:00'],
            ['node_id' => 'b', 'date' => '2026-03-04T15:00:00+00:00'],
            ['node_id' => 'c', 'date' => '2026-03-05T01:00:00+00:00'],
        ];

        $grouped = $service->groupEventsByPeriod($events, 'quarter');

        $this->assertSame([
            [
                'period' => '2026-03-04', 'start_date' => '2026-03-04T00:00:00+00:00', 'end_date' => '2026-03-04T23:59:59+00:00',
                'events' => [$events[0], $events[1]], 'count' => 2,
            ],
            [
                'period' => '2026-03-05', 'start_date' => '2026-03-05T00:00:00+00:00', 'end_date' => '2026-03-05T23:59:59+00:00',
                'events' => [$events[2]], 'count' => 1,
            ],
        ], $grouped);
    }

    public function test_positions_default_to_the_range_50_to_1000(): void
    {
        $service = new TimelineService(new InvestigationsPlugin);

        $positions = $service->calculateTimelinePositions([
            ['node_id' => 'a', 'date' => '2026-01-01T00:00:00+00:00'],
            ['node_id' => 'b', 'date' => '2026-01-11T00:00:00+00:00'],
        ]);

        $this->assertSame(['a' => 50.0, 'b' => 1000.0], $positions);
    }

    public function test_positions_follow_the_dates_when_the_range_has_a_span(): void
    {
        $service = new TimelineService(new InvestigationsPlugin);

        $positions = $service->calculateTimelinePositions([
            ['node_id' => 'a', 'date' => '2026-01-01T00:00:00+00:00'],
            ['node_id' => 'b', 'date' => '2026-01-02T00:00:00+00:00'],
            ['node_id' => 'c', 'date' => '2026-01-11T00:00:00+00:00'],
        ], 0.0, 100.0);

        $this->assertEqualsWithDelta(['a' => 0.0, 'b' => 10.0, 'c' => 100.0], $positions, 1e-9);
    }

    public function test_positions_are_spaced_evenly_when_the_first_event_has_no_date(): void
    {
        // an empty date parses as now: without the check of the first date, the span (now to the
        // last date) would place the events by date
        Carbon::setTestNow('2026-01-01 00:00:00');
        $service = new TimelineService(new InvestigationsPlugin);

        $positions = $service->calculateTimelinePositions([
            ['node_id' => 'a', 'date' => ''],
            ['node_id' => 'b', 'date' => '2026-01-02T00:00:00+00:00'],
            ['node_id' => 'c', 'date' => '2026-01-11T00:00:00+00:00'],
        ], 0.0, 100.0);

        $this->assertEqualsWithDelta(['a' => 0.0, 'b' => 50.0, 'c' => 100.0], $positions, 1e-9);
    }

    public function test_positions_fall_back_to_even_spacing_when_a_date_between_the_ends_does_not_parse(): void
    {
        $service = new TimelineService(new InvestigationsPlugin);

        $positions = $service->calculateTimelinePositions([
            ['node_id' => 'a', 'date' => '2026-01-01T00:00:00+00:00'],
            ['node_id' => 'b', 'date' => '###'],
            ['node_id' => 'c', 'date' => '2026-01-11T00:00:00+00:00'],
        ], 10.0, 110.0);

        $this->assertEqualsWithDelta(['a' => 10.0, 'b' => 60.0, 'c' => 110.0], $positions, 1e-9);
    }
}
