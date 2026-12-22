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
 * A stored number that is not finite (OQ-06; StoredNumber): a drawing's point at "1e999" (a JSON
 * column holds what a raw insert puts there; the API keeps every point on the canvas) is our stored
 * data malformed. GET /{id}/graph reads every drawing's bounds through it and answers the platform's
 * logged server error (MalformedDataException, DataOrigin::Internal: 500, no detail), where the
 * point once read as INF and went on into the answer. A drawing at finite coordinates is answered.
 */
class InvestigationStoredNonFiniteNumberTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-nonfinite-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-nonfinite-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invnonfiniteowner',
            'email' => 'invnonfiniteowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-nonfinite-case', 'title' => 'Case', 'case_number' => 'CASE-NONFINITE-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    #[Test]
    public function the_graph_of_a_case_with_a_drawing_at_finite_points_is_answered(): void
    {
        $this->drawing(['x' => '12.5', 'y' => 3]);

        $response = $this->graph();

        $response->assertOk();
        $this->assertSame(12.5, $response->json('result.drawings.0.bounds.left'));
    }

    #[Test]
    public function the_graph_of_a_case_with_a_drawing_at_a_non_finite_point_is_the_logged_server_error(): void
    {
        $this->drawing(['x' => '1e999', 'y' => 3]);

        $response = $this->graph();

        $response->assertStatus(500);
        $this->assertFalse($response->json('value'));
        $this->assertSame(500, $response->json('code'));
        $this->assertNull($response->json('result.drawings'));
    }

    /** @param array{x: mixed, y: mixed} $point */
    private function drawing(array $point): InvestigationDrawing
    {
        return InvestigationDrawing::create([
            'investigation_id' => $this->investigation->record_id, 'partition_id' => $this->partition->record_id,
            'tool' => 'pencil', 'points' => [$point], 'color' => '#000000', 'size' => 2, 'z_index' => 0,
        ]);
    }

    private function graph(): \Illuminate\Testing\TestResponse
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id)
            ->getJson("/api/investigations/{$this->investigation->record_id}/graph");
    }
}
