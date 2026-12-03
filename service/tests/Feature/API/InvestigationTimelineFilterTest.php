<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use Tests\TestCase;

/**
 * GET /{id}/timeline with a date range and a grouping (INVS-07; INVEST's "Not proved", fixed by
 * FIXUP-6, 2026-12-02): the groups hold the events the range keeps, as `events` does. The route
 * grouped first and filtered after, so `grouped` still held the events outside the range.
 * TimelineExtractionPropertyTest has the same on generated canvases and ranges.
 */
class InvestigationTimelineFilterTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-tlf-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-tlf-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invtlfowner',
            'email' => 'invtlfowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->owner->assignPermission(Permission::create([
            'record_id' => (string) Str::uuid(), 'name' => 'investigations.read', 'display_name' => 'Investigations read',
            'description' => 'investigations.read', 'permission_type' => 'action', 'entity_type' => 'investigations',
            'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
        ]));
        $this->investigation = Investigation::create([
            'record_id' => 'inv-tlf-investigation', 'title' => 'Case', 'case_number' => 'CASE-TLF-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        // one-day events in January, March and May 2026
        foreach (['2026-01-10', '2026-03-14', '2026-05-20'] as $day) {
            $event = Event::create([
                'title' => "Event {$day}", 'description' => 'x', 'start_date' => $day, 'end_date' => $day,
                'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
            ]);
            InvestigationNode::create([
                'investigation_id' => $this->investigation->record_id, 'entity_type' => 'event', 'entity_id' => $event->record_id,
                'x' => 0, 'y' => 0, 'partition_id' => $this->partition->record_id,
            ]);
        }
    }

    /** @return list<string> the days of the events in the response's groups */
    private function groupedDays(\Illuminate\Testing\TestResponse $response): array
    {
        $days = [];
        foreach ($response->json('result.grouped') as $group) {
            foreach ($group['events'] as $event) {
                $days[] = substr($event['date'], 0, 10);
            }
        }
        sort($days);

        return $days;
    }

    public function test_the_groups_hold_only_the_events_the_date_range_keeps(): void
    {
        $url = "/api/investigations/{$this->investigation->record_id}/timeline";
        $as = fn () => $this->authenticateAs($this->owner, $this->partition->record_id);

        // March only, by month: one group, March's, with March's two events (its start and end)
        $march = $as()->getJson("{$url}?group_by=month&start_date=2026-03-01&end_date=2026-03-31");
        $march->assertStatus(200);
        $this->assertSame(['2026-03-14', '2026-03-14'], array_map(fn (array $e): string => substr($e['date'], 0, 10), $march->json('result.events')));
        $this->assertSame(2, $march->json('result.count'));
        $this->assertSame(['2026-03'], array_column($march->json('result.grouped'), 'period'), 'only the period the range keeps');
        $this->assertSame(['2026-03-14', '2026-03-14'], $this->groupedDays($march));

        // from March, by year: one group of 2026 with March's and May's events only
        $fromMarch = $as()->getJson("{$url}?group_by=year&start_date=2026-03-14");
        $fromMarch->assertStatus(200);
        $this->assertSame(4, $fromMarch->json('result.count'));
        $this->assertSame([4], array_column($fromMarch->json('result.grouped'), 'count'));
        $this->assertSame(['2026-03-14', '2026-03-14', '2026-05-20', '2026-05-20'], $this->groupedDays($fromMarch));

        // a range with no event: no group
        $empty = $as()->getJson("{$url}?group_by=day&start_date=2026-02-01&end_date=2026-02-28");
        $empty->assertStatus(200);
        $this->assertSame([], $empty->json('result.events'));
        $this->assertSame([], $empty->json('result.grouped'));

        // no range: every event in its group, as before
        $all = $as()->getJson("{$url}?group_by=month");
        $all->assertStatus(200);
        $this->assertSame(['2026-01', '2026-03', '2026-05'], array_column($all->json('result.grouped'), 'period'));
        $this->assertCount(6, $this->groupedDays($all));
    }
}
