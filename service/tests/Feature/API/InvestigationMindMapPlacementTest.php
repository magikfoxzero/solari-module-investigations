<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use NewSolari\People\Models\Person;
use NewSolari\Places\Models\Place;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Where an applied mind map puts its nodes and what it reuses (POST /{id}/ai/apply-mindmap):
 * - new nodes go in rows of 4, 300 apart from x 100, rows 200 apart from 150 below the canvas's
 *   lowest bottom edge (350 on an empty canvas);
 * - the map is refused (422, nothing made) when its last row would lie past the canvas's edge
 *   (y > InvestigationNode::POSITION_LIMIT), and taken when it ends exactly on it; a title already
 *   on the canvas counts as no new node (matched without case and surrounding spaces);
 * - a title is matched against a node's record by its full name, else its title, else its name
 *   (the node's own label only when the record has none), trimmed and without case, and the
 *   match is answered as reused;
 * - a connection's label (cut to 64 characters, not bytes) is its relationship type ("related"
 *   without one) and its relationship type its sentiment ("neutral" without one).
 */
class InvestigationMindMapPlacementTest extends TestCase
{
    use RefreshDatabase;

    private const LIMIT = InvestigationNode::POSITION_LIMIT;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-mmp-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-mmp-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invmmpowner',
            'email' => 'invmmpowner@example.com', 'password_hash' => 'password', 'is_active' => true,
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
            'record_id' => 'inv-mmp-investigation', 'title' => 'Case', 'case_number' => 'CASE-MMP-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    #[Test]
    public function test_new_nodes_go_in_rows_of_four_below_the_canvas(): void
    {
        $titles = ['One', 'Two', 'Three', 'Four', 'Five', 'Six'];
        $response = $this->apply(array_map(static fn (string $t): array => ['id' => $t, 'content' => $t, 'type' => 'note', 'description' => "{$t} text"], $titles));

        $response->assertStatus(200);
        $positions = [];
        foreach ((array) $response->json('result.nodes') as $node) {
            $this->assertArrayHasKey('id', $node);
            $stored = InvestigationNode::findOrFail($node['id']);
            $positions[$node['title']] = [(float) $stored->x, (float) $stored->y];
        }
        $this->assertSame([
            'One' => [100.0, 350.0], 'Two' => [400.0, 350.0], 'Three' => [700.0, 350.0], 'Four' => [1000.0, 350.0],
            'Five' => [100.0, 550.0], 'Six' => [400.0, 550.0],
        ], $positions);
        // each record keeps the node's description
        $this->assertSame(array_map(static fn (string $t): string => "{$t} text", $titles), array_map(
            fn (string $t): mixed => DB::table('notes')->where('source_record_id', $this->investigation->record_id)->where('title', $t)->value('content'), $titles));
    }

    #[Test]
    public function test_a_map_that_ends_exactly_on_the_canvas_edge_is_taken(): void
    {
        // lowest bottom edge 99650 (y 99550 + height 100): the map starts at 99800, its second row at 100000
        $this->placeNode('Anchor', 99550);

        $response = $this->apply($this->notes(5));

        $response->assertStatus(200)->assertJsonPath('result.nodesCreated', 5);
        $this->assertSame(self::LIMIT, (int) max(array_map(static fn (array $n): float => (float) InvestigationNode::findOrFail($n['id'])->y, (array) $response->json('result.nodes'))));
    }

    #[Test]
    public function test_a_map_whose_last_row_lies_one_past_the_canvas_edge_is_refused_with_nothing_made(): void
    {
        $this->placeNode('Anchor', 99551); // the second row would be at 100001

        $response = $this->apply($this->notes(5));

        $this->assertSame(['value' => false, 'code' => 422, 'result' => 'The mind map does not fit on the canvas below its nodes (y up to 100000). Move nodes up or remove some first.'],
            ['value' => $response->json('value'), 'code' => $response->json('code'), 'result' => $response->json('result')]);
        $response->assertStatus(422);
        $this->assertSame(1, InvestigationNode::count(), 'no node made');
        $this->assertSame(0, DB::table('notes')->where('source_record_id', $this->investigation->record_id)->count(), 'no record made');
    }

