<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use NewSolari\Investigations\Services\LayoutService;
use Tests\TestCase;

/**
 * The numbers a layout and a node's position are made of stay in their ranges (INVS-03; INVEST,
 * 2026-12-02):
 *
 *  - POST /{id}/layout took any number for each option ('nullable|numeric'): "1e400" is numeric and
 *    became INF, so the positions could not be encoded (a 500), and a large one gave positions past
 *    investigation_nodes.x / y (decimal(10,2): a database error on MySQL, a 500; stored on SQLite).
 *    Each option now has its range (LayoutService::optionRules()); in range, every layout places
 *    every node and stores what it answers. Since W4-20 (INVEST-2, 2026-12-06) the options are
 *    padding and spacing; the ones nothing read are ignored like any unknown field.
 *  - POST /{id}/nodes (and its restore of a removed node) took any number for x and y, while
 *    updateNode(), updateNodePositions() and bulk take -100000..100000: the same range now.
 */
class InvestigationLayoutInputDomainTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    /** @var list<InvestigationNode> */
    private array $nodes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-domain-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-domain-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invdomainowner',
            'email' => 'invdomainowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-domain-investigation', 'title' => 'Case', 'case_number' => 'CASE-DOMAIN-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        foreach ([10, 20, 30] as $x) {
            $this->nodes[] = InvestigationNode::create([
                'investigation_id' => $this->investigation->record_id, 'entity_type' => 'event', 'entity_id' => $this->event("Event {$x}")->record_id,
                'x' => $x, 'y' => 0, 'partition_id' => $this->partition->record_id,
            ]);
        }
        InvestigationNode::query()->update(['width' => 200, 'height' => 100]);
    }

    private function event(string $title): Event
    {
        return Event::create([
            'title' => $title, 'description' => $title, 'start_date' => '2026-03-14', 'end_date' => '2026-03-14',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    private function as()
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }

    /** @return array<string, array{0: float, 1: float}> */
    private function stored(): array
    {
        return InvestigationNode::where('investigation_id', $this->investigation->record_id)->get()
            ->mapWithKeys(fn (InvestigationNode $n): array => [$n->record_id => [(float) $n->x, (float) $n->y]])->all();
    }

    public function test_layout_options_out_of_their_range_are_refused(): void
    {
        $before = $this->stored();
        $url = "/api/investigations/{$this->investigation->record_id}/layout";
        $cases = [];
        foreach (['padding', 'spacing'] as $option) {
            foreach (['1e400', '-1e400', '1e7', '-1e7', 'abc'] as $value) {
                $cases[] = [$option, $value];
            }
        }
        $cases = [...$cases, ['padding', -1], ['padding', 10001], ['spacing', -1], ['spacing', 2001]];
        foreach ($cases as [$option, $value]) {
            foreach (['grid', 'timeline', 'hierarchical'] as $type) {
                $this->as()->postJson($url, ['layout_type' => $type, $option => $value])
                    ->assertStatus(422)->assertJsonPath('value', false);
            }
        }
        $this->assertSame($before, $this->stored(), 'nothing moved');
    }

    /**
     * The options nothing read are gone (owner's answer W4-20; INVEST-2, 2026-12-06): min_gap,
     * canvas_width and canvas_height were taken (and range-checked) but no layout read them, and
     * node_width / node_height went once every layout spaces nodes by their stored sizes. Sent
     * now, they are ignored like any field the module's routes do not know - whatever their value
     * ("1e400" was a 422) - and the layout is the one without them.
     */
    public function test_options_nothing_reads_are_ignored(): void
    {
        $url = "/api/investigations/{$this->investigation->record_id}/layout";
        foreach ((new LayoutService())->getValidLayoutTypes() as $type) {
            $plain = $this->as()->postJson($url, ['layout_type' => $type, 'spacing' => 40]);
            $plain->assertStatus(200);
            $stored = $this->stored();
            foreach (['1e400', '-1e400', 5, 'abc', [1, 2]] as $value) {
                $response = $this->as()->postJson($url, [
                    'layout_type' => $type, 'spacing' => 40, 'node_width' => $value, 'node_height' => $value,
                    'min_gap' => $value, 'canvas_width' => $value, 'canvas_height' => $value,
                ]);
                $response->assertStatus(200);
                $this->assertSame($plain->json('result.layout.positions'), $response->json('result.layout.positions'), "{$type} with the unread options at ".json_encode($value));
                $this->assertSame($stored, $this->stored(), "{$type}: the same positions stored");
            }
        }
    }

    public function test_every_layout_places_every_node_and_stores_what_it_answers_with_options_at_their_ends(): void
    {
        $url = "/api/investigations/{$this->investigation->record_id}/layout";
        $ends = [
            ['padding' => 10000, 'spacing' => 2000],
            ['padding' => 0, 'spacing' => 0],
            [],
        ];
        // each node its stored size, the API's largest and smallest among them
        InvestigationNode::where('record_id', $this->nodes[0]->record_id)->update(['width' => 800, 'height' => 600]);
        InvestigationNode::where('record_id', $this->nodes[1]->record_id)->update(['width' => 50, 'height' => 30]);
        foreach ((new LayoutService())->getValidLayoutTypes() as $type) {
            foreach ($ends as $options) {
                $response = $this->as()->postJson($url, ['layout_type' => $type, ...$options]);
                $response->assertStatus(200);
                $positions = $response->json('result.layout.positions');
                $this->assertSame(count($this->nodes), $response->json('result.layout.node_count'), $type);
                $stored = $this->stored();
                $this->assertEqualsCanonicalizing(array_keys($stored), array_keys($positions), $type);
                foreach ($positions as $id => $position) {
                    $this->assertEqualsWithDelta($position['x'], $stored[$id][0], 0.006, "{$type} {$id}.x");
                    $this->assertEqualsWithDelta($position['y'], $stored[$id][1], 0.006, "{$type} {$id}.y");
                }
            }
        }
    }

    public function test_a_node_position_outside_the_canvas_range_is_refused_on_create_and_on_restore(): void
    {
        $url = "/api/investigations/{$this->investigation->record_id}/nodes";
        foreach ([['x' => 100001, 'y' => 0], ['x' => 0, 'y' => -100001], ['x' => '1e9', 'y' => 0], ['x' => 0, 'y' => '1e400']] as $position) {
            $this->as()->postJson($url, ['entity_type' => 'event', 'entity_id' => $this->event('New')->record_id, ...$position])
                ->assertStatus(422);
        }
        $edge = $this->as()->postJson($url, ['entity_type' => 'event', 'entity_id' => $this->event('Edge')->record_id, 'x' => 100000, 'y' => -100000]);
        $edge->assertStatus(201);
        $this->assertEquals([100000.0, -100000.0], [(float) $edge->json('result.node.x'), (float) $edge->json('result.node.y')]);

        // the restore of a removed node takes the same range
        $removed = $this->nodes[0];
        $this->as()->deleteJson("{$url}/{$removed->record_id}")->assertStatus(200);
        $this->as()->postJson($url, ['entity_type' => 'event', 'entity_id' => $removed->entity_id, 'x' => 250000, 'y' => 0])->assertStatus(422);
        $this->as()->postJson($url, ['entity_type' => 'event', 'entity_id' => $removed->entity_id, 'x' => 99999.5, 'y' => 0])->assertStatus(201);
    }
}
