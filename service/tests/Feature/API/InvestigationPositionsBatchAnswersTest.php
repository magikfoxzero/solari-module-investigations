<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as LaravelEvent;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Events\NodeMoved;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The positions batch (PUT /{id}/nodes/positions):
 * - every malformed entry and field is named in one 422 (an entry that is not an object, a node id that
 *   is not text, an x or y that is not a number, a z-index that is not a number, a position off the
 *   canvas), and nothing moves;
 * - a valid batch moves each node (x and y as numbers), sets a z-index of 0..10000 as a whole number and
 *   keeps the node's z-index for one outside that range or none, announces each moved node (NodeMoved)
 *   and answers how many it moved; a batch of 500 is taken.
 */
class InvestigationPositionsBatchAnswersTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-posb-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-posb-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invposbowner',
            'email' => 'invposbowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-posb-investigation', 'title' => 'Case', 'case_number' => 'CASE-POSB-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    #[Test]
    public function test_every_malformed_entry_and_field_is_named_and_nothing_moves(): void
    {
        $node = $this->node(1);

        $response = $this->positions([
            'junk',
            ['node_id' => ['a'], 'x' => 'abc', 'y' => 5, 'z_index' => 'high'],
            ['node_id' => $node->record_id, 'x' => 1, 'y' => 2],
            ['node_id' => $node->record_id, 'x' => 200000, 'y' => 0],
            ['node_id' => $node->record_id, 'y' => 'n/a'],
        ]);

        $this->assertSame(['value' => false, 'result' => 'Validation failed', 'code' => 422, 'errors' => [
            'positions.0' => ['A position must be an object with a node_id, an x and a y.'],
            'positions.1.node_id' => ['The node_id of a position must be text.'],
            'positions.1.x' => ['The x of a position must be a number.'],
            'positions.1.z_index' => ['The z_index of a position must be a number.'],
            'positions.3' => ['The x and y of a node must be between -100000 and 100000.'],
            'positions.4.x' => ['The x of a position must be a number.'],
            'positions.4.y' => ['The y of a position must be a number.'],
        ]], $response->json());
        $response->assertStatus(422);
        $this->assertSame([100.0, 100.0], [$node->fresh()?->x, $node->fresh()?->y], 'not moved');
    }

    #[Test]
    public function test_each_node_moves_with_a_z_index_kept_in_its_range_and_is_announced(): void
    {
        LaravelEvent::fake([NodeMoved::class]);
        $nodes = array_map(fn (int $i): InvestigationNode => $this->node($i), range(1, 7));

        $response = $this->positions([
            ['node_id' => $nodes[0]->record_id, 'x' => '12.5', 'y' => -3, 'z_index' => 0],
            ['node_id' => $nodes[1]->record_id, 'x' => 1, 'y' => 1, 'z_index' => 10000],
            ['node_id' => $nodes[2]->record_id, 'x' => 2, 'y' => 2, 'z_index' => 20000],
            ['node_id' => $nodes[3]->record_id, 'x' => 3, 'y' => 3, 'z_index' => -1],
            ['node_id' => $nodes[4]->record_id, 'x' => 4, 'y' => 4, 'z_index' => '7.9'],
            ['node_id' => $nodes[5]->record_id, 'x' => 5, 'y' => 5, 'z_index' => 6],
            ['node_id' => $nodes[6]->record_id, 'x' => 6, 'y' => 6],
        ]);

        $response->assertStatus(200);
        $this->assertSame(['message' => 'Node positions updated successfully', 'updated_count' => 7], $response->json('result'));
        $stored = [];
        foreach ($nodes as $i => $node) {
            $row = DB::table('investigation_nodes')->where('record_id', $node->record_id)->first();
            $this->assertNotNull($row);
            $stored[$i] = [(float) $row->x, (float) $row->y, $row->z_index];
        }
        // the z-index as the column holds it (a fraction would read as a whole number through the model)
        $this->assertEquals([[12.5, -3.0, 0], [1.0, 1.0, 10000], [2.0, 2.0, 5], [3.0, 3.0, 5], [4.0, 4.0, 7], [5.0, 5.0, 6], [6.0, 6.0, 5]], $stored);
        $this->assertFalse(is_float($stored[4][2]), 'no fraction stored');

        $moved = [];
        LaravelEvent::assertDispatched(NodeMoved::class, function (NodeMoved $event) use (&$moved): bool {
            $moved[] = $event->node->record_id;

            return true;
        });
        $expected = array_map(static fn (InvestigationNode $n): string => $n->record_id, $nodes);
        sort($expected);
        sort($moved);
        $this->assertSame($expected, $moved);
    }

    #[Test]
    public function test_a_batch_of_500_positions_is_taken(): void
    {
        $node = $this->node(1);

        $this->positions(array_fill(0, 500, ['node_id' => $node->record_id, 'x' => 7, 'y' => 8]))
            ->assertStatus(200)->assertJsonPath('result.updated_count', 500);
        $this->assertSame([7.0, 8.0], [$node->fresh()?->x, $node->fresh()?->y]);
    }

    private function node(int $i): InvestigationNode
    {
        $event = Event::create([
            'title' => "Event {$i}", 'description' => 'x', 'start_date' => '2026-01-01', 'end_date' => '2026-01-01',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);

        return InvestigationNode::create([
            'investigation_id' => $this->investigation->record_id, 'entity_type' => 'event', 'entity_id' => $event->record_id,
            'x' => 100, 'y' => 100, 'z_index' => 5, 'partition_id' => $this->partition->record_id,
        ]);
    }

    /** @param list<mixed> $positions */
    private function positions(array $positions): TestResponse
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id)
            ->putJson("/api/investigations/{$this->investigation->record_id}/nodes/positions", ['positions' => $positions]);
    }
}
