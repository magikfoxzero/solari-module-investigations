<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use NewSolari\AIService\Contracts\AIServiceInterface;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What the AI tools answer about their input: a request missing a required field is a 422 that names
 * the field (errors); a file of a type the tools do not take is a 422 "Unsupported file type" and
 * never reaches the AI; a JPEG photo is taken, and the AI's answer is returned as it is. The AI is a
 * Mockery double: no provider is called.
 */
class InvestigationAIInputAnswersTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-aiin-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-aiin-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invaiinowner',
            'email' => 'invaiinowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->mayCreateRecords($this->owner);
        $this->investigation = Investigation::create([
            'record_id' => 'inv-aiin-investigation', 'title' => 'Case', 'case_number' => 'CASE-AIIN-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    #[Test]
    public function test_a_request_missing_a_required_field_is_a_422_naming_the_field(): void
    {
        $this->app->instance(AIServiceInterface::class, \Mockery::mock(AIServiceInterface::class)); // nothing may be asked

        foreach ([
            'summarize-node' => ['node_id', fn () => $this->as()->postJson($this->url('summarize-node'), [])],
            'summarize-file' => ['file', fn () => $this->as()->post($this->url('summarize-file'), [], ['Accept' => 'application/json'])],
            'generate' => ['file', fn () => $this->as()->post($this->url('generate'), [], ['Accept' => 'application/json'])],
            'apply-mindmap' => ['nodes', fn () => $this->as()->postJson($this->url('apply-mindmap'), [])],
        ] as $tool => [$field, $send]) {
            $response = $send();

            $response->assertStatus(422);
            $this->assertSame(['value', 'result', 'code', 'errors'], array_keys((array) $response->json()), $tool);
            $this->assertSame([false, 'Validation failed', 422], [$response->json('value'), $response->json('result'), $response->json('code')], $tool);
            $this->assertSame([$field], array_keys((array) $response->json('errors')), $tool);
            $this->assertNotEmpty($response->json("errors.{$field}"), $tool);
        }
    }

    #[Test]
    public function test_a_file_of_a_type_the_tools_do_not_take_is_refused_before_the_ai(): void
    {
        $ai = \Mockery::mock(AIServiceInterface::class);
        $ai->shouldNotReceive('summarizeFile');
        $ai->shouldNotReceive('generateMindMap');
        $this->app->instance(AIServiceInterface::class, $ai);

        foreach (['summarize-file', 'generate'] as $tool) {
            $archive = UploadedFile::fake()->createWithContent('evidence.zip', "PK\x03\x04 not a document");
            $response = $this->as()->post($this->url($tool), ['file' => $archive], ['Accept' => 'application/json']);

            $this->assertSame(['value' => false, 'result' => 'Unsupported file type', 'code' => 422], $response->json(), $tool);
            $response->assertStatus(422);
        }
    }

    #[Test]
    public function test_a_jpeg_photo_is_summarized_and_the_ais_answer_returned(): void
    {
        $answer = ['summary' => 'A harbour at dusk', 'keyPoints' => ['two boats', 'one crane']];
        $ai = \Mockery::mock(AIServiceInterface::class);
        $ai->shouldReceive('summarizeFile')->once()->withArgs(static fn (UploadedFile $file): bool => $file->getClientOriginalName() === 'harbour.jpg')->andReturn($answer);
        $this->app->instance(AIServiceInterface::class, $ai);

        $response = $this->as()->post($this->url('summarize-file'), ['file' => $this->jpeg()], ['Accept' => 'application/json']);

        $response->assertStatus(200);
        $this->assertSame(['value' => true, 'result' => $answer, 'code' => 200], $response->json());
    }

    #[Test]
    public function test_a_jpeg_photo_is_turned_into_a_mind_map_and_the_ais_answer_returned(): void
    {
        $answer = ['nodes' => [['id' => 'n1', 'content' => 'Harbour', 'type' => 'place']], 'connections' => []];
        $ai = \Mockery::mock(AIServiceInterface::class);
        $ai->shouldReceive('generateMindMap')->once()->withArgs(static fn (UploadedFile $file, string $level): bool => $file->getClientOriginalName() === 'harbour.jpg' && $level === 'standard')->andReturn($answer);
        $this->app->instance(AIServiceInterface::class, $ai);

        $response = $this->as()->post($this->url('generate'), ['file' => $this->jpeg()], ['Accept' => 'application/json']);

        $response->assertStatus(200);
        $this->assertSame(['value' => true, 'result' => $answer, 'code' => 200], $response->json());
    }

    private function jpeg(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('harbour.jpg', "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9");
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
