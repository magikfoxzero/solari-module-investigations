<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use Tests\TestCase;

/**
 * Every position stored for a node is on the canvas, x and y within -100000..100000 (owner's answer
 * W4-20; INVEST-2, 2026-12-06; verification/coverage/investigations.md INVS-12). The column
 * (decimal(10,2)) would hold +-99,999,999.99; the range is the one create, restore and updateNode
 * already took, now kept by every route and layout:
 *
 *  - POST /{id}/layout stored positions past it (the timeline from about 334 default nodes, a
 *    hierarchical level from about 250, any layout with large spacing), and the routes then refused
 *    (updateNode) or skipped (the positions batch) those nodes' moves: now a layout that does not
 *    fit is a 422 with nothing moved, and the timeline's row wraps at the edge, so 200 nodes of any
 *    size fit;
 *  - PUT /{id}/nodes/positions skipped an entry outside the range silently (200, that node not
 *    moved): now a 422 naming the entry, nothing moved;
 *  - POST /{id}/nodes/bulk clamped a position outside it to the edge silently: now a 422 naming
 *    the entity, nothing created;
 *  - PUT /{id}/drawings/batch skipped a drawing with a point outside it silently (owner's answer,
 *    2026-12-06, round 2): now a 422 naming the drawing's point, nothing of the batch stored;
 *  - POST /{id}/ai/apply-mindmap placed its rows below the canvas's lowest node with no end: a 422
 *    with nothing made when its rows would pass the edge. It also started 250 below the lowest
 *    node's top, so a node taller than that was covered: now 150 below the lowest bottom edge.
 */
class InvestigationCanvasBoundsTest extends TestCase
{
    use RefreshDatabase;

