<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event as EventBus;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use NewSolari\AIService\Contracts\AIServiceInterface;
use NewSolari\AIService\Services\ClaudeAIService;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use Tests\TestCase;

/**
 * With the AI provider unavailable (no credentials: what core's RouteSweep sets), the AI
 * endpoints whose purpose is AI - summarize a node, a file, the investigation; correlations; the
 * mind map - answer 503 with the core error shape, logged once. ClaudeAIService threw from its
 * constructor: a RuntimeException that each action's catch (\Exception) answered 500 with an
 * error log and the trace (2026-11-30, core's TenantIsolationPropertyTest). The suggestion analysis
 * only optionally uses AI (exact matching first): it still answers.
 */
class AiProviderUnavailableTest extends TestCase
{
    use RefreshDatabase;

    private const UNAVAILABLE = 'The AI service is unavailable - please try again later';

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    private InvestigationNode $node;

    /** @var list<array{0: string, 1: string}> level, message */
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-ai-down-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-ai-down-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invaidownowner',
            'email' => 'invaidownowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-ai-down-investigation', 'title' => 'Case', 'case_number' => 'CASE-AI-DOWN-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        foreach (['Meeting at the harbour' => 10, 'Meeting at the old mill' => 20] as $title => $x) {
            $event = Event::create([
                'title' => $title, 'description' => 'notes about '.$title, 'start_date' => '2026-03-14', 'end_date' => '2026-03-14',
                'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
            ]);
            $this->node = InvestigationNode::create([
                'investigation_id' => $this->investigation->record_id, 'entity_type' => 'event', 'entity_id' => $event->record_id,
                'x' => $x, 'y' => 0, 'partition_id' => $this->partition->record_id,
            ]);
        }

        // the AI provider unavailable as core's RouteSweep has it: no credentials (the suite's
        // .env may hold a key), the local client bound
        config(['services.anthropic.api_key' => null]);
        $this->app->singleton(AIServiceInterface::class, ClaudeAIService::class);
        $this->app->forgetInstance(ClaudeAIService::class);

        EventBus::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logs[] = [$event->level, $event->message];
        });
    }

    private function url(string $action): string
    {
        $this->logs = [];

        return "/api/investigations/{$this->investigation->record_id}/ai/{$action}";
    }

    private function as()
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }

    private function assertUnavailable(TestResponse $response, string $what): void
    {
        $response->assertStatus(503)->assertExactJson(['value' => false, 'result' => self::UNAVAILABLE, 'code' => 503]);
        $logged = array_values(array_map(fn (array $l): string => $l[0].' '.$l[1], array_filter($this->logs,
            fn (array $l): bool => str_contains($l[1], 'unavailable') || in_array($l[0], ['error', 'critical', 'alert', 'emergency'], true))));
        $this->assertSame(['warning The AI service is unavailable'], $logged, $what.': logged once, no error');
    }

    public function test_summarize_node_answers_503(): void
    {
        $this->assertUnavailable($this->as()->postJson($this->url('summarize-node'), ['node_id' => $this->node->record_id]), 'summarize-node');
    }

    public function test_summarize_file_answers_503(): void
    {
        $file = UploadedFile::fake()->createWithContent('notes.txt', "witness statement\nthe car was blue\n");
        $this->assertUnavailable($this->as()->post($this->url('summarize-file'), ['file' => $file], ['Accept' => 'application/json']), 'summarize-file');
    }

    public function test_summarize_investigation_answers_503(): void
    {
        $this->assertUnavailable($this->as()->postJson($this->url('summarize')), 'summarize');
    }

    public function test_correlations_answer_503(): void
    {
        $this->assertUnavailable($this->as()->postJson($this->url('correlations')), 'correlations');
    }

    public function test_the_mind_map_answers_503(): void
    {
        $file = UploadedFile::fake()->createWithContent('notes.txt', "witness statement\nthe car was blue\n");
        $this->assertUnavailable($this->as()->post($this->url('generate'), ['file' => $file], ['Accept' => 'application/json']), 'generate');
    }

    public function test_the_suggestion_analysis_works_without_ai(): void
    {
        $this->as()->postJson($this->url('analyze-suggestions'))->assertOk();
    }
}
