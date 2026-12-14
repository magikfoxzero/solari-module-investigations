<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\AIService\Contracts\AIServiceInterface;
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
 * What accepting a suggestion writes (InvestigationAIController::acceptConnectionSuggestion(),
 * acceptDuplicateSuggestion(), SuggestionAnalysisService::mergeNodes(); MUT8-INV, 2026-12-08:
 * mutation testing found these unchecked):
 *
 * - an accepted connection has the type and label sent, else "related_to" / "Related To", and the
 *   answer is the stored connection;
 * - it is refused only when the same two nodes are already connected, either way round: other
 *   connections of either node do not count;
 * - a merge drops the duplicate's connection to the kept node and the ones the kept node already
 *   has, itself: when the duplicate's record is added to the canvas again, it comes back without
 *   them (its deletion took none of them, core's DeletionLedger).
 *
 * The AI service fails any call: accepting asks it nothing.
 */
class InvestigationAcceptSuggestionTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-accept-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-accept-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invacceptowner',
            'email' => 'invacceptowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-accept-investigation', 'title' => 'Case', 'case_number' => 'CASE-ACCEPT-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        $this->app->instance(AIServiceInterface::class, \Mockery::mock(AIServiceInterface::class));
    }

    private function postToCase(string $path, array $body)
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id)
            ->postJson("/api/investigations/{$this->investigation->record_id}{$path}", $body);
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

    private function isDeleted(InvestigationConnection $connection): bool
    {
        return (bool) DB::table($connection->getTable())->where('record_id', $connection->record_id)->value('deleted');
    }

    #[Test]
    public function test_an_accepted_connection_has_the_type_and_label_sent_or_the_defaults(): void
    {
        [$a, $b, $c] = [$this->node('Alpha', 0), $this->node('Beta', 300), $this->node('Gamma', 600)];

        $sent = $this->postToCase('/ai/accept-connection', [
            'fromNodeId' => $a->record_id, 'toNodeId' => $b->record_id, 'relationshipType' => 'financial', 'relationshipLabel' => 'Paid',
        ])->assertOk();
        $stored = InvestigationConnection::query()->where('from_node_id', $a->record_id)->where('to_node_id', $b->record_id)->firstOrFail();
        $this->assertSame(['financial', 'Paid'], [$stored->relationship_type, $stored->relationship_label]);
        $this->assertSame($stored->record_id, $sent->json('result.connection.record_id'), 'the answer is the stored connection');
        $this->assertSame([$a->record_id, $b->record_id, 'financial', 'Paid'], [
            $sent->json('result.connection.from_node_id'), $sent->json('result.connection.to_node_id'),
            $sent->json('result.connection.relationship_type'), $sent->json('result.connection.relationship_label'),
        ]);

        $this->postToCase('/ai/accept-connection', ['fromNodeId' => $b->record_id, 'toNodeId' => $c->record_id])->assertOk()
            ->assertJsonPath('result.connection.relationship_type', 'related_to')
            ->assertJsonPath('result.connection.relationship_label', 'Related To');
        $default = InvestigationConnection::query()->where('from_node_id', $b->record_id)->where('to_node_id', $c->record_id)->firstOrFail();
        $this->assertSame(['related_to', 'Related To'], [$default->relationship_type, $default->relationship_label]);
    }

    #[Test]
    public function test_a_connection_is_refused_only_between_nodes_already_connected(): void
    {
        [$a, $b, $c, $d] = [$this->node('Alpha', 0), $this->node('Beta', 300), $this->node('Gamma', 600), $this->node('Delta', 900)];
        $this->connect($a, $c); // from the new connection's source to another node
        $this->connect($d, $a); // into the new connection's source from another node
        $this->connect($b, $d); // from its target
        $this->connect($c, $b); // into its target

        $this->postToCase('/ai/accept-connection', ['fromNodeId' => $a->record_id, 'toNodeId' => $b->record_id])->assertOk();

        foreach ([[$a, $b], [$b, $a]] as [$from, $to]) {
            $this->postToCase('/ai/accept-connection', ['fromNodeId' => $from->record_id, 'toNodeId' => $to->record_id])
                ->assertStatus(409)->assertJsonPath('result', 'Connection already exists between these nodes');
        }
        $this->assertSame(5, InvestigationConnection::query()->where('investigation_id', $this->investigation->record_id)->count());
    }

    #[Test]
    public function test_a_merged_duplicate_added_again_comes_back_without_the_connections_the_merge_dropped(): void
    {
        [$keep, $duplicate, $x, $y] = [$this->node('Kept', 0), $this->node('Duplicate', 300), $this->node('X', 600), $this->node('Y', 900)];
        $between = $this->connect($keep, $duplicate); // becomes kept-to-kept: dropped
        $keptHasIt = $this->connect($keep, $x);
        $twin = $this->connect($duplicate, $x);       // kept already has it: dropped
        $moved = $this->connect($y, $duplicate);      // handed to the kept node

        $this->postToCase('/ai/accept-duplicate', ['keepNodeId' => $keep->record_id, 'deleteNodeId' => $duplicate->record_id])
            ->assertOk()->assertJsonPath('result.transferredConnections', 1);
        $this->assertTrue($this->isDeleted($between));
        $this->assertTrue($this->isDeleted($twin));
        $this->assertFalse($this->isDeleted($keptHasIt));
        $this->assertSame([$y->record_id, $keep->record_id], [$moved->fresh()?->from_node_id, $moved->fresh()?->to_node_id]);

        // the duplicate's record added again: the node is restored with nothing its merge dropped
        $this->postToCase('/nodes', ['entity_type' => 'event', 'entity_id' => $duplicate->entity_id, 'x' => 40, 'y' => 50])
            ->assertStatus(201)->assertJsonPath('result.restored', true)->assertJsonPath('result.node.record_id', $duplicate->record_id);
        $this->assertTrue($this->isDeleted($between), 'the connection between the two stays dropped');
        $this->assertTrue($this->isDeleted($twin), 'the connection the kept node already had stays dropped');
        $live = InvestigationConnection::query()->where('investigation_id', $this->investigation->record_id)->pluck('record_id')->sort()->values()->all();
        $expected = [$keptHasIt->record_id, $moved->record_id];
        sort($expected);
        $this->assertSame($expected, $live);
    }
}
