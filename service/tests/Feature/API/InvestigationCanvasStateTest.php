<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PUT /{id}/canvas saves every pan the SPA can reach (owner's answer, 2026-12-06; INVEST-2;
 * verification/coverage/investigations.md INVS-15).
 *
 * The SPA draws canvas point c at screen point pan + c * zoom. A view that shows anything of the
 * canvas has some content point c - a node's position within +-100000 plus its size, at most 800 -
 * at a screen point s of a view up to 10000 px: pan = s - c * zoom, with zoom in 0.1..4. So
 * |pan| <= 4 * (100000 + 800) + 10000 = 413,200 (InvestigationsPlugin::PAN_LIMIT; the SPA clamps
 * its pan to the same CANVAS_PAN_LIMIT). The pan took +-100000: the view of a node near the canvas's
 * edge at zoom 4 (pan about -400,000) was a 422.
 */
class InvestigationCanvasStateTest extends TestCase
{
    use RefreshDatabase;

    private const PAN = 413200.0;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ratelimits.global.max_attempts' => 1000000, 'ratelimits.global.max_attempts_limit' => 1000000]);
        $this->partition = IdentityPartition::create(['record_id' => 'inv-pan-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-pan-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invpanowner',
            'email' => 'invpanowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update', 'create'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-pan-investigation', 'title' => 'Case', 'case_number' => 'CASE-PAN-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    /** @param  array<string, mixed>  $state */
    private function save(array $state): \Illuminate\Testing\TestResponse
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id)
            ->putJson("/api/investigations/{$this->investigation->record_id}/canvas", $state);
    }

    /** @return array<string, mixed> */
    private function stored(): array
    {
        return $this->investigation->fresh()?->canvas_state ?? [];
    }

    /**
     * Every corner of every view of the canvas's content: content at either end (-100000, the left
     * or top edge; 100800, the right or bottom edge of a node of 800 at 100000) at either side of a
     * view of 10000 px, at the smallest, a middle and the largest zoom. Each is saved as sent.
     */
    public function test_every_pan_that_shows_the_canvas_is_saved(): void
    {
        $saved = 0;
        foreach ([0.1, 1.0, 4.0] as $zoom) {
            foreach ([-100000.0, 100800.0] as $content) {
                foreach ([0.0, 10000.0] as $screen) {
                    $pan = $screen - $content * $zoom;
                    $this->save(['zoom' => $zoom, 'panX' => $pan, 'panY' => -$pan])
                        ->assertStatus(200)->assertJsonPath('value', true);
                    $state = $this->stored();
                    $this->assertEquals([$zoom, $pan, -$pan], [(float) $state['zoom'], (float) $state['panX'], (float) $state['panY']],
                        "zoom {$zoom}, content {$content} at screen {$screen}");
                    $saved++;
                }
            }
        }
        $this->assertSame(12, $saved);
        // the farthest of them: a node at the right edge at zoom 4 (403,200) and the left edge at
        // the far side of a 10000 px view (410,000) - both past the old +-100000
        $this->assertSame(-403200.0, 0.0 - 100800.0 * 4.0);
        $this->assertSame(410000.0, 10000.0 + 100000.0 * 4.0);
    }

    public function test_the_pan_ends_at_its_limit_and_the_zoom_at_its_range(): void
    {
        $this->save(['zoom' => 1, 'panX' => 0, 'panY' => 0])->assertStatus(200);
        $before = $this->stored();

        foreach ([[self::PAN + 0.01, 0], [0, -self::PAN - 0.01], ['1e400', 0], [0, '-1e400'], [1e9, 0]] as [$x, $y]) {
            $this->save(['panX' => $x, 'panY' => $y])->assertStatus(422)->assertJsonPath('value', false);
            $this->assertSame($before, $this->stored(), 'nothing saved: '.json_encode([$x, $y]));
        }
        foreach ([0.09, 4.01, 0] as $zoom) {
            $this->save(['zoom' => $zoom])->assertStatus(422);
        }
        $this->assertSame($before, $this->stored());

        $this->save(['zoom' => 0.1, 'panX' => self::PAN, 'panY' => -self::PAN])->assertStatus(200);
        $this->assertEquals([0.1, self::PAN, -self::PAN], [(float) $this->stored()['zoom'], (float) $this->stored()['panX'], (float) $this->stored()['panY']]);
        $this->save(['zoom' => 4, 'panX' => -self::PAN, 'panY' => self::PAN])->assertStatus(200);
        $this->assertEquals([4.0, -self::PAN, self::PAN], [(float) $this->stored()['zoom'], (float) $this->stored()['panX'], (float) $this->stored()['panY']]);
    }

