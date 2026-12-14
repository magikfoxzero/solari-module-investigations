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
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A null sent for a node's position, size, layer, pin or fold (the rules take null; the columns are
 * NOT NULL with a default) is "not sent", as the restore of a removed node already reads it: a new
 * node gets the column's default, a changed node keeps what it has. Both answered 500 ("Failed to
 * add node", "Failed to update node": the INSERT or UPDATE of a null; 2026-12-12, INVS-26).
 */
class InvestigationNodeNullFieldsTest extends TestCase
{
    use RefreshDatabase;

    private const NULLS = ['x' => null, 'y' => null, 'width' => null, 'height' => null, 'z_index' => null, 'is_pinned' => null, 'is_collapsed' => null];

    private IdentityUser $user;

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => 'inv-null-p1', 'name' => 'P1', 'description' => 't']);
        $this->user = IdentityUser::create([
            'record_id' => 'inv-null-user', 'partition_id' => 'inv-null-p1', 'username' => 'invnull',
            'email' => 'invnull@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'create', 'update'] as $action) {
            $this->user->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => $action,
                'description' => $action, 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => 'inv-null-p1', 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        Investigation::create([
            'record_id' => 'inv-null-case', 'title' => 'Case', 'case_number' => 'C-NULL', 'partition_id' => 'inv-null-p1',
            'created_by' => 'inv-null-user', 'is_public' => false,
        ]);
    }

    #[Test]
    public function test_a_new_node_sent_with_nulls_gets_the_defaults(): void
    {
        $event = $this->event('Harbour meeting');

        $response = $this->authenticateAs($this->user, 'inv-null-p1')->postJson('/api/investigations/inv-null-case/nodes', [
            'entity_type' => 'event', 'entity_id' => $event->record_id,
        ] + self::NULLS);

        $response->assertStatus(201);
        $node = InvestigationNode::where('entity_id', $event->record_id)->firstOrFail();
        $this->assertSame([0.0, 0.0, 0, false, false], [$node->x, $node->y, $node->z_index, $node->is_pinned, $node->is_collapsed]);
        $this->assertGreaterThan(0.0, $node->width);
        $this->assertGreaterThan(0.0, $node->height);
    }

    #[Test]
    public function test_a_node_changed_with_nulls_keeps_what_it_has(): void
    {
        $node = InvestigationNode::create([
            'investigation_id' => 'inv-null-case', 'entity_type' => 'event', 'entity_id' => $this->event('Ferry')->record_id,
            'x' => 10, 'y' => 20, 'width' => 300, 'height' => 120, 'z_index' => 4, 'is_pinned' => true, 'is_collapsed' => true,
            'partition_id' => 'inv-null-p1',
        ]);
        $kept = fn (): array => array_values($node->fresh()?->only(['x', 'y', 'width', 'height', 'z_index', 'is_pinned', 'is_collapsed']) ?? []);
        $before = $kept();

        $this->authenticateAs($this->user, 'inv-null-p1')
            ->putJson("/api/investigations/inv-null-case/nodes/{$node->record_id}", self::NULLS)->assertStatus(200);
        $this->assertSame($before, $kept());

        $this->authenticateAs($this->user, 'inv-null-p1')
            ->putJson("/api/investigations/inv-null-case/nodes/{$node->record_id}", ['x' => null, 'y' => 55])->assertStatus(200);
        $this->assertSame([10.0, 55.0], [$node->fresh()?->x, $node->fresh()?->y]);
    }

    private function event(string $title): Event
    {
        return Event::create([
            'title' => $title, 'description' => 'x', 'start_date' => '2026-01-01', 'end_date' => '2026-01-01',
            'partition_id' => 'inv-null-p1', 'created_by' => 'inv-null-user', 'is_public' => true,
        ]);
    }
}
