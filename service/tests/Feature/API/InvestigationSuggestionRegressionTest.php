<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use NewSolari\AIService\Contracts\AIServiceInterface;
use NewSolari\AIService\Support\AIResults;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationNode;
use Tests\TestCase;

/**
 * The counterexamples SuggestionNarrowingPropertyTest and MindMapApplyPropertyTest found
 * (INVS-04; INVEST, 2026-12-02), kept as plain tests. The AI is a Mockery double of the interface
 * answering through AIResults, as the real clients do; no provider is called.
 */
class InvestigationSuggestionRegressionTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private IdentityUser $collaborator;

    private Investigation $investigation;

    /** @var array<string, InvestigationNode> */
    private array $nodes = [];

    /** @var array<string, mixed> the AI's raw duplicate answer */
    private array $duplicates = [];

    /** @var array<string, mixed> the AI's raw connection answer */
    private array $suggestions = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-reg-p1', 'name' => 'P1', 'description' => 't']);
        $permissions = [];
        foreach (['read', 'update'] as $action) {
            $permissions[] = Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]);
        }
        foreach (['owner', 'collaborator'] as $role) {
            $this->{$role} = IdentityUser::create([
                'record_id' => "inv-reg-{$role}", 'partition_id' => $this->partition->record_id, 'username' => "invreg{$role}",
                'email' => "invreg{$role}@example.com", 'password_hash' => 'password', 'is_active' => true,
            ]);
            foreach ($permissions as $permission) {
                $this->{$role}->assignPermission($permission);
            }
            $this->mayCreateRecords($this->{$role});
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-reg-investigation', 'title' => 'Shared case', 'case_number' => 'CASE-REG-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        $this->investigation->shareWith($this->collaborator, $this->owner, 'write');
        // a, b, c: public (both read them); secret1, secret2: the owner's private ones
        foreach (['a' => true, 'b' => true, 'c' => true, 'secret1' => false, 'secret2' => false] as $name => $public) {
            $event = Event::create([
                'title' => "Event {$name}", 'description' => 'x', 'start_date' => '2026-02-01', 'end_date' => '2026-02-01',
                'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => $public,
            ]);
            $this->nodes[$name] = InvestigationNode::create([
                'investigation_id' => $this->investigation->record_id, 'entity_type' => 'event', 'entity_id' => $event->record_id,
                'x' => count($this->nodes) * 250, 'y' => 0, 'partition_id' => $this->partition->record_id,
                'label_override' => $public ? null : "Codename {$name}",
            ]);
        }

        $ai = \Mockery::mock(AIServiceInterface::class);
        $ai->shouldReceive('detectSemanticDuplicates')->andReturnUsing(fn () => AIResults::duplicates($this->duplicates));
        $ai->shouldReceive('suggestMissingConnections')->andReturnUsing(fn () => AIResults::connectionSuggestions($this->suggestions));
        $this->app->instance(AIServiceInterface::class, $ai);
    }

    private function id(string $name): string
    {
        return $this->nodes[$name]->record_id;
    }

    private function connect(string $from, string $to): void
    {
        InvestigationConnection::create([
            'investigation_id' => $this->investigation->record_id, 'from_node_id' => $this->id($from), 'to_node_id' => $this->id($to),
            'partition_id' => $this->partition->record_id,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function analyze(IdentityUser $user): array
    {
        $this->forgetGuards();
        $response = $this->authenticateAs($user, $this->partition->record_id)
            ->postJson("/api/investigations/{$this->investigation->record_id}/ai/analyze-suggestions");
        $response->assertStatus(200);

        return $response->json('result.suggestions');
    }

    public function test_an_ai_pair_of_one_node_is_not_offered_and_a_node_is_never_merged_into_itself(): void
    {
        $this->connect('a', 'b');
        $this->connect('c', 'a');
        $this->duplicates = ['duplicates' => [['id1' => $this->id('a'), 'id2' => $this->id('a'), 'confidence' => 0.9, 'reason' => 'same']]];
        $this->suggestions = ['suggestions' => [['fromId' => $this->id('b'), 'toId' => $this->id('b'), 'type' => 'knows']]];
        $this->assertSame([], $this->analyze($this->owner));

        // what the SPA would have sent for it: the node and its two connections were deleted
        $this->authenticateAs($this->owner, $this->partition->record_id)
            ->postJson("/api/investigations/{$this->investigation->record_id}/ai/accept-duplicate", ['keepNodeId' => $this->id('a'), 'deleteNodeId' => $this->id('a')])
            ->assertStatus(422);
        $this->assertNotNull(InvestigationNode::find($this->id('a')));
        $this->assertSame(2, InvestigationConnection::where('investigation_id', $this->investigation->record_id)->count());
    }

    public function test_ai_suggestions_never_name_a_node_whose_record_the_caller_may_not_read(): void
    {
        // both private records are "Restricted Entity" of one type to the AI: a duplicate, it says
        $this->duplicates = ['duplicates' => [
            ['id1' => $this->id('secret1'), 'id2' => $this->id('secret2'), 'confidence' => 0.95, 'reason' => 'both Restricted Entity'],
            ['id1' => $this->id('a'), 'id2' => $this->id('secret1'), 'confidence' => 0.9],
        ]];
        $this->suggestions = ['suggestions' => [['fromId' => $this->id('secret1'), 'toId' => $this->id('b'), 'type' => 'knows']]];
        $this->assertSame([], $this->analyze($this->collaborator));

        // the owner reads them: offered
        $this->assertCount(3, $this->analyze($this->owner));
    }

    public function test_one_suggestion_a_pair_of_related_records_and_none_for_a_record_related_to_itself(): void
    {
        $entity = fn (string $name): string => $this->nodes[$name]->entity_id;
        foreach ([['a', 'b', 'knows'], ['b', 'a', 'knows'], ['a', 'b', 'works_with'], ['c', 'c', 'knows']] as [$from, $to, $type]) {
            DB::table('entity_relationships')->insert([
                'record_id' => (string) Str::uuid(), 'source_type' => 'event', 'source_id' => $entity($from), 'target_type' => 'event',
                'target_id' => $entity($to), 'relationship_type' => $type, 'partition_id' => $this->partition->record_id,
                'created_by' => $this->owner->record_id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $suggestions = $this->analyze($this->owner);
        $this->assertCount(1, $suggestions);
        $this->assertSame('database_connection', $suggestions[0]['type']);
        $this->assertEqualsCanonicalizing([$this->id('a'), $this->id('b')], [$suggestions[0]['fromNode']['record_id'], $suggestions[0]['toNode']['record_id']]);
    }

    public function test_confidence_stays_in_zero_to_one_and_texts_fit_what_accept_takes(): void
    {
        $this->duplicates = ['duplicates' => [['id1' => $this->id('a'), 'id2' => $this->id('b'), 'confidence' => '1e400', 'reason' => '  ']]];
        $this->suggestions = ['suggestions' => [
            ['fromId' => $this->id('a'), 'toId' => $this->id('c'), 'type' => str_repeat('t', 80), 'label' => str_repeat('é', 150), 'confidence' => 95],
        ]];
        $suggestions = collect($this->analyze($this->owner))->keyBy('type');

        // AIResults::confidence() (ai-service, AI-04) reads "1e400" (INF: an encoding failure, a 500)
        // as none given, and 95 as 1: the suggestions keep its range
        $duplicate = $suggestions['semantic_duplicate'];
        $this->assertEquals(0.8, $duplicate['confidence'], 'INF: none given, the default');
        $this->assertSame('AI detected these entities may refer to the same thing', $duplicate['reason']);
        $connection = $suggestions['ai_connection'];
        $this->assertEquals(1.0, $connection['confidence'], '95 (a percentage): at most 1');
        $this->assertSame(str_repeat('t', 50), $connection['relationshipType']);
        $this->assertSame(str_repeat('é', 100), $connection['relationshipLabel']);

        // accepted as the SPA sends it
        $this->authenticateAs($this->owner, $this->partition->record_id)
            ->postJson("/api/investigations/{$this->investigation->record_id}/ai/accept-connection", [
                'fromNodeId' => $connection['fromNode']['record_id'], 'toNodeId' => $connection['toNode']['record_id'],
                'relationshipType' => $connection['relationshipType'], 'relationshipLabel' => $connection['relationshipLabel'],
            ])->assertStatus(200);
    }

    public function test_a_mind_map_connects_no_node_to_itself_nor_a_pair_twice_and_matches_no_masked_label(): void
    {
        $this->connect('a', 'b');
        $map = [
            'nodes' => [
                ['id' => 'm1', 'content' => 'Event a', 'type' => 'event'],          // reuses a
                ['id' => 'm2', 'content' => 'EVENT A ', 'type' => 'event'],         // reuses a too
                ['id' => 'm3', 'content' => 'Event b', 'type' => 'event'],          // reuses b
                ['id' => 'm4', 'content' => 'Codename secret1', 'type' => 'note'],  // a restricted node's label
            ],
            'connections' => [
                ['fromId' => 'm1', 'toId' => 'm2', 'label' => 'same'],             // a to a
                ['fromId' => 'm3', 'toId' => 'm1', 'label' => 'reverse of a-b'],   // b to a: a-b exists
                ['fromId' => 'm4', 'toId' => 'm4'],                                // to itself
                ['fromId' => 'm4', 'toId' => 'm3', 'label' => str_repeat('l', 80)], // 80 into a varchar(64)
            ],
        ];
        $response = $this->authenticateAs($this->collaborator, $this->partition->record_id)
            ->postJson("/api/investigations/{$this->investigation->record_id}/ai/apply-mindmap", $map);
        $response->assertStatus(200);
        $this->assertSame(1, $response->json('result.nodesCreated'), 'Codename secret1 is a new note: the masked label matched nothing');
        $this->assertNotContains($this->id('secret1'), array_column($response->json('result.reusedNodes'), 'id'));
        $this->assertSame(1, $response->json('result.connectionsCreated'));
        $this->assertSame(3, $response->json('result.connectionsSkipped'));

        $created = InvestigationConnection::find($response->json('result.connections.0.id'));
        $this->assertNotNull($created);
        $this->assertSame([$response->json('result.nodes.0.id'), $this->id('b'), str_repeat('l', 64)],
            [$created->from_node_id, $created->to_node_id, $created->relationship_type]);
        foreach (InvestigationConnection::where('investigation_id', $this->investigation->record_id)->get() as $connection) {
            $this->assertNotSame($connection->from_node_id, $connection->to_node_id);
        }
    }
}
