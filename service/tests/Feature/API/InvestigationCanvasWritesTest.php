<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Events\ConnectionAdded;
use NewSolari\Investigations\Events\ConnectionUpdated;
use NewSolari\Investigations\Events\DrawingRemoved;
use NewSolari\Investigations\Events\DrawingUpdated;
use NewSolari\Investigations\Events\NodeMoved;
use NewSolari\Investigations\Events\NodeUpdated;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationDrawing;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Changing a case's canvas - a node, a connection, a drawing - and deleting the case: a missing
 * case is not found, someone who may not change it is refused, a node / connection / drawing of
 * another case is not found through this one, bad values are refused, and an accepted change is
 * stored and sent to the others on the canvas.
 */
class InvestigationCanvasWritesTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private IdentityUser $outsider;

    private Investigation $case;

    private Investigation $otherCase;

    /** @var array<string, InvestigationNode> */
    private array $nodes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'inv-writes-p1', 'name' => 'P1', 'description' => 't']);
        $permissions = [];
        foreach (['read', 'update', 'delete'] as $action) {
            $permissions[] = Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]);
        }
        foreach (['owner', 'outsider'] as $role) {
            $this->{$role} = IdentityUser::create([
                'record_id' => "inv-writes-{$role}", 'partition_id' => $this->partition->record_id, 'username' => "invwrites{$role}",
                'email' => "invwrites{$role}@example.com", 'password_hash' => 'password', 'is_active' => true,
            ]);
            foreach ($permissions as $permission) {
                $this->{$role}->assignPermission($permission);
            }
        }

        $case = fn (string $id): Investigation => Investigation::create([
            'record_id' => $id, 'title' => 'Case '.$id, 'case_number' => 'CASE-'.strtoupper($id),
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        $this->case = $case('inv-writes-case');
        $this->otherCase = $case('inv-writes-other');
        foreach (['a' => $this->case, 'b' => $this->case, 'other' => $this->otherCase] as $name => $on) {
            $this->nodes[$name] = InvestigationNode::create([
                'investigation_id' => $on->record_id, 'entity_type' => 'event', 'entity_id' => $this->ownEvent("event-writes-{$name}", $this->owner),
                'x' => 10, 'y' => 20, 'partition_id' => $this->partition->record_id,
            ]);
        }
    }

    private function as(IdentityUser $user)
    {
        return $this->authenticateAs($user, $this->partition->record_id);
    }

    private function base(?Investigation $case = null): string
    {
        return '/api/investigations/'.($case ?? $this->case)->record_id;
    }

    private function connection(Investigation $on, InvestigationNode $from, InvestigationNode $to): InvestigationConnection
    {
        return InvestigationConnection::create([
            'investigation_id' => $on->record_id, 'from_node_id' => $from->record_id, 'to_node_id' => $to->record_id,
            'partition_id' => $this->partition->record_id, 'color' => '#ff0000', 'weight' => 3, 'notes' => 'kept',
        ]);
    }

    private function drawing(Investigation $on): InvestigationDrawing
    {
        return InvestigationDrawing::create([
            'investigation_id' => $on->record_id, 'tool' => InvestigationDrawing::TOOL_PENCIL,
            'points' => [['x' => 10, 'y' => 20], ['x' => 30, 'y' => 40]], 'color' => '#ff0000', 'size' => 3.5,
            'partition_id' => $this->partition->record_id,
        ]);
    }

    /**
     * The refusals every canvas write shares: [method, path under the case, body].
     *
     * @param  array<string, mixed>  $body
     */
    private function assertRefusals(string $method, string $path, array $body): void
    {
        $this->as($this->owner)->json($method, '/api/investigations/inv-writes-nope'.$path, $body)
            ->assertStatus(404)->assertJsonPath('result', 'Investigation not found');
        $this->as($this->outsider)->json($method, $this->base().$path, $body)
            ->assertStatus(403)->assertJsonPath('result', 'Permission denied');
    }

    #[Test]
    public function test_a_node_change_is_checked_stored_and_sent_as_a_move_or_an_update(): void
    {
        Event::fake([NodeMoved::class, NodeUpdated::class]);
        $node = $this->nodes['a'];
        $this->assertRefusals('PUT', "/nodes/{$node->record_id}", ['x' => 50]);
        $this->as($this->owner)->putJson($this->base()."/nodes/{$this->nodes['other']->record_id}", ['x' => 50])
            ->assertStatus(404)->assertJsonPath('result', 'Node not found');
        $this->as($this->owner)->putJson($this->base()."/nodes/{$node->record_id}", ['width' => 10])->assertStatus(422);
        Event::assertNothingDispatched();
        $this->assertEquals([10, 20], [$node->fresh()->x, $node->fresh()->y]);

        $this->as($this->owner)->putJson($this->base()."/nodes/{$node->record_id}", ['x' => 50, 'y' => 60])
            ->assertOk()->assertJsonPath('result.node.record_id', $node->record_id);
        $this->assertEquals([50, 60], [$node->fresh()->x, $node->fresh()->y]);
        Event::assertDispatchedTimes(NodeMoved::class, 1);
        Event::assertNotDispatched(NodeUpdated::class);

        $this->as($this->owner)->putJson($this->base()."/nodes/{$node->record_id}", ['z_index' => 4])->assertOk();
        $this->as($this->owner)->putJson($this->base()."/nodes/{$node->record_id}", ['x' => 70, 'notes' => 'met at the mill'])->assertOk();
        $this->assertSame('met at the mill', $node->fresh()->notes);
        $this->assertEquals(70, $node->fresh()->x);
        Event::assertDispatchedTimes(NodeMoved::class, 1); // neither a z-order change nor a note is a move
        Event::assertDispatchedTimes(NodeUpdated::class, 2);
    }

    #[Test]
    public function test_a_new_connection_needs_two_different_nodes_of_this_case(): void
    {
        Event::fake([ConnectionAdded::class]);
        [$a, $b, $other] = [$this->nodes['a'], $this->nodes['b'], $this->nodes['other']];
        $this->assertRefusals('POST', '/connections', ['from_node_id' => $a->record_id, 'to_node_id' => $b->record_id]);
        foreach ([
            'Source node not found in this investigation' => [$other->record_id, $b->record_id],
            'Target node not found in this investigation' => [$a->record_id, $other->record_id],
            'Cannot connect a node to itself' => [$a->record_id, $a->record_id],
        ] as $answer => [$from, $to]) {
            $this->as($this->owner)->postJson($this->base().'/connections', ['from_node_id' => $from, 'to_node_id' => $to])
                ->assertStatus(400)->assertJsonPath('result', $answer);
        }
        $this->as($this->owner)->postJson($this->base().'/connections', ['from_node_id' => $a->record_id, 'to_node_id' => $b->record_id, 'color' => 'red'])
            ->assertStatus(422)->assertJsonPath('result', 'Validation failed');
        $this->assertSame(0, InvestigationConnection::count());
        Event::assertNothingDispatched();

        $this->as($this->owner)->postJson($this->base().'/connections', [
            'from_node_id' => $a->record_id, 'to_node_id' => $b->record_id, 'relationship_label' => 'paid', 'weight' => 7,
        ])->assertStatus(201)->assertJsonPath('result.connection.relationship_label', 'paid');
        $stored = InvestigationConnection::sole();
        $this->assertSame([$this->case->record_id, $this->partition->record_id, $a->record_id, $b->record_id, 7],
            [$stored->investigation_id, $stored->partition_id, $stored->from_node_id, $stored->to_node_id, (int) $stored->weight]);
        Event::assertDispatchedTimes(ConnectionAdded::class, 1);
    }

    #[Test]
    public function test_a_connection_change_is_checked_and_stores_only_what_was_sent(): void
    {
        Event::fake([ConnectionUpdated::class]);
        $connection = $this->connection($this->case, $this->nodes['a'], $this->nodes['b']);
        $foreign = $this->connection($this->otherCase, $this->nodes['other'], $this->nodes['other']);
        $this->assertRefusals('PUT', "/connections/{$connection->record_id}", ['weight' => 5]);
        $this->as($this->owner)->putJson($this->base()."/connections/{$foreign->record_id}", ['weight' => 5])
            ->assertStatus(404)->assertJsonPath('result', 'Connection not found');
        $this->as($this->owner)->putJson($this->base()."/connections/{$connection->record_id}", ['weight' => 11])
            ->assertStatus(422)->assertJsonPath('result', 'Validation failed');
        Event::assertNothingDispatched();

        $this->as($this->owner)->putJson($this->base()."/connections/{$connection->record_id}", ['weight' => 5, 'sentiment' => 'negative'])
            ->assertOk()->assertJsonPath('result.connection.sentiment', 'negative');
        $fresh = $connection->fresh();
        $this->assertSame([5, 'negative', 'kept', '#ff0000'], [(int) $fresh->weight, $fresh->sentiment, $fresh->notes, $fresh->color]);
        $this->assertSame(3, (int) $foreign->fresh()->weight);
        Event::assertDispatchedTimes(ConnectionUpdated::class, 1);
    }

    #[Test]
    public function test_a_drawing_change_or_removal_is_checked_stored_and_sent(): void
    {
        Event::fake([DrawingUpdated::class, DrawingRemoved::class]);
        $drawing = $this->drawing($this->case);
        $foreign = $this->drawing($this->otherCase);
        $this->assertRefusals('PUT', "/drawings/{$drawing->record_id}", ['color' => '#00ff00']);
        $this->assertRefusals('DELETE', "/drawings/{$drawing->record_id}", []);
        foreach (['PUT', 'DELETE'] as $method) {
            $this->as($this->owner)->json($method, $this->base()."/drawings/{$foreign->record_id}", ['color' => '#00ff00'])
                ->assertStatus(404)->assertJsonPath('result', 'Drawing not found');
        }
        $this->as($this->owner)->putJson($this->base()."/drawings/{$drawing->record_id}", ['size' => 99])
            ->assertStatus(422)->assertJsonPath('result', 'Validation failed');
        Event::assertNothingDispatched();

        $this->as($this->owner)->putJson($this->base()."/drawings/{$drawing->record_id}", ['color' => '#00ff00'])
            ->assertOk()->assertJsonPath('result.drawing.color', '#00ff00');
        $this->assertSame(['#00ff00', 3.5], [$drawing->fresh()->color, (float) $drawing->fresh()->size]);
        Event::assertDispatchedTimes(DrawingUpdated::class, 1);

        $this->as($this->owner)->deleteJson($this->base()."/drawings/{$drawing->record_id}")->assertOk();
        $this->assertNull(InvestigationDrawing::find($drawing->record_id));
        $this->assertSame($this->owner->record_id, \Illuminate\Support\Facades\DB::table('investigation_drawings')->where('record_id', $drawing->record_id)->value('deleted_by'));
        $this->assertNotNull(InvestigationDrawing::find($foreign->record_id));
        Event::assertDispatchedTimes(DrawingRemoved::class, 1);
    }

    #[Test]
    public function test_a_case_is_deleted_only_by_someone_who_may_delete_it(): void
    {
        $this->as($this->owner)->deleteJson('/api/investigations/inv-writes-nope')
            ->assertStatus(404)->assertJsonPath('result', 'Investigation not found');
        $this->as($this->outsider)->deleteJson($this->base())
            ->assertStatus(403)->assertJsonPath('result', 'Permission denied');
        $this->assertNotNull(Investigation::find($this->case->record_id));

        $this->as($this->owner)->deleteJson($this->base())
            ->assertOk()->assertJsonPath('result.deleted_id', $this->case->record_id);
        $this->assertNull(Investigation::find($this->case->record_id));
        $this->assertNotNull(Investigation::find($this->otherCase->record_id));
    }
}
