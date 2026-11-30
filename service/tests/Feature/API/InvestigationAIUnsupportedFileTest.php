<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use NewSolari\AIService\Contracts\AIServiceInterface;
use NewSolari\AIService\Exceptions\UnsupportedFileException;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use Tests\TestCase;

/**
 * The AI service refuses a file whose content is not what it claims (e.g. text named .png) with
 * UnsupportedFileException, which is never retryable. The investigations AI endpoints must answer
 * that with 422 and the service's user message, not 503 ("try again later").
 */
class InvestigationAIUnsupportedFileTest extends TestCase
{
    use RefreshDatabase;

    private const USER_MESSAGE = 'This file is not a supported image or PDF.';

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'inv-unsupported-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-unsupported-owner',
            'partition_id' => $this->partition->record_id,
            'username' => 'invunsupportedowner',
            'email' => 'invunsupportedowner@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(),
                'name' => "investigations.{$action}",
                'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}",
                'permission_type' => 'action',
                'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id,
                'created_by' => 'system',
                'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-unsupported-investigation',
            'title' => 'Case',
            'case_number' => 'CASE-UNSUPPORTED-001',
            'partition_id' => $this->partition->record_id,
            'created_by' => $this->owner->record_id,
            'is_public' => false,
        ]);

        $ai = \Mockery::mock(AIServiceInterface::class);
        foreach (['summarizeFile', 'generateMindMap'] as $method) {
            $ai->shouldReceive($method)->andThrow(new UnsupportedFileException('content is text, claimed image/png', self::USER_MESSAGE));
        }
        $this->app->instance(AIServiceInterface::class, $ai);
    }

    /** text content named .png: passes the controller's MIME allowlist (text/plain), refused by the AI service */
    private function disguisedFile(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('photo.png', "just some notes\n");
    }

    public function test_summarize_file_answers_an_unsupported_file_with_422(): void
    {
        $response = $this->authenticateAs($this->owner, $this->partition->record_id)
            ->post("/api/investigations/{$this->investigation->record_id}/ai/summarize-file", ['file' => $this->disguisedFile()], ['Accept' => 'application/json']);

        $response->assertStatus(422);
        $this->assertStringContainsString(self::USER_MESSAGE, $response->getContent());
    }

    public function test_generate_mind_map_answers_an_unsupported_file_with_422(): void
    {
        $response = $this->authenticateAs($this->owner, $this->partition->record_id)
            ->post("/api/investigations/{$this->investigation->record_id}/ai/generate", ['file' => $this->disguisedFile()], ['Accept' => 'application/json']);

        $response->assertStatus(422);
        $this->assertStringContainsString(self::USER_MESSAGE, $response->getContent());
    }
}
