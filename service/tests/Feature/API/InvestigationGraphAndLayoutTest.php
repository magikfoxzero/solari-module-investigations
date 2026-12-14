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
use NewSolari\Investigations\Events\NodeMoved;
use NewSolari\Investigations\InvestigationsPlugin;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationDrawing;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The canvas as a graph (GET /{id}/graph) and the layouts (POST /{id}/layout).
 *
 * The graph: every node with its type's look (visual_config; a type the canvas has no look for gets
 * the neutral one), the connections between nodes on this canvas only, as a list, each drawing with
 * its visual properties and bounds, the canvas state, and the counts of what it holds.
 *
 * A layout reads each node's stored position and size: freeform keeps every node where it is, and a
 * grid makes each column as wide as its widest node and each row as tall as its tallest. Each moved
 * node is announced (NodeMoved) and the layout becomes the case's default.
 */
class InvestigationGraphAndLayoutTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-graph-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-graph-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invgraphowner',
            'email' => 'invgraphowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = $this->investigation('inv-graph-case', 'CASE-GRAPH-001');
    }

    #[Test]
    public function test_the_graph_holds_each_node_with_its_look_the_connections_on_this_canvas_and_each_drawing(): void
    {
        $this->investigation->update(['canvas_state' => ['zoom' => 1.5, 'panX' => 10, 'panY' => -20]]);
        $harbour = $this->event('Harbour meeting');
        $ledger = $this->event('Ledger handover');
        $this->node('node-a', 'event', $harbour->record_id, 100, 100);
        $this->node('node-b', 'event', $ledger->record_id, 400, 100);
        $this->node('node-c', 'legacy_type', 'legacy-1', 700, 100);
        $elsewhere = $this->investigation('inv-graph-other', 'CASE-GRAPH-002');
        $this->node('node-z', 'event', $harbour->record_id, 0, 0, $elsewhere);
        $this->connection('conn-a', 'node-a', 'node-z'); // its far end is on another canvas
        $this->connection('conn-b', 'node-a', 'node-b');
        InvestigationDrawing::create([
            'record_id' => 'drawing-a', 'investigation_id' => $this->investigation->record_id, 'tool' => 'line',
            'points' => [['x' => 10, 'y' => 20], ['x' => 50, 'y' => 80]], 'color' => '#ff0000', 'size' => 3, 'z_index' => 2,
            'partition_id' => $this->partition->record_id,
        ]);

        $response = $this->as()->getJson("/api/investigations/{$this->investigation->record_id}/graph");

        $response->assertOk();
        $this->assertSame(['nodes', 'connections', 'drawings', 'canvas_state', 'bounds', 'counts'], array_keys((array) $response->json('result')));
        $this->assertSame(['nodes' => 3, 'connections' => 1, 'drawings' => 1], $response->json('result.counts'));
        $this->assertEquals(['zoom' => 1.5, 'panX' => 10, 'panY' => -20], $response->json('result.canvas_state'));

        $connections = (array) $response->json('result.connections');
        $this->assertSame([0], array_keys($connections), 'a list');
        $this->assertSame(['conn-b', 'node-a', 'node-b'], [$connections[0]['record_id'] ?? null, $connections[0]['from_node_id'] ?? null, $connections[0]['to_node_id'] ?? null]);

        $eventLook = (new InvestigationsPlugin())->getEntityVisualConfig()['event'];
        $looks = [];
        foreach ((array) $response->json('result.nodes') as $node) {
            $this->assertArrayHasKey('record_id', $node);
            $looks[$node['record_id']] = [$node['entity_type'] ?? null, $node['visual_config'] ?? null];
        }
        ksort($looks);
        $this->assertSame([
            'node-a' => ['event', $eventLook],
            'node-b' => ['event', $eventLook],
            'node-c' => ['legacy_type', ['icon' => 'help-circle', 'color' => '#6b7280', 'backgroundColor' => '#f3f4f6', 'borderColor' => '#d1d5db']],
        ], $looks);

        $drawing = InvestigationDrawing::findOrFail('drawing-a');
        $drawn = (array) $response->json('result.drawings.0');
        $this->assertSame(['drawing-a', 'line'], [$drawn['record_id'] ?? null, $drawn['tool'] ?? null]);
        $this->assertArrayHasKey('visual_properties', $drawn);
        $this->assertArrayHasKey('bounds', $drawn);
        $this->assertEquals($drawing->visual_properties, $drawn['visual_properties']);
        $this->assertSame('#ff0000', $drawn['visual_properties']['color'] ?? null);
        $this->assertNotNull($drawing->bounds);
        $this->assertEquals($drawing->bounds, $drawn['bounds']);
    }

    #[Test]
    public function test_the_freeform_layout_keeps_every_node_where_it_is(): void
    {
        LaravelEvent::fake([NodeMoved::class]);
        $this->node('node-a', 'note', 'note-1', 123.5, -40);
        $this->node('node-b', 'note', 'note-2', 300, 250);

        $response = $this->layout(['layout_type' => 'freeform']);

        $response->assertOk();
        $this->assertEquals(['node-a' => ['x' => 123.5, 'y' => -40], 'node-b' => ['x' => 300, 'y' => 250]], $response->json('result.layout.positions'));
        $this->assertSame(['freeform', 2], [$response->json('result.layout.layout_type'), $response->json('result.layout.node_count')]);
        $this->assertSame(['node-a' => [123.5, -40.0], 'node-b' => [300.0, 250.0]], $this->stored());
        $this->assertSame(['node-a', 'node-b'], $this->announced());
        $this->assertSame('freeform', $this->investigation->fresh()?->default_layout);
    }

    #[Test]
    public function test_a_grid_makes_each_column_as_wide_and_each_row_as_tall_as_its_largest_node(): void
    {
        LaravelEvent::fake([NodeMoved::class]);
        foreach (['node-a', 'node-b', 'node-c', 'node-d'] as $i => $id) {
            $this->node($id, 'note', "note-{$i}", 0, 0, null, 2000, 1500);
        }

        $response = $this->layout(['layout_type' => 'grid', 'padding' => 10, 'spacing' => 40]);

        $response->assertOk();
        $places = array_values($this->stored());
        sort($places);
        $this->assertSame([[10.0, 10.0], [10.0, 1550.0], [2050.0, 10.0], [2050.0, 1550.0]], $places);
        $answered = [];
        foreach ((array) $response->json('result.layout.positions') as $id => $position) {
            $answered[$id] = [(float) $position['x'], (float) $position['y']];
        }
        ksort($answered);
        $this->assertSame($this->stored(), $answered);
        $this->assertSame(['node-a', 'node-b', 'node-c', 'node-d'], $this->announced());
        $this->assertSame('grid', $this->investigation->fresh()?->default_layout);
    }

    private function investigation(string $id, string $number): Investigation
    {
        return Investigation::create([
            'record_id' => $id, 'title' => 'Case', 'case_number' => $number, 'default_layout' => 'radial',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    private function event(string $title): Event
    {
        return Event::create([
            'title' => $title, 'description' => 'x', 'start_date' => '2026-01-01', 'end_date' => '2026-01-01',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    private function node(string $id, string $type, string $entityId, float $x, float $y, ?Investigation $on = null, ?float $width = null, ?float $height = null): void
    {
        InvestigationNode::create(array_filter([
            'record_id' => $id, 'investigation_id' => ($on ?? $this->investigation)->record_id, 'entity_type' => $type, 'entity_id' => $entityId,
            'x' => $x, 'y' => $y, 'width' => $width, 'height' => $height, 'partition_id' => $this->partition->record_id,
        ], static fn (mixed $value): bool => $value !== null));
    }

    private function connection(string $id, string $from, string $to): void
    {
        InvestigationConnection::create([
            'record_id' => $id, 'investigation_id' => $this->investigation->record_id, 'from_node_id' => $from, 'to_node_id' => $to,
            'partition_id' => $this->partition->record_id,
        ]);
    }

    /** @return array<string, array{float, float}> each node of the case's canvas: its stored x and y, by id */
    private function stored(): array
    {
        $stored = [];
        foreach (InvestigationNode::where('investigation_id', $this->investigation->record_id)->get() as $node) {
            $stored[$node->record_id] = [(float) $node->x, (float) $node->y];
        }
        ksort($stored);

        return $stored;
    }

    /** @return list<string> the nodes announced as moved, by the owner, sorted */
    private function announced(): array
    {
        $announced = [];
        LaravelEvent::assertDispatched(NodeMoved::class, function (NodeMoved $event) use (&$announced): bool {
            $announced[] = $event->node->record_id;

            return $event->user->getRecordId() === $this->owner->record_id;
        });
        sort($announced);

        return $announced;
    }

    /** @param array<string, mixed> $body */
    private function layout(array $body): TestResponse
    {
        return $this->as()->postJson("/api/investigations/{$this->investigation->record_id}/layout", $body);
    }

    private function as(): static
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }
}
