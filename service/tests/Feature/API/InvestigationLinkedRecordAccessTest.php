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
use NewSolari\Investigations\Models\InvestigationNode;
use Tests\TestCase;

/**
 * A node links a record by id; whoever reads the canvas sees that record only when they may
 * read it themselves (MetaAppBase::canUserAccessLinkedEntity - show() masks the others as
 * "Restricted Entity"). The timeline and the AI endpoints resolved every node's record and used
 * it anyway: a collaborator on a shared investigation got the title and dates of the owner's
 * private event in GET /timeline, and an AI summary / correlation analysis / suggestion run of
 * its full text (TLA+ model verification/tla/authz, InvLinked, consumers investigation_timeline
 * and investigation_ai). Also: re-adding a removed node restored it with the record's title
 * without the check (MCDefectNodeRestore); a mind map matched titles against every node's
 * record (a reused node said what a restricted record is called); correlations got a
 * restricted node's tags; suggestions listed relationships between restricted records.
 */
class InvestigationLinkedRecordAccessTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET_TITLE = 'Owner-only meeting with the informant';

    private const SECRET_TEXT = 'the informant lives at the old mill';

    private const SECRET_DATE = '2026-03-14';

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private IdentityUser $collaborator;

    private Investigation $investigation;

    private InvestigationNode $secretNode;

    private InvestigationNode $publicNode;

    /** @var list<array> what the AI service was sent */
    private array $sentToAi = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'inv-linked-p1', 'name' => 'P1', 'description' => 't']);
        $permissions = [];
        foreach (['read', 'update'] as $action) {
            $permissions[] = Permission::create([
                'record_id' => (string) Str::uuid(),
                'name' => "investigations.{$action}",
                'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}",
                'permission_type' => 'action',
                'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id,
                'created_by' => 'system',
                'updated_by' => 'system',
            ]);
        }
        foreach (['owner', 'collaborator'] as $role) {
            $this->{$role} = IdentityUser::create([
                'record_id' => "inv-linked-{$role}",
                'partition_id' => $this->partition->record_id,
                'username' => "invlinked{$role}",
                'email' => "invlinked{$role}@example.com",
                'password_hash' => 'password',
                'is_active' => true,
            ]);
            foreach ($permissions as $permission) {
                $this->{$role}->assignPermission($permission);
            }
            $this->mayCreateRecords($this->{$role});
        }

        $this->investigation = Investigation::create([
            'record_id' => 'inv-linked-investigation',
            'title' => 'Shared case',
            'case_number' => 'CASE-LINKED-001',
            'partition_id' => $this->partition->record_id,
            'created_by' => $this->owner->record_id,
            'is_public' => false,
        ]);
        $this->investigation->shareWith($this->collaborator, $this->owner, 'write');

        $secret = Event::create([
            'title' => self::SECRET_TITLE,
            'description' => self::SECRET_TEXT,
            'start_date' => self::SECRET_DATE,
            'end_date' => self::SECRET_DATE,
            'partition_id' => $this->partition->record_id,
            'created_by' => $this->owner->record_id,
            'is_public' => false,
        ]);
        $public = Event::create([
            'title' => 'Public press conference',
            'description' => 'announced to everyone',
            'start_date' => '2026-04-01',
            'end_date' => '2026-04-01',
            'partition_id' => $this->partition->record_id,
            'created_by' => $this->owner->record_id,
            'is_public' => true,
        ]);
        $this->secretNode = $this->node($secret->record_id, 10);
        $this->publicNode = $this->node($public->record_id, 20);

        $record = function (string $method) {
            return function (...$args) use ($method) {
                $this->sentToAi[] = [$method => $args];

                return match ($method) {
                    'detectSemanticDuplicates' => ['duplicates' => []],
                    'suggestMissingConnections' => ['suggestions' => []],
                    default => ['overview' => 'ok', 'summary' => 'ok', 'keyPoints' => []],
                };
            };
        };
        $ai = \Mockery::mock(AIServiceInterface::class);
        foreach (['summarizeText', 'summarizeInvestigation', 'analyzeCorrelations', 'detectSemanticDuplicates', 'suggestMissingConnections'] as $method) {
            $ai->shouldReceive($method)->andReturnUsing($record($method));
        }
        $this->app->instance(AIServiceInterface::class, $ai);
    }

    private function node(string $eventId, int $x): InvestigationNode
    {
        return InvestigationNode::create([
            'investigation_id' => $this->investigation->record_id,
            'entity_type' => 'event',
            'entity_id' => $eventId,
            'x' => $x, 'y' => 0,
            'partition_id' => $this->partition->record_id,
        ]);
    }

    private function as(IdentityUser $user)
    {
        return $this->authenticateAs($user, $this->partition->record_id);
    }

    private function assertNothingSecretIn(string $text, string $where): void
    {
        foreach ([self::SECRET_TITLE, self::SECRET_TEXT, self::SECRET_DATE] as $secret) {
            $this->assertStringNotContainsString($secret, $text, "{$where} must not carry the owner's private event");
        }
    }

    public function test_the_timeline_leaves_out_records_the_reader_cannot_open(): void
    {
        $response = $this->as($this->collaborator)->getJson("/api/investigations/{$this->investigation->record_id}/timeline");
        $response->assertStatus(200);
        $this->assertNothingSecretIn($response->getContent(), 'the collaborator\'s timeline');
        $this->assertStringContainsString('Public press conference', $response->getContent());

        // the owner still sees both
        $own = $this->as($this->owner)->getJson("/api/investigations/{$this->investigation->record_id}/timeline");
        $own->assertStatus(200);
        $this->assertStringContainsString(self::SECRET_TITLE, $own->getContent());
    }

    public function test_ai_summaries_and_correlations_never_get_an_unreadable_record(): void
    {
        $id = $this->investigation->record_id;
        $this->as($this->collaborator)->postJson("/api/investigations/{$id}/ai/summarize")->assertStatus(200);
        $this->as($this->collaborator)->postJson("/api/investigations/{$id}/ai/correlations")->assertStatus(200);
        $this->as($this->collaborator)->postJson("/api/investigations/{$id}/ai/analyze-suggestions")->assertStatus(200);

        $sent = json_encode($this->sentToAi);
        $this->assertNotSame('[]', $sent, 'the AI service was called');
        $this->assertNothingSecretIn($sent, 'what the collaborator sends to the AI');
        $this->assertStringContainsString('announced to everyone', $sent, 'readable records are still analysed');
    }

    public function test_summarizing_a_node_needs_its_record_to_be_readable(): void
    {
        $this->as($this->collaborator)
            ->postJson("/api/investigations/{$this->investigation->record_id}/ai/summarize-node", ['node_id' => $this->secretNode->record_id])
            ->assertStatus(404); // as for a record that is not there
        $this->assertNothingSecretIn(json_encode($this->sentToAi), 'summarize-node');

        $this->as($this->owner)
            ->postJson("/api/investigations/{$this->investigation->record_id}/ai/summarize-node", ['node_id' => $this->secretNode->record_id])
            ->assertStatus(200);
        $this->assertStringContainsString(self::SECRET_TEXT, json_encode($this->sentToAi), 'the owner may summarise her own record');
    }

    public function test_re_adding_a_removed_node_needs_its_record_to_be_readable(): void
    {
        $id = $this->investigation->record_id;
        $readd = ['entity_type' => 'event', 'entity_id' => $this->secretNode->entity_id, 'x' => 5, 'y' => 5];

        // the owner removes the node of her private event; the collaborator (write share on the canvas,
        // who may not) adds that record again by its id - which the masked node showed
        $this->as($this->collaborator)
            ->deleteJson("/api/investigations/{$id}/nodes/{$this->secretNode->record_id}")
            ->assertStatus(403);
        $this->as($this->owner)
            ->deleteJson("/api/investigations/{$id}/nodes/{$this->secretNode->record_id}")
            ->assertStatus(200);
        $response = $this->as($this->collaborator)->postJson("/api/investigations/{$id}/nodes", $readd);
        $response->assertStatus(404);
        $this->assertNothingSecretIn($response->getContent(), 'the re-added node');
        $this->assertTrue(
            (bool) InvestigationNode::withoutGlobalScope('notDeleted')->find($this->secretNode->record_id)->deleted,
            'the node stays removed'
        );

        // the owner may put her own record back
        $own = $this->as($this->owner)->postJson("/api/investigations/{$id}/nodes", $readd);
        $own->assertStatus(201);
        $this->assertStringContainsString(self::SECRET_TITLE, $own->getContent());
    }

    public function test_a_mind_map_never_matches_the_title_of_an_unreadable_record(): void
    {
        $map = ['nodes' => [['id' => 'g1', 'content' => self::SECRET_TITLE, 'type' => 'note']], 'connections' => []];

        $response = $this->as($this->collaborator)->postJson("/api/investigations/{$this->investigation->record_id}/ai/apply-mindmap", $map);
        $response->assertStatus(200);
        $this->assertSame(0, $response->json('result.nodesReused'), 'a restricted record\'s title must not match');
        $this->assertStringNotContainsString($this->secretNode->record_id, $response->getContent());

        // for the owner the same title is her record's: its node is reused
        $own = $this->as($this->owner)->postJson("/api/investigations/{$this->investigation->record_id}/ai/apply-mindmap", $map);
        $own->assertStatus(200);
        $this->assertSame(1, $own->json('result.nodesReused'));
    }

    public function test_correlations_do_not_get_the_tags_of_a_restricted_node(): void
    {
        $this->secretNode->update(['tags' => ['informant-network']]);
        $url = "/api/investigations/{$this->investigation->record_id}/ai/correlations";

        $this->as($this->collaborator)->postJson($url)->assertStatus(200);
        $this->assertStringNotContainsString('informant-network', json_encode($this->sentToAi));

        $this->as($this->owner)->postJson($url)->assertStatus(200);
        $this->assertStringContainsString('informant-network', json_encode($this->sentToAi));
    }

    public function test_suggestions_leave_out_relationships_of_unreadable_records(): void
    {
        DB::table('entity_relationships')->insert([
            'record_id' => (string) Str::uuid(),
            'source_type' => 'event',
            'source_id' => $this->secretNode->entity_id,
            'target_type' => 'event',
            'target_id' => $this->publicNode->entity_id,
            'relationship_type' => 'secret_alliance',
            'partition_id' => $this->partition->record_id,
            'created_by' => $this->owner->record_id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $url = "/api/investigations/{$this->investigation->record_id}/ai/analyze-suggestions";

        $collaborator = $this->as($this->collaborator)->postJson($url);
        $collaborator->assertStatus(200);
        $this->assertStringNotContainsString('secret_alliance', $collaborator->getContent());

        $own = $this->as($this->owner)->postJson($url);
        $own->assertStatus(200);
        $this->assertStringContainsString('secret_alliance', $own->getContent(), 'readable records still get suggestions');
    }
}
