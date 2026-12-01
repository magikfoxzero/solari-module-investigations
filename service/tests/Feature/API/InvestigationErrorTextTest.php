<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationDrawing;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Exception text never reaches a client in production (owner, 2026-12-01). Adding a drawing
 * answered "Failed to add drawing: <the exception's message>": production's message sanitiser
 * let anything after an allowed prefix ("Failed to") through unless it held one of its
 * "sensitive" words, so most exception text reached the client. The message is fixed now; the
 * exception is logged.
 */
class InvestigationErrorTextTest extends TestCase
{
    use RefreshDatabase;

    private const DETAIL = 'drawing store refused: quota for tenant 7 at node-3';

    #[Test]
    public function test_a_failure_adding_a_drawing_shows_a_fixed_message_not_the_exception_text(): void
    {
        config(['app.debug' => false]);
        $partition = IdentityPartition::create(['record_id' => 'inv-errtext-p1', 'name' => 'P1', 'description' => 't']);
        $owner = IdentityUser::create([
            'record_id' => 'inv-errtext-owner',
            'partition_id' => $partition->record_id,
            'username' => 'inverrtextowner',
            'email' => 'inverrtextowner@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(),
                'name' => "investigations.{$action}",
                'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}",
                'permission_type' => 'action',
                'entity_type' => 'investigations',
                'partition_id' => $partition->record_id,
                'created_by' => 'system',
                'updated_by' => 'system',
            ]));
        }
        $investigation = Investigation::create([
            'record_id' => 'inv-errtext-investigation',
            'title' => 'Case',
            'case_number' => 'CASE-ERRTEXT-001',
            'partition_id' => $partition->record_id,
            'created_by' => $owner->record_id,
            'is_public' => false,
        ]);
        InvestigationDrawing::creating(function (): void {
            throw new \RuntimeException(self::DETAIL);
        });

        $response = $this->authenticateAs($owner, $partition->record_id)
            ->postJson("/api/investigations/{$investigation->record_id}/drawings", [
                'tool' => InvestigationDrawing::VALID_TOOLS[0],
                'points' => [['x' => 1, 'y' => 2], ['x' => 3, 'y' => 4]],
            ]);

        $response->assertStatus(500)->assertJsonPath('result', 'Failed to add drawing');
        $this->assertStringNotContainsString('quota for tenant', (string) $response->getContent());
    }
}
