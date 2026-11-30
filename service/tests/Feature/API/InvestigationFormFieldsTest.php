<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\Models\Investigation;
use Tests\TestCase;

/**
 * What the SPA's investigation form sends must be what the API stores.
 *
 * tags: the form sends the tag list as JSON text ('["fraud","harbour"]', the string column's
 * shape) and null to clear it, but there was no `tags` rule, so validated() dropped it and no
 * tag was ever saved. status: the form offered "Active" ('active'), which the API refuses (422);
 * the stored statuses are open, in_progress, on_hold, closed, archived (the form now sends
 * those; 'active' stays refused).
 */
class InvestigationFormFieldsTest extends TestCase
{
    use RefreshDatabase;

    protected IdentityUser $user;

    protected IdentityPartition $partition;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'inv-form-p1', 'name' => 'P1', 'description' => 't']);
        $this->user = IdentityUser::create([
            'record_id' => 'inv-form-user',
            'partition_id' => $this->partition->record_id,
            'username' => 'invform',
            'email' => 'invform@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $this->user->setSystemUser(true);
    }

    private function api(): self
    {
        $this->flushHeaders();

        return $this->authenticateAs($this->user, $this->partition->record_id);
    }

    private function investigation(): Investigation
    {
        return Investigation::create([
            'record_id' => 'inv-form-'.uniqid(),
            'title' => 'Harbour fraud',
            'case_number' => 'CASE-FORM-'.uniqid(),
            'status' => 'open',
            'partition_id' => $this->partition->record_id,
            'created_by' => $this->user->record_id,
        ]);
    }

    public function test_tags_are_stored_on_create(): void
    {
        $response = $this->api()->postJson('/api/investigations', [
            'title' => 'Harbour fraud',
            'status' => 'open',
            'tags' => '["fraud","harbour"]',
        ]);

        $response->assertStatus(201);
        $this->assertSame('["fraud","harbour"]', Investigation::find($response->json('result.investigation.record_id'))->tags);
    }

    public function test_tags_are_changed_and_cleared_on_update(): void
    {
        $investigation = $this->investigation();

        $this->api()->putJson("/api/investigations/{$investigation->record_id}", [
            'title' => 'Harbour fraud',
            'tags' => '["urgent"]',
        ])->assertStatus(200)->assertJsonPath('result.investigation.tags', '["urgent"]');
        $this->assertSame('["urgent"]', $investigation->fresh()->tags);

        // the form sends null when the last tag is removed
        $this->api()->putJson("/api/investigations/{$investigation->record_id}", [
            'title' => 'Harbour fraud',
            'tags' => null,
        ])->assertStatus(200);
        $this->assertNull($investigation->fresh()->tags);
    }

    public function test_tags_longer_than_the_column_or_not_text_are_refused(): void
    {
        $investigation = $this->investigation();
        $tooLong = json_encode(array_map(fn (int $i) => 'tag-number-'.$i, range(1, 30))); // > 255 chars
        $this->assertGreaterThan(255, strlen((string) $tooLong));

        foreach ([$tooLong, ['fraud', 'harbour']] as $tags) {
            $response = $this->api()->putJson("/api/investigations/{$investigation->record_id}", ['tags' => $tags]);
            $response->assertStatus(422);
            $this->assertArrayHasKey('tags', $response->json('errors') ?? []);
        }
        $this->assertNull($investigation->fresh()->tags);
    }

    public function test_the_forms_statuses_are_stored_and_active_is_not_one(): void
    {
        $investigation = $this->investigation();

        // InvestigationFormModal's STATUS_OPTIONS
        foreach (['open', 'in_progress', 'on_hold', 'closed', 'archived'] as $status) {
            $this->api()->putJson("/api/investigations/{$investigation->record_id}", [
                'title' => 'Harbour fraud',
                'status' => $status,
            ])->assertStatus(200);
            $this->assertSame($status, $investigation->fresh()->status);
        }

        $response = $this->api()->putJson("/api/investigations/{$investigation->record_id}", ['status' => 'active']);
        $response->assertStatus(422);
        $this->assertArrayHasKey('status', $response->json('errors') ?? []);
        $this->assertSame('archived', $investigation->fresh()->status);
    }
}
