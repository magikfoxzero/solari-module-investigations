<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as LaravelEvent;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Events\DrawingAdded;
use NewSolari\Investigations\Events\DrawingUpdated;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationDrawing;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The drawings batch (PUT /{id}/drawings/batch) as a drawing session sends it:
 * - each drawing's fields are kept within their ranges: points as numbers, a colour "#rrggbb" else black,
 *   size 0.5..50 (2 when not sent), z-index 0..10000 as a whole number (0 when not sent), the known line
 *   styles and arrow types, thickness 0.5..20, text cut to 500 characters;
 * - an entry it cannot draw (no or unknown tool, no points, points that are not a list of x/y numbers,
 *   more than 10000 points) is skipped and the batch goes on;
 * - a point off the canvas refuses the whole batch (422 naming the drawing and point), wherever it is;
 * - a batch of 100 drawings and a drawing of 10000 points are taken;
 * - an entry with the record id of a drawing of this case updates it, any other is created, and each
 *   is announced (DrawingUpdated / DrawingAdded) with the counts in the answer.
 */
class InvestigationDrawingBatchAnswersTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-drawb-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-drawb-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invdrawbowner',
            'email' => 'invdrawbowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-drawb-investigation', 'title' => 'Case', 'case_number' => 'CASE-DRAWB-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    #[Test]
    public function test_each_drawings_fields_are_kept_within_their_ranges(): void
    {
        $response = $this->batch([
            ['tool' => 'line', 'points' => [['x' => '12.5', 'y' => '7']], 'color' => '#abcdef', 'size' => 50, 'z_index' => 10000,
                'line_style' => 'solid', 'thickness' => 20, 'arrow_type' => 'none', 'text' => 'label'],
            ['tool' => 'pencil', 'points' => [['x' => 1, 'y' => 1]], 'color' => 'x#123456', 'size' => 60, 'z_index' => 20000,
                'line_style' => 'wavy', 'thickness' => 30, 'arrow_type' => 'both', 'text' => str_repeat('é', 600)],
            ['tool' => 'pencil', 'points' => [['x' => 2, 'y' => 2]], 'color' => '#1234567', 'z_index' => -5,
                'line_style' => 'dashed', 'thickness' => 3, 'arrow_type' => 'one-way', 'text' => str_repeat('a', 500)],
            ['tool' => 'pencil', 'points' => [['x' => 3, 'y' => 3]], 'size' => 7, 'z_index' => 0],
            ['tool' => 'pencil', 'points' => [['x' => 4, 'y' => 4]], 'z_index' => '7.9', 'text' => ['not', 'text']],
        ]);

        $response->assertStatus(200);
        $this->assertSame(['message' => 'Drawings processed successfully', 'created' => 5, 'updated' => 0], $response->json('result'));
        $stored = [];
        foreach (DB::table('investigation_drawings')->where('investigation_id', $this->investigation->record_id)->get() as $row) {
            $points = json_decode((string) $row->points, true);
            $stored[(string) ($points[0]['x'] ?? 'no x')] = [
                'points' => $points, 'color' => $row->color, 'size' => (float) $row->size, 'z_index' => $row->z_index,
                'line_style' => $row->line_style, 'thickness' => $row->thickness === null ? null : (float) $row->thickness,
                'arrow_type' => $row->arrow_type, 'text' => $row->text,
            ];
        }
        ksort($stored);
        $this->assertSame(['1', '2', '3', '4', '12.5'], array_map('strval', array_keys($stored)));
        $this->assertSame([['x' => 12.5, 'y' => 7]], $stored['12.5']['points'], 'points sent as text are stored as numbers');
        $this->assertSame(['#abcdef', 50.0, 'solid', 20.0, 'none', 'label'], [
            $stored['12.5']['color'], $stored['12.5']['size'], $stored['12.5']['line_style'], $stored['12.5']['thickness'],
            $stored['12.5']['arrow_type'], $stored['12.5']['text'],
        ]);
        $this->assertSame(['#000000', 50.0, null, 20.0, null, str_repeat('é', 500)], [
            $stored['1']['color'], $stored['1']['size'], $stored['1']['line_style'], $stored['1']['thickness'],
            $stored['1']['arrow_type'], $stored['1']['text'],
        ]);
        $this->assertSame(['#000000', 2.0, 'dashed', 3.0, 'one-way', str_repeat('a', 500)], [
            $stored['2']['color'], $stored['2']['size'], $stored['2']['line_style'], $stored['2']['thickness'],
            $stored['2']['arrow_type'], $stored['2']['text'],
        ]);
        $this->assertSame([7.0, null, null, null, null], [
            $stored['3']['size'], $stored['3']['line_style'], $stored['3']['thickness'], $stored['3']['arrow_type'], $stored['3']['text'],
        ]);
        $this->assertSame(null, $stored['4']['text']);
        // z-index: 0..10000, a whole number (the column as stored, not as the model reads it)
        $this->assertEquals([10000, 10000, 0, 0, 7], [
            $stored['12.5']['z_index'], $stored['1']['z_index'], $stored['2']['z_index'], $stored['3']['z_index'], $stored['4']['z_index'],
        ]);
        $this->assertSame([10000, 10000, 0, 0, 7], array_map('intval', [
            $stored['12.5']['z_index'], $stored['1']['z_index'], $stored['2']['z_index'], $stored['3']['z_index'], $stored['4']['z_index'],
        ]));
        $this->assertFalse(is_float($stored['4']['z_index']), 'no fraction stored');
    }

    #[Test]
    public function test_a_drawing_without_z_index_or_size_gets_the_defaults(): void
    {
        $this->batch([['tool' => 'pencil', 'points' => [['x' => 1, 'y' => 1]]]])->assertStatus(200)->assertJsonPath('result.created', 1);

        $row = DB::table('investigation_drawings')->first();
        $this->assertNotNull($row);
        $this->assertEquals([0, 2.0, '#000000'], [$row->z_index, (float) $row->size, $row->color]);
    }

    #[Test]
    public function test_an_entry_that_cannot_be_drawn_is_skipped_and_the_batch_goes_on(): void
    {
        $response = $this->batch([
            'junk',
            ['points' => [['x' => 1, 'y' => 1]]],
            ['tool' => 'laser', 'points' => [['x' => 1, 'y' => 1]]],
            ['tool' => 'pencil'],
            ['tool' => 'pencil', 'points' => 'abc'],
            ['tool' => 'pencil', 'points' => []],
            ['tool' => 'pencil', 'points' => [['x' => 1]]],
            ['tool' => 'pencil', 'points' => [5]],
            ['tool' => 'pencil', 'points' => [['x' => 'abc', 'y' => 200000]]],
            ['tool' => 'pencil', 'points' => [['x' => 1, 'y' => 1], ['x' => 'n/a', 'y' => 1]]],
            ['tool' => 'pencil', 'points' => array_fill(0, 10001, ['x' => 1, 'y' => 1])],
            ['tool' => 'circle', 'points' => [['x' => 9, 'y' => 9]]],
        ]);

        $response->assertStatus(200);
        $this->assertSame(['message' => 'Drawings processed successfully', 'created' => 1, 'updated' => 0], $response->json('result'));
        $this->assertSame(['circle'], DB::table('investigation_drawings')->pluck('tool')->all());
    }

    #[Test]
    public function test_a_point_off_the_canvas_refuses_the_whole_batch_wherever_it_is(): void
    {
        foreach ([
            'after an entry the check skips' => [[['tool' => 'pencil'], ['tool' => 'pencil', 'points' => [['x' => 0, 'y' => 0], ['x' => 5, 'y' => 100001]]]], 'drawings.1.points.1'],
            'the last of 10000 points' => [[['tool' => 'pencil', 'points' => [...array_fill(0, 9999, ['x' => 1, 'y' => 1]), ['x' => -100001, 'y' => 1]]]], 'drawings.0.points.9999'],
        ] as $case => [$drawings, $field]) {
            $response = $this->batch($drawings);

            $this->assertSame(['value' => false, 'result' => 'Validation failed', 'code' => 422, 'errors' => [
                $field => ["The x and y of a drawing's point must be between -100000 and 100000."],
            ]], $response->json(), $case);
            $response->assertStatus(422);
        }
        $this->assertSame(0, InvestigationDrawing::count());
    }

    #[Test]
    public function test_a_batch_of_100_drawings_and_a_drawing_of_10000_points_are_taken(): void
    {
        $drawings = array_fill(0, 99, ['tool' => 'pencil', 'points' => [['x' => 1, 'y' => 1]]]);
        $drawings[] = ['tool' => 'line', 'points' => array_fill(0, 10000, ['x' => 2, 'y' => 2])];

        $this->batch($drawings)->assertStatus(200)->assertJsonPath('result.created', 100);
        $this->assertSame(1, InvestigationDrawing::where('tool', 'line')->count());
    }

    #[Test]
    public function test_a_drawing_of_this_case_is_updated_by_its_id_another_is_created_and_each_is_announced(): void
    {
        LaravelEvent::fake([DrawingAdded::class, DrawingUpdated::class]);
        $existing = InvestigationDrawing::create([
            'investigation_id' => $this->investigation->record_id, 'partition_id' => $this->partition->record_id,
            'tool' => 'pencil', 'points' => [['x' => 0, 'y' => 0]], 'color' => '#000000', 'size' => 2, 'z_index' => 0,
        ]);

        $response = $this->batch([
            ['record_id' => $existing->record_id, 'tool' => 'pencil', 'points' => [['x' => 1, 'y' => 2]], 'color' => '#00ff00', 'size' => 4, 'z_index' => 3],
            ['tool' => 'line', 'points' => [['x' => 3, 'y' => 4]]],
        ]);

        $response->assertStatus(200);
        $this->assertSame(['message' => 'Drawings processed successfully', 'created' => 1, 'updated' => 1], $response->json('result'));
        $existing->refresh();
        $this->assertEquals([[['x' => 1, 'y' => 2]], '#00ff00', 4, 3], [$existing->points, $existing->color, (float) $existing->size, $existing->z_index]);
        $created = InvestigationDrawing::where('tool', 'line')->firstOrFail();
        LaravelEvent::assertDispatchedTimes(DrawingUpdated::class, 1);
        LaravelEvent::assertDispatched(DrawingUpdated::class, fn (DrawingUpdated $e): bool => $e->drawing->record_id === $existing->record_id && $e->user->getRecordId() === $this->owner->record_id);
        LaravelEvent::assertDispatchedTimes(DrawingAdded::class, 1);
        LaravelEvent::assertDispatched(DrawingAdded::class, fn (DrawingAdded $e): bool => $e->drawing->record_id === $created->record_id && $e->user->getRecordId() === $this->owner->record_id);
    }

    /** @param list<mixed> $drawings */
    private function batch(array $drawings): TestResponse
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id)
            ->putJson("/api/investigations/{$this->investigation->record_id}/drawings/batch", ['drawings' => $drawings]);
    }
}
