<?php

namespace Tests\Unit\Events;

use Carbon\Carbon;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\Events\CanvasStateUpdated;
use NewSolari\Investigations\Events\ConnectionAdded;
use NewSolari\Investigations\Events\ConnectionRemoved;
use NewSolari\Investigations\Events\ConnectionUpdated;
use NewSolari\Investigations\Events\DrawingAdded;
use NewSolari\Investigations\Events\DrawingRemoved;
use NewSolari\Investigations\Events\DrawingUpdated;
use NewSolari\Investigations\Events\NodeAdded;
use NewSolari\Investigations\Events\NodeMoved;
use NewSolari\Investigations\Events\NodeRemoved;
use NewSolari\Investigations\Events\NodeUpdated;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationDrawing;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What a canvas subscriber receives, exactly: each canvas event's payload (its keys, its values and
 * their types: positions, sizes and thicknesses as floats, also when the model holds them as
 * decimal text, and a node created without a position at the column's 0), on the investigation's
 * canvas channel, with who did it and when.
 */
class CanvasEventPayloadsTest extends TestCase
{
    use RefreshDatabase;

    private IdentityUser $user;

    private Investigation $investigation;

    /** @var array{record_id: string, username: string} */
    private array $who;

    private string $now;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-12 10:00:00');
        $this->now = now()->toISOString();