    /**
     * The canvas state an investigation is created or updated with keeps to the same rules (round
     * 3): POST /api/investigations and PUT /api/investigations/{id} took any array
     * ('nullable|array'), so the canvas route's rules could be gone round. Off the rules: a 422
     * naming canvas_state.<key>, nothing stored. Keys the rules do not know are dropped, as
     * PUT /{id}/canvas drops them.
     *
     * @return list<array{string, mixed, string}>
     */
    private static function offRules(): array
    {
        return [
            ['panX', self::PAN + 0.01, 'canvas_state.panX'],
            ['panY', '-1e400', 'canvas_state.panY'],
            ['zoom', 4.01, 'canvas_state.zoom'],
            ['zoom', 0.09, 'canvas_state.zoom'],
            ['layoutType', 'spiral', 'canvas_state.layoutType'],
        ];
    }

    public function test_an_investigation_is_created_only_with_a_canvas_state_inside_the_rules(): void
    {
        $as = $this->authenticateAs($this->owner, $this->partition->record_id);
        $count = Investigation::count();
        foreach (self::offRules() as [$key, $value, $error]) {
            $as->postJson('/api/investigations', ['title' => "Off {$key}", 'canvas_state' => ['zoom' => 1, $key => $value]])
                ->assertStatus(422)->assertJsonPath('value', false)->assertJsonValidationErrors([$error]);
            $this->assertSame($count, Investigation::count(), "nothing created: {$key} ".json_encode($value));
        }

        $created = $as->postJson('/api/investigations', ['title' => 'Edges', 'canvas_state' => [
            'zoom' => 4, 'panX' => -self::PAN, 'panY' => self::PAN, 'layoutType' => 'grid', 'viewport' => ['x' => 1], 'extra' => 'x',
        ]]);
        $created->assertStatus(201);
        $id = $created->json('result.investigation.record_id');
        $this->assertIsString($id);
        $this->assertEquals(['zoom' => 4, 'panX' => -self::PAN, 'panY' => self::PAN, 'layoutType' => 'grid'],
            Investigation::find($id)?->canvas_state, 'the state as sent, the keys the rules do not know dropped');
    }

    public function test_an_investigation_is_updated_only_with_a_canvas_state_inside_the_rules(): void
    {
        $as = $this->authenticateAs($this->owner, $this->partition->record_id);
        $url = "/api/investigations/{$this->investigation->record_id}";
        $this->save(['zoom' => 2, 'panX' => 10, 'panY' => 20])->assertStatus(200);
        $before = $this->stored();

        foreach (self::offRules() as [$key, $value, $error]) {
            $as->putJson($url, ['title' => 'Renamed', 'canvas_state' => ['zoom' => 1, $key => $value]])
                ->assertStatus(422)->assertJsonPath('value', false)->assertJsonValidationErrors([$error]);
            $this->assertSame($before, $this->stored(), "nothing stored: {$key} ".json_encode($value));
            $this->assertSame('Case', $this->investigation->fresh()?->title, 'nor the rest of the update');
        }

        $as->putJson($url, ['canvas_state' => ['zoom' => 0.1, 'panX' => self::PAN, 'panY' => -self::PAN, 'extra' => 'x']])->assertStatus(200);
        $this->assertEquals(['zoom' => 0.1, 'panX' => self::PAN, 'panY' => -self::PAN], $this->stored(), 'the keys the rules do not know dropped');
        // an update without a canvas state leaves it as it is
        $as->putJson($url, ['title' => 'Renamed'])->assertStatus(200);
        $this->assertEquals(['zoom' => 0.1, 'panX' => self::PAN, 'panY' => -self::PAN], $this->stored());
    }

    /**
     * A canvas state of keys the rules do not know only is stored empty, not refused and not an
     * error: the validated fields then hold no canvas_state at all
     * (InvestigationsController::withCanvasState(); MUT8-INV, 2026-12-08).
     */
    #[Test]
    public function test_a_canvas_state_of_unknown_keys_only_is_stored_empty(): void
    {
        $created = $this->authenticateAs($this->owner, $this->partition->record_id)
            ->postJson('/api/investigations', ['title' => 'Unknown keys', 'canvas_state' => ['extra' => 'x', 'viewport' => ['x' => 1]]]);
        $created->assertStatus(201);
        $id = $created->json('result.investigation.record_id');
        $this->assertIsString($id);
        $this->assertSame([], Investigation::find($id)?->canvas_state);
    }
}
