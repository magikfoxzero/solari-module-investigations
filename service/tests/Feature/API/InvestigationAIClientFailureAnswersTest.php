<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use NewSolari\AIService\Contracts\AIServiceInterface;
use NewSolari\AIService\Exceptions\AIServiceException;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * An AI client that fails (AIServiceException) while an AI tool works is answered with the client's
 * message for the user - 503 for the five tools whose purpose is the AI; for the suggestion analysis
 * 503 when a retry may help, else 400 - and logged once with what failed: the client's own message,
 * the user's message, whether a retry may help, and the case (the suggestion analysis: the two
 * messages). The client is a Mockery double: no provider is called.
 */
class InvestigationAIClientFailureAnswersTest extends TestCase
{
    use RefreshDatabase;

    private const INTERNAL = 'provider answered 529 overloaded (internal detail)';

    private const FOR_USER = 'The AI service is busy - please try again in a minute';

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    private InvestigationNode $node;

    private bool $retryable = false;

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> level, message, context */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-aifail-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-aifail-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invaifailowner',
            'email' => 'invaifailowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-aifail-investigation', 'title' => 'Case', 'case_number' => 'CASE-AIFAIL-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        foreach (['Meeting at the harbour' => 10, 'Meeting at the old mill' => 400] as $title => $x) {
            $event = Event::create([
                'title' => $title, 'description' => 'notes about '.$title, 'start_date' => '2026-03-14', 'end_date' => '2026-03-14',
                'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
            ]);
            $this->node = InvestigationNode::create([
                'investigation_id' => $this->investigation->record_id, 'entity_type' => 'event', 'entity_id' => $event->record_id,
                'x' => $x, 'y' => 0, 'partition_id' => $this->partition->record_id,
            ]);
        }

        Log::listen(function (MessageLogged $message): void {
            $context = $message->context;
            unset($context['request_id']); // every entry's (core's request context), not the action's
            $this->logged[] = [$message->level, $message->message, $context];
        });
    }

    #[Test]
    public function test_a_client_failure_in_an_ai_tool_is_a_503_with_the_users_message_logged_with_what_failed(): void
    {
        $failing = function (): never {
            throw new AIServiceException(self::INTERNAL, self::FOR_USER, $this->retryable);
        };
        $ai = \Mockery::mock(AIServiceInterface::class);
        foreach (['summarizeText', 'summarizeFile', 'summarizeInvestigation', 'analyzeCorrelations', 'generateMindMap'] as $method) {
            $ai->shouldReceive($method)->andReturnUsing($failing);
        }
        $this->app->instance(AIServiceInterface::class, $ai);
        $file = static fn (): UploadedFile => UploadedFile::fake()->createWithContent('notes.txt', "witness statement\nthe car was blue\n");

        foreach ([
            'summarize-node' => ['AI summarize node failed', fn () => $this->as()->postJson($this->url('summarize-node'), ['node_id' => $this->node->record_id])],
            'summarize-file' => ['AI summarize file failed', fn () => $this->as()->post($this->url('summarize-file'), ['file' => $file()], ['Accept' => 'application/json'])],
            'summarize' => ['AI summarize investigation failed', fn () => $this->as()->postJson($this->url('summarize'))],
            'correlations' => ['AI analyze correlations failed', fn () => $this->as()->postJson($this->url('correlations'))],
            'generate' => ['AI generate mind map failed', fn () => $this->as()->post($this->url('generate'), ['file' => $file()], ['Accept' => 'application/json'])],
        ] as $tool => [$logMessage, $send]) {
            foreach ([false, true] as $retryable) {
                $this->retryable = $retryable;
                $this->logged = [];

                $this->assertAnswer(503, $send(), "{$tool}, retryable ".var_export($retryable, true));
                $this->assertSame([['error', $logMessage, [
                    'error' => self::INTERNAL, 'user_message' => self::FOR_USER, 'retryable' => $retryable,
                    'investigation_id' => $this->investigation->record_id,
                ]]], $this->entriesAtLeastWarning(), $tool);
            }
        }
    }

    #[Test]
    public function test_a_client_that_cannot_start_the_suggestion_analysis_is_logged_as_a_warning_with_both_messages(): void
    {
        foreach ([[false, 400], [true, 503]] as [$retryable, $status]) {
            $this->app->bind(AIServiceInterface::class, static fn () => throw new AIServiceException(self::INTERNAL, self::FOR_USER, $retryable));
            $this->logged = [];

            $this->assertAnswer($status, $this->as()->postJson($this->url('analyze-suggestions')), 'retryable '.var_export($retryable, true));
            $this->assertSame([['warning', 'AI suggestion analysis failed', [
                'error' => self::INTERNAL, 'user_message' => self::FOR_USER,
            ]]], $this->entriesAtLeastWarning());
        }
    }

    /** @return list<array{0: string, 1: string, 2: array<string, mixed>}> the entries at warning level or above */
    private function entriesAtLeastWarning(): array
    {
        return array_values(array_filter($this->logged, static fn (array $entry): bool => in_array($entry[0], ['warning', 'error', 'critical', 'alert', 'emergency'], true)));
    }

    private function assertAnswer(int $status, TestResponse $response, string $what): void
    {
        $this->assertSame(['value' => false, 'result' => self::FOR_USER, 'code' => $status], $response->json(), $what);
        $response->assertStatus($status);
    }

    private function url(string $tool): string
    {
        return "/api/investigations/{$this->investigation->record_id}/ai/{$tool}";
    }

    private function as(): static
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }
}
