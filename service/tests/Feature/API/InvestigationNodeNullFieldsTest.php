<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
 * add node", "Failed to update node": the INSERT or UPDATE of a null; 2026-12-12, INVS-26). So is one
 * sent for how a connection is drawn, its sentiment or its weight (LEAK-MAP, 2026-12-25).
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

    #[Test]
    public function test_a_null_for_a_connections_drawing_sentiment_or_weight_is_not_sent(): void
    {
        foreach (['Pier', 'Ferry'] as $i => $title) {
            InvestigationNode::create([
                'record_id' => "inv-null-n{$i}", 'investigation_id' => 'inv-null-case', 'entity_type' => 'event', 'entity_id' => $this->event($title)->record_id, 'x' => 0, 'y' => 0,
                'partition_id' => 'inv-null-p1',
            ]);
        }
        $nulls = array_fill_keys(['from_side', 'to_side', 'style', 'path_type', 'color', 'thickness', 'arrow_type', 'sentiment', 'weight'], null);
        $kept = static fn (): array => array_map(static fn (mixed $v): string => (string) $v, (array) DB::table('investigation_connections')->first(array_keys($nulls)));
        $url = '/api/investigations/inv-null-case/connections';

        // one at a time and all at once: a new connection gets the columns' defaults
        $defaults = ['from_side' => 'right', 'to_side' => 'left', 'style' => 'solid', 'path_type' => 'curved', 'color' => '#6b7280', 'arrow_type' => 'forward', 'sentiment' => 'neutral', 'weight' => '5'];
        foreach ([...array_map(static fn (string $field): array => [$field => null], array_keys($nulls)), $nulls] as $sent) {
            DB::table('investigation_connections')->delete();
            $this->authenticateAs($this->user, 'inv-null-p1')->postJson($url, ['from_node_id' => 'inv-null-n0', 'to_node_id' => 'inv-null-n1'] + $sent)->assertStatus(201);
            $this->assertSame($defaults, array_diff_key($kept(), ['thickness' => 1]));
            $this->assertEqualsWithDelta(2.0, (float) $kept()['thickness'], 0.001);
        }

        // and a changed one keeps what it has
        DB::table('investigation_connections')->update($own = ['from_side' => 'top', 'to_side' => 'bottom', 'style' => 'dotted', 'path_type' => 'straight', 'color' => '#123456',
            'thickness' => 4.5, 'arrow_type' => 'both', 'sentiment' => 'negative', 'weight' => 9, 'record_id' => 'inv-null-c']);
        $this->assertCount(count($nulls) + 1, $own);
        $before = $kept();
        foreach ([...array_map(static fn (string $field): array => [$field => null], array_keys($nulls)), $nulls] as $sent) {
            $this->authenticateAs($this->user, 'inv-null-p1')->putJson("{$url}/inv-null-c", $sent + ['notes' => 'At night'])->assertStatus(200);
            $this->assertSame($before, $kept());
        }
        $this->assertSame('At night', DB::table('investigation_connections')->value('notes'));
        // a text that may be empty is emptied
        $this->authenticateAs($this->user, 'inv-null-p1')->putJson("{$url}/inv-null-c", ['notes' => null])->assertStatus(200);
        $this->assertNull(DB::table('investigation_connections')->value('notes'));
    }

    #[Test]
    public function test_a_null_for_a_drawings_points_color_size_or_layer_is_not_sent(): void
    {
        $fields = ['color', 'size', 'z_index'];
        $url = '/api/investigations/inv-null-case/drawings';
        $line = ['tool' => 'line', 'points' => [['x' => 0, 'y' => 0], ['x' => 2, 'y' => 2]]];
        $kept = static function (): array {
            $row = (array) DB::table('investigation_drawings')->first(['points', 'color', 'size', 'z_index']);

            return [json_decode((string) $row['points'], true), $row['color'], (float) $row['size'], (int) $row['z_index']];
        };
        foreach ([...array_map(static fn (string $field): array => [$field => null], $fields), array_fill_keys($fields, null)] as $sent) {
            DB::table('investigation_drawings')->delete();
            $this->authenticateAs($this->user, 'inv-null-p1')->postJson($url, $line + $sent)->assertStatus(201);
            $this->assertEquals([$line['points'], '#000000', 2.0, 0], $kept());
        }

        DB::table('investigation_drawings')->update(['record_id' => 'inv-null-d', 'color' => '#123456', 'size' => 7.5, 'z_index' => 3, 'text' => 'Pier']);
        $before = $kept();
        $fields[] = 'points';
        foreach ([...array_map(static fn (string $field): array => [$field => null], $fields), array_fill_keys($fields, null)] as $sent) {
            $this->authenticateAs($this->user, 'inv-null-p1')->putJson("{$url}/inv-null-d", $sent + ['line_style' => 'dotted'])->assertStatus(200);
            $this->assertSame($before, $kept());
        }
        $this->assertSame('dotted', DB::table('investigation_drawings')->value('line_style'));
        // a text that may be empty is emptied
        $this->authenticateAs($this->user, 'inv-null-p1')->putJson("{$url}/inv-null-d", ['text' => null])->assertStatus(200);
        $this->assertNull(DB::table('investigation_drawings')->value('text'));
    }

    /** A node's own style may be cleared (a connection's is a column with a default). */
    #[Test]
    public function test_a_nodes_style_may_be_cleared(): void
    {
        $node = InvestigationNode::create([
            'investigation_id' => 'inv-null-case', 'entity_type' => 'event', 'entity_id' => $this->event('Ferry')->record_id, 'x' => 0, 'y' => 0,
            'style' => ['color' => 'red'], 'partition_id' => 'inv-null-p1',
        ]);
        $this->authenticateAs($this->user, 'inv-null-p1')->putJson("/api/investigations/inv-null-case/nodes/{$node->record_id}", ['style' => null])->assertStatus(200);
        $this->assertNull(DB::table('investigation_nodes')->value('style'));
    }

    private function event(string $title): Event
    {
        return Event::create([
            'title' => $title, 'description' => 'x', 'start_date' => '2026-01-01', 'end_date' => '2026-01-01',
            'partition_id' => 'inv-null-p1', 'created_by' => 'inv-null-user', 'is_public' => true,
        ]);
    }
}
