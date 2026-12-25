<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Http\Middleware\TrimStrings;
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
use NewSolari\Places\Models\Place;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * An applied mind map (POST /{id}/ai/apply-mindmap) matches a submitted title against the titles
 * on the canvas without the spaces around it, also for a caller whose strings reach the action
 * untrimmed (TrimStrings off, as the suites run controllers: InvestigationMalformedInputTest):
 * - such a title is reused, not created again;
 * - and it counts as no new node when the map's rows are fitted on the canvas (a title on the
 *   canvas already needs no place in them).
 */
class InvestigationMindMapUntrimmedTitlesTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->withoutMiddleware(TrimStrings::class);
        $this->partition = IdentityPartition::create(['record_id' => 'inv-mmu-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-mmu-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invmmuowner',
            'email' => 'invmmuowner@example.com', 'password_hash' => 'password', 'is_active' => true,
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
            'record_id' => 'inv-mmu-investigation', 'title' => 'Case', 'case_number' => 'CASE-MMU-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    #[Test]
    public function a_title_with_spaces_around_it_reuses_the_node_on_the_canvas(): void
    {
        $existing = $this->placeNode('Old Mill', 0);

        $response = $this->apply([['id' => 'mill', 'content' => '  Old mill  ', 'type' => 'place']]);

        $response->assertStatus(200);
        $this->assertSame([0, 1], [$response->json('result.nodesCreated'), $response->json('result.nodesReused')]);
        $this->assertSame([['id' => $existing->record_id, 'title' => '  Old mill  ', 'reused' => true]], $response->json('result.reusedNodes'));
        $this->assertSame(1, InvestigationNode::count(), 'no second node');
        $this->assertSame(1, Place::count(), 'no second place');
    }

    #[Test]
    public function a_title_with_spaces_around_it_takes_no_place_in_the_rows_that_must_fit(): void
    {
        // lowest bottom edge 99651: the map starts at 99801, so four new titles fit in its one row
        // and a fifth would need a second row at 100001, past the canvas
        $existing = $this->placeNode('Old Mill', 99551);

        $response = $this->apply([...$this->notes(4), ['id' => 'mill', 'content' => '  Old mill  ', 'type' => 'place']]);

        $response->assertStatus(200);
        $this->assertSame([4, 1], [$response->json('result.nodesCreated'), $response->json('result.nodesReused')]);
        $this->assertSame([['id' => $existing->record_id, 'title' => '  Old mill  ', 'reused' => true]], $response->json('result.reusedNodes'));
        $this->assertSame(4, DB::table('notes')->where('source_record_id', $this->investigation->record_id)->count());
    }

    /** @return list<array<string, string>> note nodes n0.. titled "Note 0".. */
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

    /** @param  list<array<string, string>>  $nodes */
    private function apply(array $nodes): TestResponse
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id)
            ->postJson("/api/investigations/{$this->investigation->record_id}/ai/apply-mindmap", ['nodes' => $nodes, 'connections' => []]);
    }
}
