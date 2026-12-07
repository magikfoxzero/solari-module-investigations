<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationNode;
use Tests\TestCase;

/**
 * A restored node gets back the connections its deletion removed (the owner's answer W4-10, a
 * restored record gets back what its deletion removed; core's exact restore, DeletionLedger,
 * CORE-47; INVEST-2, 2026-12-06; verification/coverage/investigations.md INVS-13).
 *
 * DELETE /{id}/nodes/{nodeId} soft-deleted the node's connections with a raw update after the
 * node's delete, so nothing recorded them as taken by it, and the node's restore (POST /{id}/nodes
 * with the same record, which restored it with an update of 'deleted') came back with none of
 * them. Now the node's delete takes them through their model (InvestigationNode::$cascadeOnDelete)
 * and its restore() brings back exactly those: not a connection deleted on its own before.
 * The delete looks as before: 200, every connection of the node deleted, by its deleter.
 */
class InvestigationNodeRestoreTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-restore-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-restore-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invrestoreowner',
            'email' => 'invrestoreowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-restore-investigation', 'title' => 'Case', 'case_number' => 'CASE-RESTORE-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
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

    private function node(string $title, int $x): InvestigationNode
    {
        $event = Event::create([
            'title' => $title, 'description' => $title, 'start_date' => '2026-03-14', 'end_date' => '2026-03-14',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);

        return InvestigationNode::create([
            'investigation_id' => $this->investigation->record_id, 'entity_type' => 'event', 'entity_id' => $event->record_id,
            'x' => $x, 'y' => 0, 'partition_id' => $this->partition->record_id,
        ]);
    }

    private function connect(InvestigationNode $from, InvestigationNode $to): InvestigationConnection
    {
        return InvestigationConnection::create([
            'investigation_id' => $this->investigation->record_id, 'from_node_id' => $from->record_id, 'to_node_id' => $to->record_id,
            'relationship_type' => 'related', 'partition_id' => $this->partition->record_id,
        ]);
    }

    /** @return array{deleted: bool, deleted_by: string|null} */
    private function state(InvestigationConnection|InvestigationNode $row): array
    {
        $table = $row->getTable();
        $stored = DB::table($table)->where('record_id', $row->record_id)->first();
        $this->assertNotNull($stored, "{$table} {$row->record_id} is still in its table");

        return ['deleted' => (bool) $stored->deleted, 'deleted_by' => $stored->deleted_by];
    }

    public function test_a_restored_node_gets_back_the_connections_its_delete_removed_and_no_other(): void
    {
        $a = $this->node('Alpha', 0);
        $b = $this->node('Beta', 300);
        $c = $this->node('Gamma', 600);
        $outgoing = $this->connect($a, $b);
        $incoming = $this->connect($c, $a);
        $before = $this->connect($a, $c);   // deleted on its own, before the node's delete
        $elsewhere = $this->connect($b, $c); // not the node's: untouched throughout

        $this->as()->deleteJson($this->url("/connections/{$before->record_id}"))->assertStatus(200);
        $this->assertSame(['deleted' => true, 'deleted_by' => $this->owner->record_id], $this->state($before));

        // the delete, as before: 200, the node and each of its connections deleted by its deleter
        $this->as()->deleteJson($this->url("/nodes/{$a->record_id}"))->assertStatus(200);
        $gone = ['deleted' => true, 'deleted_by' => $this->owner->record_id];
        $this->assertSame($gone, $this->state($a));
        $this->assertSame($gone, $this->state($outgoing));
        $this->assertSame($gone, $this->state($incoming));
        $this->assertSame(['deleted' => false, 'deleted_by' => null], $this->state($elsewhere));

        // the restore: the same record added again
        $this->as()->postJson($this->url('/nodes'), ['entity_type' => 'event', 'entity_id' => $a->entity_id, 'x' => 40, 'y' => 50])
            ->assertStatus(201)->assertJsonPath('result.message', 'Node restored successfully')
            ->assertJsonPath('result.node.record_id', $a->record_id);

        $live = ['deleted' => false, 'deleted_by' => null];
        $this->assertSame($live, $this->state($a));
        $this->assertSame($live, $this->state($outgoing), 'the outgoing connection the delete removed is back');
        $this->assertSame($live, $this->state($incoming), 'the incoming connection the delete removed is back');
        $this->assertSame(['deleted' => true, 'deleted_by' => $this->owner->record_id], $this->state($before),
            'the connection deleted on its own before stays deleted');
        $this->assertSame($live, $this->state($elsewhere));
        $this->assertEquals([40.0, 50.0], [(float) $a->fresh()?->x, (float) $a->fresh()?->y], 'the placement asked for');

        $listed = array_column($this->as()->getJson($this->url('/graph'))->assertStatus(200)->json('result.connections'), 'record_id');
        sort($listed);
        $expected = [$outgoing->record_id, $incoming->record_id, $elsewhere->record_id];
        sort($expected);
        $this->assertSame($expected, $listed, 'the canvas shows the restored connections, not the one deleted before');
    }

    /**
     * A second delete and restore of the same node again takes and brings back exactly its live
     * connections (the ledger's entries of the first deletion were forgotten at its restore).
     */
    public function test_a_node_deleted_and_restored_twice_keeps_its_connections(): void
    {
        $a = $this->node('Alpha', 0);
        $b = $this->node('Beta', 300);
        $link = $this->connect($a, $b);

        foreach ([1, 2] as $round) {
            $this->as()->deleteJson($this->url("/nodes/{$a->record_id}"))->assertStatus(200);
            $this->assertTrue($this->state($link)['deleted'], "round {$round}: deleted with the node");
            $this->as()->postJson($this->url('/nodes'), ['entity_type' => 'event', 'entity_id' => $a->entity_id])->assertStatus(201);
            $this->assertSame(['deleted' => false, 'deleted_by' => null], $this->state($link), "round {$round}: back with the node");
        }
    }

    /**
     * D-14 (2026-12-06): the answer says whether the node was restored, so the restorer's canvas
     * (the SPA's store) refetches the graph and shows the connections the restore brought back;
     * it appended the node alone, and they showed only on its next refetch. A new node: false.
     */
    #[\PHPUnit\Framework\Attributes\Test]
    public function test_the_answer_says_whether_the_node_was_restored(): void
    {
        $a = $this->node('Alpha', 0);
        $this->connect($a, $this->node('Beta', 300));
        $this->as()->deleteJson($this->url("/nodes/{$a->record_id}"))->assertStatus(200);

        $this->as()->postJson($this->url('/nodes'), ['entity_type' => 'event', 'entity_id' => $a->entity_id])
            ->assertStatus(201)->assertJsonPath('result.restored', true)->assertJsonPath('result.node.record_id', $a->record_id);

        $event = Event::create([
            'title' => 'Gamma', 'description' => 'Gamma', 'start_date' => '2026-03-14', 'end_date' => '2026-03-14',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        $this->as()->postJson($this->url('/nodes'), ['entity_type' => 'event', 'entity_id' => $event->record_id])
            ->assertStatus(201)->assertJsonPath('result.restored', false);
    }
}