        $partition = IdentityPartition::create(['record_id' => 'canvas-payload-p1', 'name' => 'P1', 'description' => 't']);
        $this->user = IdentityUser::create([
            'record_id' => 'canvas-payload-user', 'username' => 'canvaspayload', 'email' => 'canvaspayload@example.com',
            'password_hash' => 'password', 'partition_id' => $partition->record_id, 'is_active' => true,
        ]);
        $this->who = ['record_id' => 'canvas-payload-user', 'username' => 'canvaspayload'];
        $this->investigation = Investigation::create([
            'record_id' => 'canvas-payload-case', 'title' => 'Case', 'case_number' => 'CASE-PAYLOAD',
            'partition_id' => $partition->record_id, 'created_by' => $this->user->record_id, 'is_public' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function test_node_events_carry_the_node_as_stored_and_who_moved_it(): void
    {
        // no position sent: the columns' default, 0
        $node = InvestigationNode::create([
            'investigation_id' => $this->investigation->record_id, 'entity_type' => 'person', 'entity_id' => 'person-1',
            'width' => 180, 'height' => 80, 'z_index' => 1, 'partition_id' => $this->investigation->partition_id,
        ]);
        $expected = [
            'node' => [
                'record_id' => $node->record_id, 'investigation_id' => 'canvas-payload-case', 'entity_type' => 'person',
                'entity_id' => 'person-1', 'x' => 0.0, 'y' => 0.0, 'width' => 180.0, 'height' => 80.0, 'z_index' => 1,
            ],
            'user' => $this->who,
            'timestamp' => $this->now,
        ];
        $this->assertPayload($expected, new NodeAdded($node, $this->user));
        $this->assertPayload($expected, new NodeUpdated($node, $this->user));
        $this->assertPayload([
            'node_id' => $node->record_id, 'investigation_id' => 'canvas-payload-case', 'x' => 0.0, 'y' => 0.0, 'z_index' => 1,
            'user' => $this->who, 'timestamp' => $this->now,
        ], new NodeMoved($node, $this->user));
        $this->assertPayload([
            'node_id' => $node->record_id, 'investigation_id' => 'canvas-payload-case', 'user' => $this->who, 'timestamp' => $this->now,
        ], new NodeRemoved($node->record_id, 'canvas-payload-case', $this->user));
    }

    #[Test]
    public function test_drawing_events_carry_the_drawing_with_float_sizes(): void
    {
        $drawing = InvestigationDrawing::create([
            'investigation_id' => $this->investigation->record_id, 'tool' => InvestigationDrawing::TOOL_PENCIL,
            'points' => [[0, 0], [50, 50]], 'color' => '#3b82f6', 'size' => 2, 'thickness' => 1.5,
            'line_style' => InvestigationDrawing::STYLE_SOLID, 'arrow_type' => 'one-way', 'text' => 'note', 'z_index' => 3,
            'partition_id' => $this->investigation->partition_id,
        ]);
        $expected = [
            'drawing' => [
                'record_id' => $drawing->record_id, 'investigation_id' => 'canvas-payload-case', 'tool' => InvestigationDrawing::TOOL_PENCIL,
                'points' => [[0, 0], [50, 50]], 'color' => '#3b82f6', 'size' => 2.0, 'thickness' => 1.5,
                'line_style' => InvestigationDrawing::STYLE_SOLID, 'arrow_type' => 'one-way', 'text' => 'note', 'z_index' => 3,
            ],
            'user' => $this->who,
            'timestamp' => $this->now,
        ];
        $this->assertPayload($expected, new DrawingAdded($drawing, $this->user));
        $this->assertPayload($expected, new DrawingUpdated($drawing, $this->user));
        $this->assertPayload([
            'drawing_id' => $drawing->record_id, 'investigation_id' => 'canvas-payload-case', 'user' => $this->who, 'timestamp' => $this->now,
        ], new DrawingRemoved($drawing->record_id, 'canvas-payload-case', $this->user));
    }

    #[Test]
    public function test_connection_and_canvas_events_carry_their_geometry_and_state(): void
    {
        $nodes = array_map(fn (string $id): InvestigationNode => InvestigationNode::create([
            'investigation_id' => $this->investigation->record_id, 'entity_type' => 'person', 'entity_id' => $id,
            'partition_id' => $this->investigation->partition_id,
        ]), ['person-a', 'person-b']);
        $connection = InvestigationConnection::create([
            'investigation_id' => $this->investigation->record_id, 'from_node_id' => $nodes[0]->record_id, 'to_node_id' => $nodes[1]->record_id,
            'from_side' => 'right', 'to_side' => 'left', 'style' => InvestigationConnection::STYLE_SOLID,
            'path_type' => InvestigationConnection::PATH_CURVED, 'color' => '#3b82f6', 'thickness' => 2.5,
            'arrow_type' => InvestigationConnection::ARROW_FORWARD, 'partition_id' => $this->investigation->partition_id,
        ]);
        $expected = [
            'connection' => [
                'record_id' => $connection->record_id, 'investigation_id' => 'canvas-payload-case',
                'from_node_id' => $nodes[0]->record_id, 'to_node_id' => $nodes[1]->record_id, 'from_side' => 'right', 'to_side' => 'left',
                'style' => InvestigationConnection::STYLE_SOLID, 'path_type' => InvestigationConnection::PATH_CURVED, 'color' => '#3b82f6',
                'thickness' => 2.5, 'arrow_type' => InvestigationConnection::ARROW_FORWARD,
            ],
            'user' => $this->who,
            'timestamp' => $this->now,
        ];
        $this->assertPayload($expected, new ConnectionAdded($connection, $this->user));
        $this->assertPayload($expected, new ConnectionUpdated($connection, $this->user));
        $this->assertPayload([
            'connection_id' => $connection->record_id, 'investigation_id' => 'canvas-payload-case', 'user' => $this->who, 'timestamp' => $this->now,
        ], new ConnectionRemoved($connection->record_id, 'canvas-payload-case', $this->user));

        $state = ['zoom' => 1.5, 'pan' => ['x' => 10, 'y' => -20]];
        $this->assertPayload([
            'investigation_id' => 'canvas-payload-case', 'canvas_state' => $state, 'user' => $this->who, 'timestamp' => $this->now,
        ], new CanvasStateUpdated($this->investigation, $this->user, $state));
    }

    /** @param array<string, mixed> $expected */
    private function assertPayload(array $expected, object $event): void
    {
        $this->assertTrue(method_exists($event, 'broadcastWith') && method_exists($event, 'broadcastOn'));
        $this->assertSame($expected, $event->broadcastWith(), $event::class);
        $channels = $event->broadcastOn();
        $this->assertCount(1, $channels, $event::class);
        $this->assertInstanceOf(PresenceChannel::class, $channels[0]);
        $this->assertSame('presence-investigation.canvas.canvas-payload-case', $channels[0]->name, $event::class);
    }
}