    #[Test]
    public function test_a_title_already_on_the_canvas_is_no_new_node_in_the_fit_and_is_reused(): void
    {
        // four new titles fit in the one row left (99801); a fifth would need a second row (100001)
        $existing = $this->placeNode('Old Mill', 99551);

        // matched without case (the request's strings arrive trimmed: TrimStrings, and core's input
        // sanitizer takes NUL and other control characters out)
        $response = $this->apply([...$this->notes(4), ['id' => 'mill', 'content' => 'OLD mill', 'type' => 'place']]);

        $response->assertStatus(200);
        $this->assertSame([4, 1], [$response->json('result.nodesCreated'), $response->json('result.nodesReused')]);
        $this->assertSame([['id' => $existing->record_id, 'title' => 'OLD mill', 'reused' => true]], $response->json('result.reusedNodes'));
        $this->assertSame(1, Place::count(), 'no second place');
    }

    #[Test]
    public function test_a_title_is_matched_by_full_name_title_name_and_label_in_that_order(): void
    {
        $person = Person::create([
            'first_name' => 'Ada', 'last_name' => 'Lovelace', 'title' => 'Countess', 'partition_id' => $this->partition->record_id,
            'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        $byName = $this->nodeFor('person', $person->record_id, 0, 'Analyst');
        $place = Place::create(['name' => '  Harbour Office ', 'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false]);
        $byPlace = $this->nodeFor('place', $place->record_id, 300, 'Office by the quay');

        $response = $this->apply([
            ['id' => 'p', 'content' => 'Ada Lovelace', 'type' => 'person'],
            ['id' => 'h', 'content' => 'Harbour Office', 'type' => 'place'],
        ]);

        $response->assertStatus(200);
        $this->assertSame([
            ['id' => $byName->record_id, 'title' => 'Ada Lovelace', 'reused' => true],
            ['id' => $byPlace->record_id, 'title' => 'Harbour Office', 'reused' => true],
        ], $response->json('result.reusedNodes'));
        $this->assertSame(0, $response->json('result.nodesCreated'));
    }

    #[Test]
    public function test_a_connections_label_and_relationship_type_are_stored_as_its_type_and_sentiment(): void
    {
        $long = str_repeat('é', 70);
        $response = $this->apply($this->notes(3), [
            ['fromId' => 'n0', 'toId' => 'n1', 'label' => $long, 'relationshipType' => 'positive'],
            ['fromId' => 'n1', 'toId' => 'n2', 'label' => 'met at'],
            ['fromId' => 'n2', 'toId' => 'n0'],
        ]);

        $response->assertStatus(200)->assertJsonPath('result.connectionsCreated', 3);
        $ids = [];
        foreach ((array) $response->json('result.nodes') as $node) {
            $ids[$node['title']] = $node['id'];
        }
        $stored = static fn (string $from, string $to): array => (array) DB::table('investigation_connections')
            ->where('from_node_id', $ids[$from])->where('to_node_id', $ids[$to])->first(['relationship_type', 'sentiment']);
        $this->assertSame(['relationship_type' => str_repeat('é', 64), 'sentiment' => 'positive'], $stored('Note 0', 'Note 1'));
        $this->assertSame(['relationship_type' => 'met at', 'sentiment' => 'neutral'], $stored('Note 1', 'Note 2'));
        $this->assertSame(['relationship_type' => 'related', 'sentiment' => 'neutral'], $stored('Note 2', 'Note 0'));
    }

    /** @return list<array<string, string>> $n note nodes n0.. titled "Note 0".. */
    private function notes(int $n): array
    {
        return array_map(static fn (int $i): array => ['id' => "n{$i}", 'content' => "Note {$i}", 'type' => 'note'], range(0, $n - 1));
    }

    private function placeNode(string $name, int $y): InvestigationNode
    {
        $place = Place::create(['name' => $name, 'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false]);

        return InvestigationNode::create([
            'investigation_id' => $this->investigation->record_id, 'entity_type' => 'place', 'entity_id' => $place->record_id,
            'x' => 0, 'y' => $y, 'height' => 100, 'partition_id' => $this->partition->record_id,
        ]);
    }

    private function nodeFor(string $type, string $id, int $x, string $label): InvestigationNode
    {
        return InvestigationNode::create([
            'investigation_id' => $this->investigation->record_id, 'entity_type' => $type, 'entity_id' => $id,
            'x' => $x, 'y' => 0, 'partition_id' => $this->partition->record_id, 'label_override' => $label,
        ]);
    }

    /**
     * @param  list<array<string, string>>  $nodes
     * @param  list<array<string, string>>  $connections
     */
    private function apply(array $nodes, array $connections = []): TestResponse
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id)
            ->postJson("/api/investigations/{$this->investigation->record_id}/ai/apply-mindmap", ['nodes' => $nodes, 'connections' => $connections]);
    }
}
