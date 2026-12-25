<?php

namespace Tests\Feature\API;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationNode;
use Tests\TestCase;

/**
 * POST /{id}/ai/apply-mindmap is one transaction (INVS-04; INVEST's "Not proved", fixed by FIXUP-6,
 * 2026-12-02): a failure midway - a node or a connection that cannot be stored, a 500 - keeps nothing
 * of the map: no record, no node, no connection. Each write went in on its own, so such a failure
 * kept every record and node the map had created up to it. The failure is staged with a model event
 * that throws, at the second node and at the first connection.
 */
class InvestigationMindMapAtomicTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-mma-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-mma-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invmmaowner',
            'email' => 'invmmaowner@example.com', 'password_hash' => 'password', 'is_active' => true,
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
            'record_id' => 'inv-mma-investigation', 'title' => 'Case', 'case_number' => 'CASE-MMA-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    /** @return array<string, mixed> a map of three event nodes and two connections */
    private function map(): array
    {
        return [
            'nodes' => [
                ['id' => 'a', 'content' => 'Alpha meeting', 'type' => 'event', 'description' => 'first'],
                ['id' => 'b', 'content' => 'Beta meeting', 'type' => 'event', 'description' => 'second'],
                ['id' => 'c', 'content' => 'Gamma meeting', 'type' => 'event', 'description' => 'third'],
            ],
            'connections' => [
                ['fromId' => 'a', 'toId' => 'b', 'label' => 'before'],
                ['fromId' => 'b', 'toId' => 'c', 'label' => 'before'],
            ],
        ];
    }

    /** @return array{events: int, nodes: int, connections: int} */
    private function counts(): array
    {
        return [
            'events' => DB::table('events')->count(),
            'nodes' => DB::table('investigation_nodes')->where('investigation_id', $this->investigation->record_id)->count(),
            'connections' => DB::table('investigation_connections')->where('investigation_id', $this->investigation->record_id)->count(),
        ];
    }

    private function apply(): \Illuminate\Testing\TestResponse
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id)
            ->postJson("/api/investigations/{$this->investigation->record_id}/ai/apply-mindmap", $this->map());
    }

    public function test_a_failure_at_the_second_node_keeps_nothing_of_the_map(): void
    {
        $before = $this->counts();
        $made = 0;
        InvestigationNode::creating(function () use (&$made): void {
            if (++$made === 2) {
                throw new \RuntimeException('the second node cannot be stored (staged)');
            }
        });

        $this->apply()->assertStatus(500)->assertJsonPath('result', 'Failed to apply mind map. Please try again.');

        $this->assertSame(2, $made, 'the failure is midway: one node was made before it');
        $this->assertSame($before, $this->counts(), 'no record, node or connection of the map is kept');
    }

    public function test_a_failure_at_the_first_connection_keeps_nothing_of_the_map(): void
    {
        $before = $this->counts();
        InvestigationConnection::creating(function (): void {
            throw new \RuntimeException('a connection cannot be stored (staged)');
        });

        $this->apply()->assertStatus(500)->assertJsonPath('result', 'Failed to apply mind map. Please try again.');

        $this->assertSame($before, $this->counts(), 'the records and nodes made before the connection are not kept');
    }

    /**
     * A record that cannot be stored is left out with its node, but not after a deadlock: MySQL has rolled the
     * whole transaction back by then, so the rest of the map was stored alone, and the answer named the nodes
     * that were gone (rule R19 of docs/DEVELOPMENT-RULES.md, 2026-12-24).
     */
    public function test_a_deadlock_at_the_second_record_ends_the_map(): void
    {
        Log::spy();
        $inserts = [];
        DB::connection()->beforeExecuting(function (string $query, array $bindings, Connection $connection) use (&$inserts): void {
            if (! preg_match('/^insert into .(events|investigation_nodes|investigation_connections)\\b/', $query, $table)) {
                return;
            }
            $inserts[] = $table[1];
            if ($inserts === ['events', 'investigation_nodes', 'events']) {
                $deadlock = new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
                throw new QueryException((string) $connection->getName(), $query, $bindings, $deadlock);
            }
        });

        $this->apply()->assertStatus(500)->assertJsonPath('result', 'Failed to apply mind map. Please try again.');

        $this->assertSame(['events', 'investigation_nodes', 'events'], $inserts, 'nothing is written after the deadlock');
        Log::shouldNotHaveReceived('warning');
    }

    public function test_without_a_failure_the_whole_map_is_applied(): void
    {
        $before = $this->counts();

        $response = $this->apply();

        $response->assertStatus(200);
        $this->assertSame([3, 0, 2, 0], [
            $response->json('result.nodesCreated'), $response->json('result.nodesReused'),
            $response->json('result.connectionsCreated'), $response->json('result.connectionsSkipped'),
        ]);
        $this->assertSame(['events' => $before['events'] + 3, 'nodes' => 3, 'connections' => 2], $this->counts());
    }
}