    private const LIMIT = 100000.0;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['ratelimits.global.max_attempts' => 1000000, 'ratelimits.global.max_attempts_limit' => 1000000]);
        $this->partition = IdentityPartition::create(['record_id' => 'inv-canvas-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-canvas-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invcanvasowner',
            'email' => 'invcanvasowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->mayCreateRecords($this->owner);
        $this->investigation = Investigation::create([
            'record_id' => 'inv-canvas-investigation', 'title' => 'Case', 'case_number' => 'CASE-CANVAS-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
            'default_layout' => Investigation::LAYOUT_FREEFORM,
        ]);
    }

    private function as()
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }

    private function url(string $path): string
    {
        return "/api/investigations/{$this->investigation->record_id}{$path}";
    }

    private function event(string $title): Event
    {
        return Event::create([
            'title' => $title, 'description' => $title, 'start_date' => '2026-03-14', 'end_date' => '2026-03-14',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    /**
     * $count nodes of $width x $height at distinct positions, each linked to the one before when
     * $chain (a hierarchy one level per node).
     *
     * @return list<InvestigationNode>
     */
    private function nodes(int $count, float $width, float $height, bool $chain = false): array
    {
        $nodes = [];
        for ($i = 0; $i < $count; $i++) {
            $nodes[] = InvestigationNode::create([
                'investigation_id' => $this->investigation->record_id, 'entity_type' => 'event', 'entity_id' => (string) Str::uuid(),
                'x' => ($i % 40) * 10, 'y' => intdiv($i, 40) * 10, 'width' => $width, 'height' => $height,
                'partition_id' => $this->partition->record_id,
            ]);
            if ($chain && $i > 0) {
                DB::table('investigation_connections')->insert([
                    'record_id' => (string) Str::uuid(), 'investigation_id' => $this->investigation->record_id,
                    'from_node_id' => $nodes[$i - 1]->record_id, 'to_node_id' => $nodes[$i]->record_id,
                    'partition_id' => $this->partition->record_id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        return $nodes;
    }

    /** @return array<string, array{0: float, 1: float}> */
    private function stored(): array
    {
        return InvestigationNode::where('investigation_id', $this->investigation->record_id)->get()
            ->mapWithKeys(fn (InvestigationNode $n): array => [$n->record_id => [(float) $n->x, (float) $n->y]])->all();
    }

    private function assertAllOnCanvas(string $context): void
    {
        foreach ($this->stored() as $id => [$x, $y]) {
            $this->assertTrue(abs($x) <= self::LIMIT && abs($y) <= self::LIMIT, "{$context}: node {$id} stored at ({$x}, {$y}), off the canvas");
        }
    }

    /**
     * A hierarchy of 20 levels with the largest spacing needs 20 rows of 100 + 3 x 2000: past the
     * canvas's bottom edge. Refused (422, our own message), nothing moved, the default layout kept;
     * it stored y up to 115,950.
     */
    public function test_a_layout_that_does_not_fit_the_canvas_is_refused_with_nothing_moved(): void
    {
        $this->nodes(20, 200.0, 100.0, chain: true);
        $before = $this->stored();

        $response = $this->as()->postJson($this->url('/layout'), ['layout_type' => Investigation::LAYOUT_HIERARCHICAL, 'spacing' => 2000]);

        $response->assertStatus(422)->assertJsonPath('value', false)->assertJsonPath('result',
            'The hierarchical layout needs more room than the canvas has for these nodes (x and y from -100000 to 100000). Choose another layout or less spacing.');
        $this->assertSame($before, $this->stored(), 'nothing moved');
        $this->assertSame(Investigation::LAYOUT_FREEFORM, $this->investigation->fresh()?->default_layout, 'the default layout unchanged');

        // the same hierarchy with the default spacing fits, and is applied
        $this->as()->postJson($this->url('/layout'), ['layout_type' => Investigation::LAYOUT_HIERARCHICAL])->assertStatus(200);
        $this->assertAllOnCanvas('hierarchical, default spacing');
        $this->assertNotSame($before, $this->stored(), 'non-vacuous: the nodes moved');
    }

    /**
     * At force-directed's cap (200 nodes, INVS-09) a timeline of nodes 800 wide with the largest
     * spacing fits: its row wraps at the right edge (it stored x up to 447,800 - a padding of 10000
     * and 199 cells of the 200 px option plus 2000 - and covered the nodes, sized by the option). Every
     * other layout applied to the same canvas stays on it too.
     */
    public function test_200_nodes_of_the_largest_width_stay_on_the_canvas(): void
    {
        $this->nodes(200, 800.0, 100.0);

        $this->as()->postJson($this->url('/layout'), ['layout_type' => Investigation::LAYOUT_TIMELINE, 'spacing' => 2000, 'padding' => 10000])
            ->assertStatus(200)->assertJsonPath('result.layout.node_count', 200);
        $this->assertAllOnCanvas('timeline');
        $rows = array_unique(array_map(fn (array $p): float => $p[1], $this->stored()));
        $this->assertGreaterThan(1, count($rows), 'non-vacuous: the row wrapped');

        foreach ([Investigation::LAYOUT_GRID, Investigation::LAYOUT_HIERARCHICAL, Investigation::LAYOUT_RADIAL, Investigation::LAYOUT_FORCE] as $type) {
            $this->as()->postJson($this->url('/layout'), ['layout_type' => $type])->assertStatus(200);
            $this->assertAllOnCanvas($type);
        }
    }

    /**
     * The positions batch skipped an entry off the canvas and answered 200, so the client was told
     * the batch was saved; now the batch is a 422 naming the entry, and nothing in it moves. The
     * edges are on the canvas.
     */
    public function test_the_positions_batch_refuses_a_position_off_the_canvas(): void
    {
        [$a, $b] = $this->nodes(2, 200.0, 100.0);
        $before = $this->stored();

        foreach ([[100000.01, 0], [0, -100000.01], ['1e400', 0], [-250000, 250000]] as [$x, $y]) {
            $response = $this->as()->putJson($this->url('/nodes/positions'), ['positions' => [
                ['node_id' => $a->record_id, 'x' => 500, 'y' => 600],
                ['node_id' => $b->record_id, 'x' => $x, 'y' => $y],
            ]]);
            $response->assertStatus(422)->assertJsonPath('value', false)->assertJsonValidationErrors(['positions.1']);
            $this->assertSame($before, $this->stored(), 'nothing in the batch moved: '.json_encode([$x, $y]));
        }

        $this->as()->putJson($this->url('/nodes/positions'), ['positions' => [
            ['node_id' => $a->record_id, 'x' => 100000, 'y' => -100000],
            ['node_id' => $b->record_id, 'x' => -100000, 'y' => 100000],
        ]])->assertStatus(200)->assertJsonPath('result.updated_count', 2);
        $this->assertEquals([$a->record_id => [100000.0, -100000.0], $b->record_id => [-100000.0, 100000.0]], $this->stored());
    }

    /**
     * A malformed entry of the positions batch, beside a good one: the entry (as JSON) and the
     * errors' keys it gives.
     *
     * @return array<string, array{mixed, list<string>}>
     */
    public static function malformedPositions(): array
    {
        return [
            'not an object' => ['node-b', ['positions.1']],
            'a list' => [['node-b', 1, 2], ['positions.1.node_id', 'positions.1.x', 'positions.1.y']],
            'no node_id' => [['x' => 1, 'y' => 2], ['positions.1.node_id']],
            'a node_id that is not text' => [['node_id' => ['B'], 'x' => 1, 'y' => 2], ['positions.1.node_id']],
            'a numeric node_id' => [['node_id' => 7, 'x' => 1, 'y' => 2], ['positions.1.node_id']],
            'no x' => [['node_id' => 'B', 'y' => 2], ['positions.1.x']],
            'an x that is text' => [['node_id' => 'B', 'x' => 'left', 'y' => 2], ['positions.1.x']],
            'a y that is a list' => [['node_id' => 'B', 'x' => 1, 'y' => [2]], ['positions.1.y']],
            'a null y' => [['node_id' => 'B', 'x' => 1, 'y' => null], ['positions.1.y']],
            'a boolean x' => [['node_id' => 'B', 'x' => true, 'y' => 2], ['positions.1.x']],
            'a z_index that is text' => [['node_id' => 'B', 'x' => 1, 'y' => 2, 'z_index' => 'top'], ['positions.1.z_index']],
            'a z_index past the integer range' => [['node_id' => 'B', 'x' => 1, 'y' => 2, 'z_index' => 1e30], ['positions.1.z_index']],
            'a z_index a float reads as past the integer range' => [['node_id' => 'B', 'x' => 1, 'y' => 2, 'z_index' => PHP_INT_MAX - 1], ['positions.1.z_index']],
            'nothing right' => [['node_id' => null, 'x' => 'a', 'y' => 'b', 'z_index' => []], ['positions.1.node_id', 'positions.1.x', 'positions.1.y', 'positions.1.z_index']],
        ];
    }

    /**
     * D-15 (2026-12-06): a malformed entry of the positions batch is refused, the whole batch with
     * it - 422 naming the entry and each bad field, nothing moved - as one off the canvas is. Such
     * an entry was skipped silently: 200, the client told the batch was saved while that node
     * stayed where it was.
     *
     * @param  list<string>  $keys
     */
    #[\PHPUnit\Framework\Attributes\Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('malformedPositions')]
    public function test_the_positions_batch_refuses_a_malformed_entry(mixed $entry, array $keys): void
    {
        [$a, $b] = $this->nodes(2, 200.0, 100.0);
        $before = $this->stored();
        if (is_array($entry) && ($entry['node_id'] ?? null) === 'B') {
            $entry['node_id'] = $b->record_id;
        }

        $response = $this->as()->putJson($this->url('/nodes/positions'), ['positions' => [
            ['node_id' => $a->record_id, 'x' => 500, 'y' => 600],
            $entry,
        ]]);

        $response->assertStatus(422)->assertJsonPath('value', false);
        $errors = $response->json('result.errors') ?? $response->json('errors');
        $this->assertIsArray($errors, (string) $response->getContent());
        $named = array_keys($errors);
        sort($named);
        $this->assertSame($keys, $named, 'the errors name the bad entry and each bad field, and nothing else');
        $this->assertSame($before, $this->stored(), 'nothing in the batch moved');
    }

    /** Every bad entry is named, an off-canvas one too; the good ones move only in a good batch. */
    #[\PHPUnit\Framework\Attributes\Test]
    public function test_the_positions_batch_names_every_bad_entry(): void
    {
        [$a, $b, $c] = $this->nodes(3, 200.0, 100.0);
        $before = $this->stored();

        $response = $this->as()->putJson($this->url('/nodes/positions'), ['positions' => [
            ['node_id' => $a->record_id, 'x' => 'x', 'y' => 1],
            ['node_id' => $b->record_id, 'x' => 10, 'y' => 20],
            ['node_id' => $c->record_id, 'x' => 100000.5, 'y' => 0],
            'junk',
        ]]);

        $response->assertStatus(422);
        $errors = $response->json('result.errors') ?? $response->json('errors');
        $this->assertIsArray($errors);
        $named = array_keys($errors);
        sort($named);
        $this->assertSame(['positions.0.x', 'positions.2', 'positions.3'], $named);
        $this->assertSame($before, $this->stored(), 'nothing moved, the good entry neither');

        $this->as()->putJson($this->url('/nodes/positions'), ['positions' => [
            ['node_id' => $a->record_id, 'x' => '15.5', 'y' => -3, 'z_index' => null],
            ['node_id' => $b->record_id, 'x' => 10, 'y' => 20, 'z_index' => 4],
        ]])->assertStatus(200)->assertJsonPath('result.updated_count', 2);
        $this->assertEquals([15.5, -3.0], $this->stored()[$a->record_id]);
        $this->assertEquals([10.0, 20.0], $this->stored()[$b->record_id]);
    }

    /**
     * Bulk add clamped a position off the canvas to the edge silently (the node landed elsewhere
     * than asked); now the batch is a 422 naming the entity, nothing created. The edges are taken
     * as sent.
     */
    public function test_bulk_add_refuses_a_position_off_the_canvas(): void
    {
        foreach ([['x' => 100001], ['y' => -100000.5], ['x' => '1e400']] as $position) {
            $response = $this->as()->postJson($this->url('/nodes/bulk'), ['entities' => [
                ['entity_type' => 'event', 'entity_id' => $this->event('First')->record_id, 'x' => 10, 'y' => 10],
                ['entity_type' => 'event', 'entity_id' => $this->event('Second')->record_id, ...$position],
            ]]);
            $axis = array_key_first($position);
            $response->assertStatus(422)->assertJsonPath('value', false)->assertJsonValidationErrors(["entities.1.{$axis}"]);
            $this->assertSame([], $this->stored(), 'nothing created: '.json_encode($position));
        }

        $response = $this->as()->postJson($this->url('/nodes/bulk'), ['entities' => [
            ['entity_type' => 'event', 'entity_id' => $this->event('Edge')->record_id, 'x' => 100000, 'y' => -100000],
        ]]);
        $response->assertStatus(201)->assertJsonPath('result.created_count', 1);
        $this->assertEquals([[100000.0, -100000.0]], array_values($this->stored()));
    }

    /** @return array{nodes: list<array<string, string>>, connections: list<array<string, string>>} */
    private function map(int $count): array
    {
        $nodes = [];
        for ($i = 0; $i < $count; $i++) {
            $nodes[] = ['id' => "m{$i}", 'content' => "Mind map meeting {$i}", 'type' => 'event', 'description' => 'from the map'];
        }

        return ['nodes' => $nodes, 'connections' => []];
    }

    /**
     * The mind map's rows (4 nodes, 200 apart) start below the canvas's lowest node: near the
     * bottom edge a map whose rows would pass it is refused, nothing made (it stored y 100,150);
     * one that fits is applied.
     */
    public function test_a_mind_map_that_would_pass_the_bottom_edge_is_refused_with_nothing_made(): void
    {
        $existing = $this->nodes(1, 200.0, 100.0)[0];
        $existing->update(['y' => 99700]); // its bottom edge at 99,800: the map starts at 99,950
        $events = DB::table('events')->count();

        $response = $this->as()->postJson($this->url('/ai/apply-mindmap'), $this->map(5)); // a second row at 100,150
        $response->assertStatus(422)->assertJsonPath('value', false)
            ->assertJsonPath('result', 'The mind map does not fit on the canvas below its nodes (y up to 100000). Move nodes up or remove some first.');
        $this->assertSame(1, count($this->stored()), 'no node made');
        $this->assertSame($events, DB::table('events')->count(), 'no record made');

        $this->as()->postJson($this->url('/ai/apply-mindmap'), $this->map(4))->assertStatus(200)->assertJsonPath('result.nodesCreated', 4);
        $this->assertAllOnCanvas('a map of one row');
        $this->assertSame(5, count($this->stored()));
    }

    /** A map whose row lies on the bottom edge (y 100000) is on the canvas: applied. */
    public function test_a_mind_map_row_on_the_bottom_edge_is_applied(): void
    {
        $existing = $this->nodes(1, 200.0, 100.0)[0];
        $existing->update(['y' => 99750]); // its bottom edge at 99,850: the map starts at 100,000

        $this->as()->postJson($this->url('/ai/apply-mindmap'), $this->map(1))->assertStatus(200)->assertJsonPath('result.nodesCreated', 1);
        $ys = array_map(fn (array $p): float => $p[1], array_values($this->stored()));
        sort($ys);
        $this->assertEquals([99750.0, 100000.0], $ys);
    }

    /**
     * The map started 250 below the lowest node's top, ignoring its height: a node 600 high was
     * covered by the map's first row. Now it starts 150 below the lowest bottom edge (the same
     * start as before for nodes 100 high).
     */
    public function test_a_mind_map_starts_below_the_lowest_nodes_stored_height(): void
    {
        $tall = $this->nodes(1, 400.0, 600.0)[0];
        $tall->update(['x' => 0, 'y' => 1000]);

        $this->as()->postJson($this->url('/ai/apply-mindmap'), $this->map(3))->assertStatus(200)->assertJsonPath('result.nodesCreated', 3);

        foreach ($this->stored() as $id => [$x, $y]) {
            if ($id !== $tall->record_id) {
                $this->assertEquals(1750.0, $y, "a map node starts 150 below the tall node's bottom edge (1600)");
            }
        }
    }

    /** @return array<string, string> each drawing's id and its points as stored (JSON) */
    private function drawings(): array
    {
        return DB::table('investigation_drawings')->where('investigation_id', $this->investigation->record_id)
            ->orderBy('record_id')->pluck('points', 'record_id')->map(fn ($points): string => (string) $points)->all();
    }

    /**
     * The drawings batch skipped a drawing with a point off the canvas and answered 200, so the
     * client was told the batch was saved (owner's answer, 2026-12-06; INVS-12): now the batch is a
     * 422 naming the drawing and its point, and nothing in it is stored - neither the other new
     * drawing nor the update of an existing one. Points on the edges are taken as sent; a point that
     * is not a number still has its drawing skipped, as before.
     */
    public function test_the_drawings_batch_refuses_a_drawing_off_the_canvas(): void
    {
        $existing = $this->as()->postJson($this->url('/drawings'), ['tool' => 'line', 'points' => [['x' => 0, 'y' => 0], ['x' => 10, 'y' => 10]]]);
        $existing->assertStatus(201);
        $existingId = $existing->json('result.drawing.record_id');
        $this->assertIsString($existingId);
        $before = $this->drawings();

        foreach ([[100000.01, 0], [0, -100000.01], ['1e400', 0], [-250000, 250000]] as [$x, $y]) {
            $response = $this->as()->putJson($this->url('/drawings/batch'), ['drawings' => [
                ['record_id' => $existingId, 'tool' => 'line', 'points' => [['x' => 5, 'y' => 5], ['x' => 50, 'y' => 50]]],
                ['tool' => 'pencil', 'points' => [['x' => 1, 'y' => 1], ['x' => 2, 'y' => 2], ['x' => $x, 'y' => $y]]],
            ]]);
            $response->assertStatus(422)->assertJsonPath('value', false)->assertJsonValidationErrors(['drawings.1.points.2']);
            $this->assertSame($before, $this->drawings(), 'nothing in the batch stored: '.json_encode([$x, $y]));
        }

        // on the edges: stored as sent (with the update of the existing one); a drawing whose point
        // is not a number is skipped, as before
        $this->as()->putJson($this->url('/drawings/batch'), ['drawings' => [
            ['record_id' => $existingId, 'tool' => 'line', 'points' => [['x' => 5, 'y' => 5], ['x' => 50, 'y' => 50]]],
            ['tool' => 'pencil', 'points' => [['x' => 100000, 'y' => -100000], ['x' => -100000, 'y' => 100000]]],
            ['tool' => 'pencil', 'points' => [['x' => 'abc', 'y' => 0]]],
        ]])->assertStatus(200)->assertJsonPath('result.created', 1)->assertJsonPath('result.updated', 1);
        $after = $this->drawings();
        $this->assertCount(2, $after);
        $new = array_values(array_diff_key($after, [$existingId => true]))[0];
        $this->assertEquals([['x' => 100000, 'y' => -100000], ['x' => -100000, 'y' => 100000]], json_decode($new, true));
        $this->assertEquals([['x' => 5, 'y' => 5], ['x' => 50, 'y' => 50]], json_decode($after[$existingId], true));
    }

    /** A layer is kept within 0 and 10000, a number past the integer range too (PHP 8.5: a 500 on casting it). */
    #[\PHPUnit\Framework\Attributes\Test]
    public function test_a_drawing_batch_keeps_a_layer_past_the_integer_range_within_its_bounds(): void
    {
        foreach ([[1e30, 10000], [-1e30, 0], [7, 7]] as [$sent, $stored]) {
            $this->as()->putJson($this->url('/drawings/batch'), ['drawings' => [
                ['tool' => 'pencil', 'points' => [['x' => 1, 'y' => 1]], 'z_index' => $sent],
            ]])->assertStatus(200)->assertJsonPath('result.created', 1);
            $this->assertTrue(DB::table('investigation_drawings')->where('z_index', $stored)->exists(), (string) $stored);
        }
    }
}
