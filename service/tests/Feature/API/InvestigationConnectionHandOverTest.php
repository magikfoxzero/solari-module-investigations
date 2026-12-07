<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Core\Entity\DeletionLedger;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A connection is restored only next to two live nodes (INVEST-2's INVS-13 finding, the owner's
 * acceptance of 2026-12-06; CORE-RESTORE; verification/coverage/investigations.md INVS-14).
 *
 * A node's deletion takes its connections (InvestigationNode::$cascadeOnDelete, core's
 * DeletionLedger), and its restore brings them back. A connection to a node that was deleted on its
 * own AFTER that deletion came back too, pointing at a deleted node: the canvas drew an edge to
 * nothing. Now the connection names its nodes (InvestigationConnection::deletionEnds(), core's
 * HasDeletionEnds): its restore waits for a deleted node - the ledger hands it over to that node,
 * whose restore brings it back. (A node that is gone cannot leave a connection behind here: the
 * connection's foreign keys cascade, and the archive moves a node out only with the connections
 * naming it; core's ExactRestoreTest covers a gone end.) Through the routes (DELETE
 * /{id}/nodes/{nodeId}; the restore is POST /{id}/nodes with the same record).
 */
class InvestigationConnectionHandOverTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-handover-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-handover-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invhandoverowner',
            'email' => 'invhandoverowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-handover-investigation', 'title' => 'Case', 'case_number' => 'CASE-HANDOVER-001',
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

    private function deleteNode(InvestigationNode $node): void
    {
        $this->as()->deleteJson($this->url("/nodes/{$node->record_id}"))->assertStatus(200);
    }

    private function restoreNode(InvestigationNode $node): void
    {
        $this->as()->postJson($this->url('/nodes'), ['entity_type' => 'event', 'entity_id' => $node->entity_id])
            ->assertStatus(201)->assertJsonPath('result.message', 'Node restored successfully');
    }

    private function deleted(InvestigationConnection|InvestigationNode $row): bool
    {
        return (bool) DB::table($row->getTable())->where('record_id', $row->record_id)->value('deleted');
    }

    /** @return list<string> the connections the canvas shows */
    private function shown(): array
    {
        $ids = array_column($this->as()->getJson($this->url('/graph'))->assertStatus(200)->json('result.connections'), 'record_id');
        sort($ids);

        return $ids;
    }

    #[Test]
    public function test_a_connection_waits_for_its_other_node_deleted_after_and_comes_back_with_it(): void
    {
        [$a, $b] = [$this->node('Alpha', 0), $this->node('Beta', 300)];
        $link = $this->connect($a, $b);

        $this->deleteNode($a);            // takes the connection
        $this->deleteNode($b);            // on its own, after: the connection is already deleted
        $this->restoreNode($a);

        $this->assertFalse($this->deleted($a));
        $this->assertTrue($this->deleted($link), 'its other node is deleted: the connection is not restored');
        $this->assertSame([], $this->shown(), 'no edge to a deleted node');
        $this->assertSame([$b->getTable(), $b->record_id], DeletionLedger::takerOf(DB::connection(), $link->getTable(), $link->record_id),
            'it now waits for that node');

        $this->restoreNode($b);
        $this->assertFalse($this->deleted($link), 'back with the node it waited for');
        $this->assertSame([$link->record_id], $this->shown());
    }

    #[Test]
    public function test_either_order_of_the_restores_brings_the_connection_back_once_both_nodes_are_live(): void
    {
        [$a, $b] = [$this->node('Alpha', 0), $this->node('Beta', 300)];
        $link = $this->connect($b, $a);   // incoming to a this time

        $this->deleteNode($a);
        $this->deleteNode($b);
        $this->restoreNode($b);           // the other node first: the connection is a's deletion's
        $this->assertTrue($this->deleted($link));
        $this->restoreNode($a);
        $this->assertFalse($this->deleted($link));
    }
}
