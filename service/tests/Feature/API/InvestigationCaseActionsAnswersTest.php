<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event as LaravelEvent;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Events\CanvasStateUpdated;
use NewSolari\Investigations\Events\ConnectionRemoved;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The case's own actions and their answers: a case without a title is refused naming the field; the
 * export says how many cases it holds, its limit and when it was made; the statistics count the
 * caller's cases by status, priority and visibility, and their nodes and connections; a canvas
 * change is answered with the canvas state and announced with it (CanvasStateUpdated); a
 * connection's anchors change and a style it does not know is refused by field; a deleted
 * connection is announced (ConnectionRemoved); a deleted case is logged when asked and when done;
 * the search for a record's relationships needs its type and id as text; a timeline grouping must be
 * text.
 */
class InvestigationCaseActionsAnswersTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-act-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-act-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invactowner',
            'email' => 'invactowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'create', 'update', 'delete', 'export'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = $this->case('inv-act-case', 'CASE-ACT-001', 'open', 'high', false);
    }

    #[Test]
    public function test_a_case_without_a_title_is_refused_naming_the_field(): void
    {
        $this->assertSame(['value' => false, 'result' => 'Validation failed', 'code' => 422, 'errors' => [
            'title' => ['The title field is required.'],
        ]], $this->as()->postJson('/api/investigations', ['description' => 'no title'])->assertStatus(422)->json());
        $this->assertSame(1, Investigation::count());
    }

    #[Test]
    public function test_the_export_says_how_many_cases_it_holds_its_limit_and_when_it_was_made(): void
    {
        $this->freezeTime();
        $this->case('inv-act-second', 'CASE-ACT-002', 'closed', 'low', true);

        $response = $this->as()->getJson('/api/investigations/export');

        $response->assertOk();
        $this->assertSame(['investigations', 'count', 'limit', 'exported_at'], array_keys((array) $response->json('result')));
        $this->assertSame([2, 1000, now()->toIso8601String()], [$response->json('result.count'), $response->json('result.limit'), $response->json('result.exported_at')]);
        $this->assertCount(2, (array) $response->json('result.investigations'));
    }

    #[Test]
    public function test_the_statistics_count_the_callers_cases_and_their_canvas(): void
    {
        $this->case('inv-act-second', 'CASE-ACT-002', 'closed', 'low', true);
        $this->case('inv-act-third', 'CASE-ACT-003', 'in_progress', 'medium', false);
        $this->connection();

        $response = $this->as()->getJson('/api/investigations/stats');

        $response->assertOk();
        $statistics = (array) $response->json('result.statistics');
        $byPriority = (array) ($statistics['by_priority'] ?? []);
        ksort($byPriority);
        $statistics['by_priority'] = $byPriority;
        $this->assertSame([
            'total' => 3, 'total_investigations' => 3,
            'by_status' => ['open' => 1, 'active' => 2, 'in_progress' => 1, 'on_hold' => 0, 'closed' => 1, 'archived' => 0],
            'open_investigations' => 1, 'in_progress_investigations' => 1, 'on_hold_investigations' => 0,
            'closed_investigations' => 1, 'archived_investigations' => 0,
            'by_priority' => ['high' => 1, 'low' => 1, 'medium' => 1],
            'total_nodes' => 2, 'total_connections' => 1, 'public_investigations' => 1, 'private_investigations' => 2,
        ], $statistics);
    }

    #[Test]
    public function test_a_canvas_change_is_answered_and_announced_with_the_canvas_state(): void
    {
        LaravelEvent::fake([CanvasStateUpdated::class]);

        $response = $this->as()->putJson("/api/investigations/{$this->investigation->record_id}/canvas", ['zoom' => 1.5, 'panX' => 10, 'panY' => -20]);

        $response->assertOk();
        $this->assertSame(['canvas_state', 'message'], array_keys((array) $response->json('result')));
        $this->assertEquals(['zoom' => 1.5, 'panX' => 10, 'panY' => -20], $response->json('result.canvas_state'));
        $this->assertSame('Canvas state updated successfully', $response->json('result.message'));
        $states = [];
        LaravelEvent::assertDispatched(CanvasStateUpdated::class, function (CanvasStateUpdated $event) use (&$states): bool {
            $states[] = $event->canvasState;

            return $event->user->getRecordId() === $this->owner->record_id;
        });
        $this->assertEquals([['zoom' => 1.5, 'panX' => 10, 'panY' => -20]], $states);
    }

    #[Test]
    public function test_a_connections_anchors_change_and_a_style_it_does_not_know_is_refused_by_field(): void
    {
        $connection = $this->connection();
        $url = "/api/investigations/{$this->investigation->record_id}/connections/{$connection->record_id}";

        $this->as()->putJson($url, ['from_side' => 'left', 'to_side' => 'right'])->assertOk();
        $this->assertSame(['left', 'right'], [$connection->fresh()?->from_side, $connection->fresh()?->to_side]);

        $this->assertSame(['value' => false, 'result' => 'Validation failed', 'code' => 422, 'errors' => [
            'style' => ['The selected style is invalid.'],
        ]], $this->as()->putJson($url, ['style' => 'wavy', 'from_side' => 'top'])->assertStatus(422)->json());
        $this->assertSame('left', $connection->fresh()?->from_side);
    }

    #[Test]
    public function test_a_deleted_connection_is_announced_and_answered(): void
    {
        LaravelEvent::fake([ConnectionRemoved::class]);
        $connection = $this->connection();

        $response = $this->as()->deleteJson("/api/investigations/{$this->investigation->record_id}/connections/{$connection->record_id}");

        $response->assertOk();
        $this->assertSame(['message' => 'Connection deleted successfully'], $response->json('result'));
        $this->assertNull(InvestigationConnection::find($connection->record_id));
        $removed = [];
        LaravelEvent::assertDispatched(ConnectionRemoved::class, function (ConnectionRemoved $event) use (&$removed): bool {
            $removed[] = [$event->connectionId, $event->investigationId, $event->user->getRecordId()];

            return true;
        });
        $this->assertSame([[$connection->record_id, $this->investigation->record_id, $this->owner->record_id]], $removed);
    }

    #[Test]
    public function test_a_deleted_case_is_logged_when_asked_and_when_done(): void
    {
        $logged = [];
        Log::listen(function (MessageLogged $message) use (&$logged): void {
            if (in_array($message->message, ['Investigation delete requested', 'Calling deleteContainerItem', 'Investigation deleted successfully'], true)) {
                $context = $message->context;
                unset($context['request_id']);
                $logged[] = [$message->level, $message->message, $context];
            }
        });
        $id = $this->investigation->record_id;

        $response = $this->as()->deleteJson("/api/investigations/{$id}");

        $response->assertOk();
        $this->assertSame(['message' => 'Investigation deleted successfully', 'deleted_id' => $id, 'code_version' => '2026-01-03-cascade-delete'], $response->json('result'));
        $this->assertSame([
            ['info', 'Investigation delete requested', ['investigation_id' => $id]],
            ['info', 'Calling deleteContainerItem', ['investigation_id' => $id, 'user_id' => $this->owner->record_id]],
            ['info', 'Investigation deleted successfully', ['investigation_id' => $id]],
        ], $logged);
    }

    #[Test]
    public function test_the_relationship_search_needs_the_records_type_and_id_as_text(): void
    {
        $event = $this->event('Harbour meeting');
        $url = "/api/investigations/{$this->investigation->record_id}/relationships/existing?";
        $required = ['value' => false, 'result' => 'entity_type and entity_id are required', 'code' => 400];

        foreach ([
            'type 0' => ['entity_type' => '0', 'entity_id' => $event->record_id],
            'id 0' => ['entity_type' => 'event', 'entity_id' => '0'],
            'type a list' => ['entity_type' => ['event'], 'entity_id' => $event->record_id],
        ] as $case => $query) {
            $this->assertSame($required, $this->as()->getJson($url.http_build_query($query))->assertStatus(400)->json(), $case);
        }
        $found = $this->as()->getJson($url.http_build_query(['entity_type' => 'event', 'entity_id' => $event->record_id]));
        $found->assertOk();
        $this->assertSame([[], 0], [$found->json('result.relationships'), $found->json('result.count')]);
    }

    #[Test]
    public function test_a_timeline_grouping_must_be_text(): void
    {
        $response = $this->as()->getJson("/api/investigations/{$this->investigation->record_id}/timeline?".http_build_query(['group_by' => ['day']]));

        $message = 'The group by field must be a string.';
        $this->assertSame(['value' => false, 'result' => $message, 'code' => 422, 'message' => $message, 'errors' => [
            'group_by' => [$message],
        ]], $response->assertStatus(422)->json());
    }

    private function case(string $id, string $number, string $status, string $priority, bool $public): Investigation
    {
        return Investigation::create([
            'record_id' => $id, 'title' => 'Case', 'case_number' => $number, 'status' => $status, 'priority' => $priority,
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => $public,
        ]);
    }

    private function event(string $title): Event
    {
        return Event::create([
            'title' => $title, 'description' => 'x', 'start_date' => '2026-01-01', 'end_date' => '2026-01-01',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    /** Two nodes on the case's canvas and a connection between them. */
    private function connection(): InvestigationConnection
    {
        $ends = [];
        foreach (['Alpha', 'Beta'] as $i => $title) {
            $ends[] = InvestigationNode::create([
                'investigation_id' => $this->investigation->record_id, 'entity_type' => 'event', 'entity_id' => $this->event($title)->record_id,
                'x' => 100 * $i, 'y' => 0, 'partition_id' => $this->partition->record_id,
            ]);
        }

        return InvestigationConnection::create([
            'investigation_id' => $this->investigation->record_id, 'from_node_id' => $ends[0]->record_id, 'to_node_id' => $ends[1]->record_id,
            'style' => 'solid', 'partition_id' => $this->partition->record_id,
        ]);
    }

    private function as(): static
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }
}
