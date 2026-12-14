<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event as LaravelEvent;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Events\ConnectionRemoved;
use NewSolari\Investigations\Events\NodeAdded;
use NewSolari\Investigations\Events\NodeMoved;
use NewSolari\Investigations\Events\NodeRemoved;
use NewSolari\Investigations\Events\NodeUpdated;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * One node at a time: adding (POST /{id}/nodes), changing (PUT /{id}/nodes/{nodeId}) and removing
 * (DELETE /{id}/nodes/{nodeId}).
 *
 * Adding needs the record's type and id, both text (400 when either is missing, 422 naming the field
 * otherwise); a record already on the canvas is refused (409) and its node left alone; a removed
 * node comes back where the request places it, keeping what it does not send, unless a 'restoring'
 * listener refuses (500, the node stays removed). Changing refuses a position off the canvas by
 * field, nothing changed; a move along one axis is announced as a move. Removing announces the node
 * and exactly the connections that went with it.
 */
class InvestigationNodeActionsAnswersTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-node-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-node-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invnodeowner',
            'email' => 'invnodeowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-node-case', 'title' => 'Case', 'case_number' => 'CASE-NODE-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    #[Test]
    public function test_a_node_needs_its_records_type_and_id_both_as_text(): void
    {
        $event = $this->event('Harbour meeting');

        $this->assertSame(['value' => false, 'result' => 'entity_type and entity_id are required', 'code' => 400],
            $this->add(['entity_type' => 'event'])->assertStatus(400)->json());
        $this->assertSame(['value' => false, 'result' => 'Validation failed', 'code' => 422, 'errors' => [
            'entity_type' => ['The entity type field must be a string.'],
        ]], $this->add(['entity_type' => ['event'], 'entity_id' => $event->record_id])->assertStatus(422)->json());
        $this->assertSame(['value' => false, 'result' => 'Validation failed', 'code' => 422, 'errors' => [
            'entity_id' => ['The entity id field must not be greater than 36 characters.'],
        ]], $this->add(['entity_type' => 'event', 'entity_id' => str_repeat('a', 37)])->assertStatus(422)->json());
        $this->assertSame(0, InvestigationNode::withoutGlobalScope('notDeleted')->count());
    }

    #[Test]
    public function test_a_new_node_is_added_and_announced_once(): void
    {
        LaravelEvent::fake([NodeAdded::class]);
        $event = $this->event('Harbour meeting');

        $response = $this->add(['entity_type' => 'event', 'entity_id' => $event->record_id, 'x' => 10, 'y' => 20]);

        $response->assertStatus(201);
        $this->assertSame([false, 'Node added successfully', $event->record_id], [
            $response->json('result.restored'), $response->json('result.message'), $response->json('result.node.entity_id'),
        ]);
        $announced = [];
        LaravelEvent::assertDispatched(NodeAdded::class, function (NodeAdded $added) use (&$announced): bool {
            $announced[] = [$added->node->entity_id, $added->user->getRecordId()];

            return true;
        });
        $this->assertSame([[$event->record_id, $this->owner->record_id]], $announced);
    }

    #[Test]
    public function test_a_record_already_on_the_canvas_is_refused_and_its_node_left_alone(): void
    {
        $event = $this->event('Harbour meeting');
        $node = $this->node($event, 100, 100);

        $response = $this->add(['entity_type' => 'event', 'entity_id' => $event->record_id, 'x' => 500, 'y' => 600]);

        $this->assertSame(['value' => false, 'result' => 'Entity already on canvas', 'code' => 409], $response->assertStatus(409)->json());
        $this->assertSame([100.0, 100.0, false], $this->placed($node->record_id));
        $this->assertSame(1, InvestigationNode::withoutGlobalScope('notDeleted')->count());
    }

    #[Test]
    public function test_a_removed_node_comes_back_where_the_request_places_it_keeping_what_it_does_not_send(): void
    {
        LaravelEvent::fake([NodeAdded::class]);
        $event = $this->event('Harbour meeting');
        $node = $this->node($event, 100, 100, 250, 120);
        $node->delete();

        $response = $this->add(['entity_type' => 'event', 'entity_id' => $event->record_id, 'x' => 300, 'width' => 320]);

        $response->assertStatus(201);
        $this->assertSame([true, 'Node restored successfully', $node->record_id], [
            $response->json('result.restored'), $response->json('result.message'), $response->json('result.node.record_id'),
        ]);
        $back = InvestigationNode::findOrFail($node->record_id);
        $this->assertSame([300.0, 100.0, 320.0, 120.0, false], [(float) $back->x, (float) $back->y, (float) $back->width, (float) $back->height, (bool) $back->deleted]);
        LaravelEvent::assertDispatchedTimes(NodeAdded::class, 1);
    }

    #[Test]
    public function test_a_restore_a_listener_refuses_is_a_500_and_the_node_stays_removed(): void
    {
        LaravelEvent::fake([NodeAdded::class]);
        $event = $this->event('Harbour meeting');
        $node = $this->node($event, 100, 100);
        $node->delete();
        InvestigationNode::restoring(static fn (): bool => false);

        $response = $this->add(['entity_type' => 'event', 'entity_id' => $event->record_id, 'x' => 300, 'y' => 300]);

        $this->assertSame(['value' => false, 'result' => 'Failed to add node', 'code' => 500], $response->assertStatus(500)->json());
        $this->assertSame([100.0, 100.0, true], $this->placed($node->record_id));
        LaravelEvent::assertNotDispatched(NodeAdded::class);
    }

    #[Test]
    public function test_a_change_that_moves_a_node_off_the_canvas_is_refused_by_field_and_nothing_changes(): void
    {
        LaravelEvent::fake([NodeMoved::class, NodeUpdated::class]);
        $node = $this->node($this->event('Harbour meeting'), 100, 100);

        foreach (['x' => 100001, 'y' => -100001] as $axis => $value) {
            $response = $this->change($node->record_id, [$axis => $value]);
            $this->assertSame(['value' => false, 'result' => 'Validation failed', 'code' => 422, 'errors' => [
                $axis => ["The {$axis} field must be between -100000 and 100000."],
            ]], $response->assertStatus(422)->json(), $axis);
        }

        $this->assertSame([100.0, 100.0, false], $this->placed($node->record_id));
        LaravelEvent::assertNotDispatched(NodeMoved::class);
        LaravelEvent::assertNotDispatched(NodeUpdated::class);
    }

    #[Test]
    public function test_a_move_along_one_axis_is_announced_as_a_move(): void
    {
        LaravelEvent::fake([NodeMoved::class, NodeUpdated::class]);
        $node = $this->node($this->event('Harbour meeting'), 100, 100);

        $this->change($node->record_id, ['x' => 250])->assertOk();

        $this->assertSame([250.0, 100.0, false], $this->placed($node->record_id));
        LaravelEvent::assertDispatchedTimes(NodeMoved::class, 1);
        LaravelEvent::assertNotDispatched(NodeUpdated::class);
    }

    #[Test]
    public function test_removing_a_node_announces_it_and_exactly_the_connections_that_went_with_it(): void
    {
        LaravelEvent::fake([NodeRemoved::class, ConnectionRemoved::class]);
        $a = $this->node($this->event('Alpha'), 100, 100);
        $b = $this->node($this->event('Beta'), 300, 100);
        $c = $this->node($this->event('Gamma'), 500, 100);
        $this->connection('conn-ab', $a, $b);
        $this->connection('conn-ca', $c, $a);
        $this->connection('conn-bc', $b, $c);

        $response = $this->authenticateAs($this->owner, $this->partition->record_id)
            ->deleteJson("/api/investigations/{$this->investigation->record_id}/nodes/{$a->record_id}");

        $response->assertOk();
        $this->assertSame(['message' => 'Node removed successfully'], $response->json('result'));
        $removed = [];
        LaravelEvent::assertDispatched(NodeRemoved::class, function (NodeRemoved $event) use (&$removed): bool {
            $removed[] = [$event->nodeId, $event->investigationId, $event->user->getRecordId()];

            return true;
        });
        $this->assertSame([[$a->record_id, $this->investigation->record_id, $this->owner->record_id]], $removed);
        $gone = [];
        LaravelEvent::assertDispatched(ConnectionRemoved::class, function (ConnectionRemoved $event) use (&$gone): bool {
            $gone[] = [$event->connectionId, $event->investigationId, $event->user->getRecordId()];

            return true;
        });
        sort($gone);
        $this->assertSame([
            ['conn-ab', $this->investigation->record_id, $this->owner->record_id],
            ['conn-ca', $this->investigation->record_id, $this->owner->record_id],
        ], $gone);
    }

    private function event(string $title): Event
    {
        return Event::create([
            'title' => $title, 'description' => 'x', 'start_date' => '2026-01-01', 'end_date' => '2026-01-01',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    private function node(Event $event, float $x, float $y, ?float $width = null, ?float $height = null): InvestigationNode
    {
        return InvestigationNode::create(array_filter([
            'investigation_id' => $this->investigation->record_id, 'entity_type' => 'event', 'entity_id' => $event->record_id,
            'x' => $x, 'y' => $y, 'width' => $width, 'height' => $height, 'partition_id' => $this->partition->record_id,
        ], static fn (mixed $value): bool => $value !== null));
    }

    private function connection(string $id, InvestigationNode $from, InvestigationNode $to): void
    {
        InvestigationConnection::create([
            'record_id' => $id, 'investigation_id' => $this->investigation->record_id, 'from_node_id' => $from->record_id,
            'to_node_id' => $to->record_id, 'partition_id' => $this->partition->record_id,
        ]);
    }

    /** @return array{float, float, bool} the node's stored x, y and whether it is removed */
    private function placed(string $nodeId): array
    {
        $node = InvestigationNode::withoutGlobalScope('notDeleted')->findOrFail($nodeId);

        return [(float) $node->x, (float) $node->y, (bool) $node->deleted];
    }

    /** @param array<string, mixed> $body */
    private function add(array $body): TestResponse
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id)
            ->postJson("/api/investigations/{$this->investigation->record_id}/nodes", $body);
    }

    /** @param array<string, mixed> $body */
    private function change(string $nodeId, array $body): TestResponse
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id)
            ->putJson("/api/investigations/{$this->investigation->record_id}/nodes/{$nodeId}", $body);
    }
}
