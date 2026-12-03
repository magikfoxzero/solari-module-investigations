<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use NewSolari\Investigations\Services\LayoutService;
use Tests\TestCase;

/**
 * POST /{id}/layout refuses the force-directed layout past its node cap (INVS-09; INVEST's "Not
 * proved", fixed by FIXUP-6, 2026-12-02): 422 with our own message, nothing computed or moved. The
 * layout is quadratic per pass and had no cap: a canvas of 1000 nodes took minutes of a worker, and
 * any user who may update an investigation could ask for it again and again. The cap
 * (LayoutService::MAX_NODES) was picked from measured times; at the cap the layout still runs, and
 * the other layouts (no cap) take the same canvas.
 */
class InvestigationLayoutNodeCapTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ratelimits.global.max_attempts' => 1000000, 'ratelimits.global.max_attempts_limit' => 1000000]);
        $this->partition = IdentityPartition::create(['record_id' => 'inv-cap-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-cap-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invcapowner',
            'email' => 'invcapowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-cap-investigation', 'title' => 'Case', 'case_number' => 'CASE-CAP-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
            'default_layout' => Investigation::LAYOUT_FREEFORM,
        ]);
    }

    /** $count nodes on the canvas, at distinct positions */
    private function nodes(int $count): void
    {
        for ($i = InvestigationNode::where('investigation_id', $this->investigation->record_id)->count(); $i < $count; $i++) {
            InvestigationNode::create([
                'investigation_id' => $this->investigation->record_id, 'entity_type' => 'event', 'entity_id' => (string) Str::uuid(),
                'x' => ($i % 40) * 10, 'y' => intdiv($i, 40) * 10, 'partition_id' => $this->partition->record_id,
            ]);
        }
    }

    /** @return array<string, array{0: float, 1: float}> */
    private function stored(): array
    {
        return InvestigationNode::where('investigation_id', $this->investigation->record_id)->get()
            ->mapWithKeys(fn (InvestigationNode $n): array => [$n->record_id => [(float) $n->x, (float) $n->y]])->all();
    }

    private function layout(string $type): \Illuminate\Testing\TestResponse
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id)
            ->postJson("/api/investigations/{$this->investigation->record_id}/layout", ['layout_type' => $type]);
    }

    public function test_force_directed_past_its_cap_is_refused_with_nothing_moved(): void
    {
        $cap = (new LayoutService())->maxNodes(Investigation::LAYOUT_FORCE);
        $this->assertIsInt($cap, 'force-directed has a node cap');
        $this->assertGreaterThanOrEqual(50, $cap, 'a cap that still serves real canvases');
        $this->nodes($cap + 1);
        $before = $this->stored();

        $response = $this->layout(Investigation::LAYOUT_FORCE);

        $response->assertStatus(422)->assertJsonPath('value', false)
            ->assertJsonPath('result', "The force-directed layout can arrange at most {$cap} nodes, and this canvas has ".($cap + 1).'. Choose another layout.');
        $this->assertSame($before, $this->stored(), 'nothing moved');
        $this->assertSame(Investigation::LAYOUT_FREEFORM, $this->investigation->fresh()?->default_layout, 'the default layout unchanged');
    }

    public function test_force_directed_at_its_cap_and_the_other_layouts_past_it_are_applied(): void
    {
        $cap = (new LayoutService())->maxNodes(Investigation::LAYOUT_FORCE);
        $this->assertIsInt($cap);

        // at the cap: computed and stored (non-vacuity for the refusal above)
        $this->nodes($cap);
        $this->layout(Investigation::LAYOUT_FORCE)->assertStatus(200)->assertJsonPath('result.layout.node_count', $cap);

        // past it, every layout without a cap is applied as before
        $this->nodes($cap + 1);
        foreach ((new LayoutService())->getValidLayoutTypes() as $type) {
            if ((new LayoutService())->maxNodes($type) !== null) {
                continue;
            }
            $this->layout($type)->assertStatus(200)->assertJsonPath('result.layout.node_count', $cap + 1);
        }
    }
}
