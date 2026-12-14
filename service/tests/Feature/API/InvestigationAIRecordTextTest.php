<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use NewSolari\AIService\Contracts\AIServiceInterface;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What the AI is sent about a node: the text of its record when the caller may read that record,
 * nothing of a record the caller may not read (InvestigationAIController::nodeContentFor(),
 * SuggestionAnalysisService::entitiesForAI() / resolveNodeEntity(); MUT8-INV, 2026-12-08:
 * no test read what a readable node sends, so sending nothing at all passed). The AI is a
 * Mockery double that keeps what it is given; no provider is called.
 */
class InvestigationAIRecordTextTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $collaborator;

    private Investigation $investigation;

    private InvestigationNode $readable;

    private InvestigationNode $restricted;

    /** @var array<string, array<int, array<string, mixed>>> what each AI call was given, by method */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-aitext-p1', 'name' => 'P1', 'description' => 't']);
        $permissions = [];
        foreach (['read', 'update'] as $action) {
            $permissions[] = Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]);
        }
        $user = function (string $role) use ($permissions): IdentityUser {
            $user = IdentityUser::create([
                'record_id' => "inv-aitext-{$role}", 'partition_id' => $this->partition->record_id, 'username' => "invaitext{$role}",
                'email' => "invaitext{$role}@example.com", 'password_hash' => 'password', 'is_active' => true,
            ]);
            foreach ($permissions as $permission) {
                $user->assignPermission($permission);
            }

            return $user;
        };
        $owner = $user('owner');
        $this->collaborator = $user('collaborator');
        $this->investigation = Investigation::create([
            'record_id' => 'inv-aitext-investigation', 'title' => 'Shared case', 'case_number' => 'CASE-AITEXT-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $owner->record_id, 'is_public' => false,
        ]);
        $this->investigation->shareWith($this->collaborator, $owner, 'write');

        $node = function (string $title, bool $public, int $x) use ($owner): InvestigationNode {
            $event = Event::create([
                'title' => $title, 'description' => "{$title} notes", 'start_date' => '2026-02-01', 'end_date' => '2026-02-01',
                'partition_id' => $this->partition->record_id, 'created_by' => $owner->record_id, 'is_public' => $public,
            ]);

            return InvestigationNode::create([
                'investigation_id' => $this->investigation->record_id, 'entity_type' => 'event', 'entity_id' => $event->record_id,
                'x' => $x, 'y' => 0, 'partition_id' => $this->partition->record_id, 'label_override' => "{$title} label",
            ]);
        };
        $this->readable = $node('Harbour briefing', true, 0);
        $this->restricted = $node('Informant meeting', false, 300);

        $ai = \Mockery::mock(AIServiceInterface::class);
        $keep = function (string $method, array $result) {
            return function (array $given) use ($method, $result): array {
                $this->sent[$method] = $given;

                return $result;
            };
        };
        $ai->shouldReceive('summarizeInvestigation')->andReturnUsing($keep('summarizeInvestigation', [
            'overview' => 'o', 'totalNodes' => 2, 'totalConnections' => 0, 'mainThemes' => [], 'suggestions' => [],
        ]));
        $ai->shouldReceive('detectSemanticDuplicates')->andReturnUsing($keep('detectSemanticDuplicates', ['duplicates' => []]));
        $ai->shouldReceive('suggestMissingConnections')->andReturnUsing($keep('suggestMissingConnections', ['suggestions' => []]));
        $this->app->instance(AIServiceInterface::class, $ai);
    }

    /** @param array<int, array<string, mixed>> $entities @return array<string, string> node id => content */
    private static function contentById(array $entities): array
    {
        $content = [];
        foreach ($entities as $entity) {
            $content[(string) $entity['id']] = (string) $entity['content'];
        }

        return $content;
    }

    private function postToCase(string $path)
    {
        return $this->authenticateAs($this->collaborator, $this->partition->record_id)
            ->postJson("/api/investigations/{$this->investigation->record_id}/ai/{$path}");
    }

    #[Test]
    public function test_the_summary_is_sent_the_readable_records_text_and_nothing_of_the_others(): void
    {
        $this->postToCase('summarize')->assertOk();

        $content = self::contentById($this->sent['summarizeInvestigation']);
        $this->assertStringContainsString('Harbour briefing', $content[$this->readable->record_id], 'the record, not the node label');
        $this->assertStringContainsString('Harbour briefing notes', $content[$this->readable->record_id]);
        $this->assertSame('Restricted Entity', $content[$this->restricted->record_id]);
    }

    #[Test]
    public function test_the_suggestion_analysis_is_sent_the_readable_records_text_and_nothing_of_the_others(): void
    {
        $this->postToCase('analyze-suggestions')->assertOk();

        foreach (['detectSemanticDuplicates', 'suggestMissingConnections'] as $method) {
            $this->assertArrayHasKey($method, $this->sent, "{$method} was asked");
            $content = self::contentById($this->sent[$method]);
            $this->assertStringContainsString('Harbour briefing notes', $content[$this->readable->record_id], $method);
            $this->assertSame('', $content[$this->restricted->record_id], $method);
            $this->assertStringNotContainsString('Informant meeting', json_encode($this->sent[$method]) ?: '', $method);
        }
    }
}
