<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationNode;
use Tests\TestCase;

/**
 * GET /api/investigations/export takes with_relations — the flag the SPA sends and index()
 * reads. export() read include_relations instead, so with_relations=1 returned the rows without
 * their nodes and connections.
 */
class InvestigationExportTest extends TestCase
{
    use RefreshDatabase;

    protected IdentityUser $user;

    protected IdentityPartition $partition;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'inv-export-p1', 'name' => 'P1', 'description' => 't']);
        $this->user = IdentityUser::create([
            'record_id' => 'inv-export-user',
            'partition_id' => $this->partition->record_id,
            'username' => 'invexport',
            'email' => 'invexport@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $this->user->setSystemUser(true);

        $investigation = Investigation::create([
            'record_id' => 'inv-export-1',
            'title' => 'Exported case',
            'case_number' => 'CASE-EXPORT-001',
            'partition_id' => $this->partition->record_id,
            'created_by' => $this->user->record_id,
        ]);
        $a = InvestigationNode::create([
            'investigation_id' => $investigation->record_id,
            'entity_type' => 'person',
            'entity_id' => (string) \Str::uuid(),
            'x' => 1, 'y' => 2,
            'partition_id' => $this->partition->record_id,
        ]);
        $b = InvestigationNode::create([
            'investigation_id' => $investigation->record_id,
            'entity_type' => 'place',
            'entity_id' => (string) \Str::uuid(),
            'x' => 3, 'y' => 4,
            'partition_id' => $this->partition->record_id,
        ]);
        InvestigationConnection::create([
            'investigation_id' => $investigation->record_id,
            'from_node_id' => $a->record_id,
            'to_node_id' => $b->record_id,
            'partition_id' => $this->partition->record_id,
        ]);
    }

    private function export(array $query)
    {
        return $this->authenticateAs($this->user, $this->partition->record_id)
            ->getJson('/api/investigations/export?'.http_build_query($query));
    }

    public function test_with_relations_includes_nodes_and_connections(): void
    {
        $response = $this->export(['format' => 'json', 'with_relations' => 1]);

        $response->assertStatus(200);
        $row = $response->json('result.investigations.0');
        $this->assertSame('inv-export-1', $row['record_id']);
        $this->assertCount(2, $row['nodes'] ?? [], 'with_relations=1 must include the nodes');
        $this->assertCount(1, $row['connections'] ?? [], 'with_relations=1 must include the connections');
        $this->assertSame(500, $response->json('result.limit'), 'the lower cap for exports with relations applies');
    }

    public function test_without_the_flag_rows_carry_only_their_node_count(): void
    {
        $response = $this->export(['format' => 'json']);

        $response->assertStatus(200);
        $row = $response->json('result.investigations.0');
        $this->assertArrayNotHasKey('nodes', $row);
        $this->assertArrayNotHasKey('connections', $row);
        $this->assertSame(2, $row['nodes_count']);
        $this->assertSame(1000, $response->json('result.limit'));
    }

    public function test_the_old_include_relations_name_still_works(): void
    {
        $row = $this->export(['format' => 'json', 'include_relations' => 1])->assertStatus(200)
            ->json('result.investigations.0');

        $this->assertCount(2, $row['nodes'] ?? []);
    }
}
