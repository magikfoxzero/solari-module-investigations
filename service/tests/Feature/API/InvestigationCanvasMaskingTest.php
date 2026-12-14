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
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A node whose record the viewer may not read is shown masked ("Restricted Entity": no notes,
 * tags or label). GET /api/investigations/{id} returned the raw nodes and connections next to
 * the masked visible_nodes, so the restricted node's notes, tags and label_override, and the
 * label and notes of its connections, were in the response anyway; index/export with_relations
 * and /graph too. And GET /{id}/relationships/existing returned the relationship rows of any
 * record id the caller named, readable or not (2026-11-29, verification/README.md).
 */
class InvestigationCanvasMaskingTest extends TestCase
{
    use RefreshDatabase;

    /** what the owner wrote on the canvas about her private record */
    private const SECRETS = ['informant-codename-kestrel', 'meets-at-the-old-mill', 'tag-surveillance', 'bribery-channel', 'paid-in-cash'];

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private IdentityUser $collaborator;

    private Investigation $investigation;

    private Event $secret;

    private Event $public;

    private InvestigationNode $secretNode;

    private InvestigationNode $publicNode;

    private InvestigationNode $otherNode;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'inv-mask-p1', 'name' => 'P1', 'description' => 't']);
        $permissions = [];
        foreach (['read', 'update', 'export'] as $action) {
            $permissions[] = Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]);
        }
        foreach (['owner', 'collaborator'] as $role) {
            $this->{$role} = IdentityUser::create([
                'record_id' => "inv-mask-{$role}", 'partition_id' => $this->partition->record_id, 'username' => "invmask{$role}",
                'email' => "invmask{$role}@example.com", 'password_hash' => 'password', 'is_active' => true,
            ]);
            foreach ($permissions as $permission) {
                $this->{$role}->assignPermission($permission);
            }
        }

        $this->investigation = Investigation::create([
            'record_id' => 'inv-mask-investigation', 'title' => 'Shared case', 'case_number' => 'CASE-MASK-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        $this->investigation->shareWith($this->collaborator, $this->owner, 'write');

        $event = fn (string $title, bool $public) => Event::create([
            'title' => $title, 'description' => $title, 'start_date' => '2026-04-01', 'end_date' => '2026-04-01',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => $public,
        ]);
        $this->secret = $event('Owner-only meeting', false);
        $this->public = $event('Public press conference', true);
        $other = $event('Public rally', true);

        $node = fn (Event $e, int $x, array $extra = []) => InvestigationNode::create(array_merge([
            'investigation_id' => $this->investigation->record_id, 'entity_type' => 'event', 'entity_id' => $e->record_id,
            'x' => $x, 'y' => 0, 'partition_id' => $this->partition->record_id,
        ], $extra));
        $this->secretNode = $node($this->secret, 10, [
            'label_override' => 'informant-codename-kestrel', 'notes' => 'meets-at-the-old-mill', 'tags' => ['tag-surveillance'],
        ]);
        $this->publicNode = $node($this->public, 200, ['notes' => 'visible-node-note']);
        $this->otherNode = $node($other, 400);

        $connection = fn (InvestigationNode $from, InvestigationNode $to, array $extra) => InvestigationConnection::create(array_merge([
            'investigation_id' => $this->investigation->record_id, 'from_node_id' => $from->record_id, 'to_node_id' => $to->record_id,
            'partition_id' => $this->partition->record_id, 'color' => '#ff0000',
        ], $extra));
        $connection($this->publicNode, $this->secretNode, [
            'relationship_label' => 'bribery-channel', 'notes' => 'paid-in-cash', 'relationship_type' => 'financial',
            'sentiment' => 'negative', 'weight' => 9,
        ]);
        $connection($this->publicNode, $this->otherNode, ['relationship_label' => 'same-organiser', 'notes' => 'visible-connection-note']);
    }

    private function as(IdentityUser $user)
    {
        return $this->authenticateAs($user, $this->partition->record_id);
    }

    private function assertNoSecrets(string $body, string $where): void
    {
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $body, "{$where}: what was written about the restricted record");
        }
    }

    public function test_show_masks_restricted_nodes_and_their_connections_everywhere_in_the_response(): void
    {
        $response = $this->as($this->collaborator)->getJson("/api/investigations/{$this->investigation->record_id}");
        $response->assertStatus(200);
        $this->assertNoSecrets($response->getContent(), 'show');

        $inv = $response->json('result.investigation');
        $this->assertSame($inv['visible_nodes'], $inv['nodes'], 'one masked list');
        $byId = collect($inv['nodes'])->keyBy('record_id');
        $this->assertCount(3, $byId, 'the restricted node keeps its place on the canvas');
        $this->assertSame('restricted', $byId[$this->secretNode->record_id]['display_mode']);
        $this->assertSame($this->secret->record_id, $byId[$this->secretNode->record_id]['entity_id']);
        $this->assertSame('visible-node-note', $byId[$this->publicNode->record_id]['notes'], 'readable nodes are whole');

        $connections = collect($inv['connections'])->keyBy('to_node_id');
        $this->assertCount(2, $connections, 'the connection to the restricted node is still drawn');
        $masked = $connections[$this->secretNode->record_id];
        $this->assertSame('#ff0000', $masked['color']);
        foreach (['relationship_label', 'notes', 'relationship_type', 'sentiment', 'weight'] as $field) {
            $this->assertNull($masked[$field], "a connection to a restricted node: no {$field}");
        }
        $this->assertSame('same-organiser', $connections[$this->otherNode->record_id]['relationship_label']);
        $this->assertSame('visible-connection-note', $connections[$this->otherNode->record_id]['notes']);

        // the owner sees everything, and nothing was written to the stored rows
        $own = $this->as($this->owner)->getJson("/api/investigations/{$this->investigation->record_id}");
        foreach (self::SECRETS as $secret) {
            $this->assertStringContainsString($secret, $own->getContent());
        }
    }

    public function test_graph_index_and_export_mask_them_too(): void
    {
        $id = $this->investigation->record_id;
        $graph = $this->as($this->collaborator)->getJson("/api/investigations/{$id}/graph");
        $graph->assertStatus(200);
        $this->assertNoSecrets($graph->getContent(), 'graph');
        $this->assertCount(2, $graph->json('result.connections'));
        $this->assertContains('same-organiser', collect($graph->json('result.connections'))->pluck('relationship_properties.label')->all());

        $index = $this->as($this->collaborator)->getJson('/api/investigations?with_relations=1');
        $index->assertStatus(200);
        $this->assertSame([$id], collect($index->json('result.investigations'))->pluck('record_id')->all());
        $this->assertNoSecrets($index->getContent(), 'index with_relations');
        $this->assertCount(3, $index->json('result.investigations.0.nodes'));

        $export = $this->as($this->collaborator)->getJson('/api/investigations/export?with_relations=1');
        $export->assertStatus(200);
        $this->assertNoSecrets($export->getContent(), 'export with_relations');
        $this->assertCount(2, $export->json('result.investigations.0.connections'));

        $this->assertStringContainsString('bribery-channel', $this->as($this->owner)->getJson("/api/investigations/{$id}/graph")->getContent());
    }

    /**
     * The search returns the cases as stored, unmasked, so it must never load their canvas:
     * InvestigationsPlugin::getInvestigationsQuery() loads nodes and connections only when asked
     * (MUT8-INV, 2026-12-08: a default of true there put the restricted node's notes in every
     * search result, and no test noticed).
     */
    #[Test]
    public function test_search_results_carry_no_nodes_or_connections(): void
    {
        $search = $this->as($this->collaborator)->getJson('/api/investigations/search?q=Shared');
        $search->assertOk();
        $this->assertSame([$this->investigation->record_id], collect($search->json('result.investigations'))->pluck('record_id')->all());
        $this->assertArrayNotHasKey('nodes', $search->json('result.investigations.0'));
        $this->assertArrayNotHasKey('connections', $search->json('result.investigations.0'));
        $this->assertNoSecrets($search->getContent(), 'search');
    }

    /**
     * A connection's drawing and relationship properties (visual_properties,
     * relationship_properties) come with the graph, which draws them; show and the list send the
     * connection's own fields only (InvestigationsController::maskedCanvas(), $withProperties).
     */
    #[Test]
    public function test_only_the_graph_sends_the_connections_drawing_properties(): void
    {
        $id = $this->investigation->record_id;
        $lists = [
            'show' => $this->as($this->owner)->getJson("/api/investigations/{$id}")->assertOk()->json('result.investigation.connections'),
            'index' => $this->as($this->owner)->getJson('/api/investigations?with_relations=1')->assertOk()->json('result.investigations.0.connections'),
        ];
        foreach ($lists as $where => $connections) {
            $this->assertCount(2, $connections, $where);
            foreach ($connections as $connection) {
                $this->assertArrayNotHasKey('visual_properties', $connection, $where);
                $this->assertArrayNotHasKey('relationship_properties', $connection, $where);
            }
        }

        $graph = $this->as($this->owner)->getJson("/api/investigations/{$id}/graph")->assertOk()->json('result.connections');
        $this->assertCount(2, $graph);
        foreach ($graph as $connection) {
            $this->assertArrayHasKey('visual_properties', $connection);
            $this->assertArrayHasKey('relationship_properties', $connection);
        }
    }

    public function test_existing_relationships_need_the_named_record_to_be_readable(): void
    {
        $private = Event::create([
            'title' => 'Owner-only plan', 'description' => 'x', 'start_date' => '2026-05-01', 'end_date' => '2026-05-01',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        $link = function (string $from, string $to, string $type) {
            DB::table('entity_relationships')->insert([
                'record_id' => (string) Str::uuid(), 'source_type' => 'event', 'source_id' => $from, 'target_type' => 'event',
                'target_id' => $to, 'relationship_type' => $type, 'partition_id' => $this->partition->record_id,
                'created_by' => $this->owner->record_id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        };
        $link($private->record_id, $this->public->record_id, 'plan_targets');      // a record not on the canvas
        $link($this->secret->record_id, $this->public->record_id, 'secret_meeting'); // the restricted node's record
        $url = fn (string $eventId) => "/api/investigations/{$this->investigation->record_id}/relationships/existing?entity_type=event&entity_id={$eventId}";

        foreach ([$private->record_id, $this->secret->record_id] as $unreadable) {
            $response = $this->as($this->collaborator)->getJson($url($unreadable));
            $response->assertStatus(403);
            $this->assertStringNotContainsString('plan_targets', $response->getContent());
            $this->assertStringNotContainsString('secret_meeting', $response->getContent());
        }
        $this->as($this->collaborator)->getJson($url((string) Str::uuid()))->assertStatus(404);

        // the owner may read hers
        $own = $this->as($this->owner)->getJson($url($private->record_id));
        $own->assertStatus(200);
        $this->assertSame(['plan_targets'], collect($own->json('result.relationships'))->pluck('relationship_type')->all());

        // a readable record: its rows, the restricted end by type and id (as a relationship listing keeps it)
        $public = $this->as($this->collaborator)->getJson($url($this->public->record_id));
        $public->assertStatus(200);
        $this->assertSame(['secret_meeting'], collect($public->json('result.relationships'))->pluck('relationship_type')->all());
        $this->assertStringNotContainsString('Owner-only', $public->getContent(), 'no record content');
    }
}
