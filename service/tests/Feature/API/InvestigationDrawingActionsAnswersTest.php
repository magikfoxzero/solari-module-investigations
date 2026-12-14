<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event as LaravelEvent;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Events\DrawingAdded;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationDrawing;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * One drawing at a time: adding (POST /{id}/drawings), changing (PUT /{id}/drawings/{drawingId}) and
 * deleting (DELETE /{id}/drawings/{drawingId}). A drawing needs a tool, and each of its points both
 * coordinates on the canvas: a request without them is refused (422) naming each field, nothing
 * stored. A change takes new points, at least one, under the same rules. An added drawing is
 * announced (DrawingAdded); each answer says what was done.
 */
class InvestigationDrawingActionsAnswersTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-draw-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-draw-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invdrawowner',
            'email' => 'invdrawowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-draw-case', 'title' => 'Case', 'case_number' => 'CASE-DRAW-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    #[Test]
    public function test_a_drawing_without_a_tool_or_a_coordinate_or_with_a_point_off_the_canvas_is_refused_by_field(): void
    {
        $this->assertRefused(['tool' => ['The tool field is required.']], $this->add(['points' => [['x' => 1, 'y' => 1]]]));
        $this->assertRefused([
            'points.0.x' => ['The points.0.x field is required.'],
            'points.1.x' => ['The points.1.x field must be between -100000 and 100000.'],
        ], $this->add(['tool' => 'line', 'points' => [['y' => 5], ['x' => 100001, 'y' => 0]]]));
        $this->assertRefused([
            'points.0.y' => ['The points.0.y field is required.'],
            'points.1.y' => ['The points.1.y field must be between -100000 and 100000.'],
        ], $this->add(['tool' => 'line', 'points' => [['x' => 5], ['x' => 0, 'y' => -100001]]]));

        $this->assertSame(0, InvestigationDrawing::withoutGlobalScope('notDeleted')->count());
    }

    #[Test]
    public function test_a_drawing_is_added_and_announced_once(): void
    {
        LaravelEvent::fake([DrawingAdded::class]);

        $response = $this->add(['tool' => 'line', 'points' => [['x' => 1, 'y' => 2], ['x' => 3, 'y' => 4]], 'color' => '#123456']);

        $response->assertStatus(201);
        $this->assertSame('Drawing added successfully', $response->json('result.message'));
        $drawing = InvestigationDrawing::firstOrFail();
        $this->assertSame([$drawing->record_id, 'line', '#123456'], [$response->json('result.drawing.record_id'), $drawing->tool, $drawing->color]);
        LaravelEvent::assertDispatchedTimes(DrawingAdded::class, 1);
        LaravelEvent::assertDispatched(DrawingAdded::class, fn (DrawingAdded $e): bool => $e->drawing->record_id === $drawing->record_id && $e->user->getRecordId() === $this->owner->record_id);
    }

    #[Test]
    public function test_a_change_takes_new_points_and_refuses_points_without_a_coordinate_or_off_the_canvas(): void
    {
        $drawing = $this->drawing();

        $response = $this->change($drawing, ['points' => [['x' => 5, 'y' => 6], ['x' => 7.5, 'y' => 8]]]);
        $response->assertOk();
        $this->assertSame('Drawing updated successfully', $response->json('result.message'));
        $this->assertEquals([['x' => 5, 'y' => 6], ['x' => 7.5, 'y' => 8]], $drawing->fresh()?->points);

        $this->assertRefused(['points' => ['The points field must have at least 1 items.']], $this->change($drawing, ['points' => []]));
        $this->assertRefused([
            'points.0.x' => ['The points.0.x field is required when points is present.'],
            'points.1.x' => ['The points.1.x field must be between -100000 and 100000.'],
        ], $this->change($drawing, ['points' => [['y' => 1], ['x' => 100001, 'y' => 1]]]));
        $this->assertRefused([
            'points.0.y' => ['The points.0.y field is required when points is present.'],
            'points.1.y' => ['The points.1.y field must be between -100000 and 100000.'],
        ], $this->change($drawing, ['points' => [['x' => 1], ['x' => 1, 'y' => 100001]]]));

        $this->assertEquals([['x' => 5, 'y' => 6], ['x' => 7.5, 'y' => 8]], $drawing->fresh()?->points);
    }

    #[Test]
    public function test_a_deleted_drawing_is_answered_with_what_was_done(): void
    {
        $drawing = $this->drawing();

        $response = $this->authenticateAs($this->owner, $this->partition->record_id)
            ->deleteJson("/api/investigations/{$this->investigation->record_id}/drawings/{$drawing->record_id}");

        $response->assertOk();
        $this->assertSame(['message' => 'Drawing deleted successfully'], $response->json('result'));
        $this->assertNull(InvestigationDrawing::find($drawing->record_id));
    }

    /** @param array<string, list<string>> $errors */
    private function assertRefused(array $errors, TestResponse $response): void
    {
        $this->assertSame(['value' => false, 'result' => 'Validation failed', 'code' => 422, 'errors' => $errors], $response->assertStatus(422)->json());
    }

    private function drawing(): InvestigationDrawing
    {
        return InvestigationDrawing::create([
            'investigation_id' => $this->investigation->record_id, 'partition_id' => $this->partition->record_id,
            'tool' => 'pencil', 'points' => [['x' => 1, 'y' => 1]], 'color' => '#000000', 'size' => 2, 'z_index' => 0,
        ]);
    }

    /** @param array<string, mixed> $body */
    private function add(array $body): TestResponse
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id)
            ->postJson("/api/investigations/{$this->investigation->record_id}/drawings", $body);
    }

    /** @param array<string, mixed> $body */
    private function change(InvestigationDrawing $drawing, array $body): TestResponse
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id)
            ->putJson("/api/investigations/{$this->investigation->record_id}/drawings/{$drawing->record_id}", $body);
    }
}
