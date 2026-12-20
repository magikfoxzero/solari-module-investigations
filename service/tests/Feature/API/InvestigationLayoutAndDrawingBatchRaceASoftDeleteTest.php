<?php

namespace Tests\Feature\API;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationDrawing;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The layout and the drawing batch, which read, then wrote with no lock (D8C-R, lane R-C; REVIEW8CR-A F1; the
 * owner's rule of 2026-12-13, DECISIONS-8C: "an update that loses a race with a soft delete answers 404 with the
 * module's usual not-found body, and stores nothing"; model verification/tla/updatedelete):
 *  - POST /api/investigations/{id}/layout found the case, moved its nodes, then saved the copy it read: a case
 *    deleted in between (deleteWithValidation(), which cascades to its nodes, connections and drawings) got the
 *    layout's default_layout and the answer was 200. Now the case is locked first (lockIfLive()) in the one
 *    transaction of the moves and that save: gone, its 404, nothing written. The moves are scoped (notDeleted):
 *    a node deleted meanwhile is not moved, before or after.
 *  - PUT /api/investigations/{id}/drawings/batch found each drawing in its transaction and saved that copy: one
 *    deleted in between was written into (and counted as updated); a case deleted in between got the batch's
 *    drawings created into it, 200. Now the case is locked first (gone: its 404, nothing stored) and each drawing
 *    is written under its own lock: one deleted since the find is not written into, and is taken as one the find
 *    did not find (a new drawing), as a drawing deleted before the batch is.
 *
 * The other request runs once, on its own instance, right after the action's read of the record (the model's
 * 'retrieved' event for that key), as in InvestigationCanvasWritesRaceASoftDeleteTest.
 */
class InvestigationLayoutAndDrawingBatchRaceASoftDeleteTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-lbr-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-lbr-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invlbrowner',
            'email' => 'invlbrowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        Investigation::create([
            'record_id' => 'inv-lbr-case', 'title' => 'Case', 'case_number' => 'CASE-LBR-001', 'status' => 'open', 'priority' => 'high',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
            'default_layout' => 'freeform',
        ]);
        $p = $this->partition->record_id;
        foreach (['a', 'b'] as $name) {
            InvestigationNode::create([
                'record_id' => "inv-lbr-node-{$name}", 'investigation_id' => 'inv-lbr-case', 'entity_type' => 'event',
                'entity_id' => "event-lbr-{$name}", 'x' => 1234, 'y' => 1234, 'partition_id' => $p,
            ]);
        }
        InvestigationConnection::create([
            'record_id' => 'inv-lbr-connection', 'investigation_id' => 'inv-lbr-case', 'from_node_id' => 'inv-lbr-node-a',
            'to_node_id' => 'inv-lbr-node-b', 'partition_id' => $p,
        ]);
        InvestigationDrawing::create([
            'record_id' => 'inv-lbr-drawing', 'investigation_id' => 'inv-lbr-case', 'tool' => InvestigationDrawing::TOOL_PENCIL,
            'points' => [['x' => 10, 'y' => 20]], 'color' => '#ff0000', 'size' => 2, 'partition_id' => $p,
        ]);
    }

    #[Test]
    public function test_a_layout_of_a_case_deleted_after_the_read_is_a_404_and_writes_nothing(): void
    {
        // after the route's whole read: the case, its nodes, then its connections
        $ran = $this->afterTheRead(InvestigationConnection::class, 'inv-lbr-connection',
            fn () => Investigation::query()->findOrFail('inv-lbr-case')->deleteWithValidation($this->owner->record_id));

        $response = $this->as()->postJson('/api/investigations/inv-lbr-case/layout', ['layout_type' => 'grid']);

        $this->assertTrue($ran(), 'the delete ran');
        $case = Investigation::withoutGlobalScopes()->findOrFail('inv-lbr-case');
        $this->assertSame(
            [['value' => false, 'result' => 'Investigation not found', 'code' => 404], ['freeform', true], [[1234.0, 1234.0, true], [1234.0, 1234.0, true]]],
            [$response->json(), [$case->default_layout, (bool) $case->deleted], [$this->node('a'), $this->node('b')]],
            'its 404; nothing written into the deleted case; its nodes, deleted with it, not moved'
        );
    }

    #[Test]
    public function test_a_layout_leaves_a_node_deleted_after_the_read_where_it_was_and_lays_out_the_rest(): void
    {
        // the moves are scoped (notDeleted): this held before the fix too, and holds under the case's lock
        $ran = $this->afterTheRead(InvestigationConnection::class, 'inv-lbr-connection', function (): void {
            $gone = InvestigationNode::query()->findOrFail('inv-lbr-node-b');
            $gone->deleted_by = $this->owner->record_id; // as the route's destroyNode action
            $gone->delete();
        });

        $response = $this->as()->postJson('/api/investigations/inv-lbr-case/layout', ['layout_type' => 'grid']);

        $this->assertTrue($ran(), 'the delete ran');
        $this->assertSame(200, $response->status(), (string) $response->getContent());
        $this->assertSame('grid', Investigation::query()->findOrFail('inv-lbr-case')->default_layout);
        $this->assertNotSame([1234.0, 1234.0, false], $this->node('a'), 'the live node moved');
        $this->assertSame([1234.0, 1234.0, true], $this->node('b'), 'the deleted node not moved');
    }

    #[Test]
    public function test_a_drawing_deleted_after_the_batch_found_it_is_not_written_into_and_is_drawn_anew(): void
    {
        $ran = $this->afterTheRead(InvestigationDrawing::class, 'inv-lbr-drawing', function (): void {
            $gone = InvestigationDrawing::query()->findOrFail('inv-lbr-drawing');
            $gone->deleted_by = $this->owner->record_id; // as the route's destroyDrawing action
            $gone->delete();
        });

        $response = $this->batch([['record_id' => 'inv-lbr-drawing', 'tool' => 'pencil', 'points' => [['x' => 1, 'y' => 1]], 'color' => '#00ff00']]);

        $this->assertTrue($ran(), 'the delete ran');
        $gone = InvestigationDrawing::withoutGlobalScopes()->findOrFail('inv-lbr-drawing');
        $this->assertSame(
            [['message' => 'Drawings processed successfully', 'created' => 1, 'updated' => 0], ['#ff0000', true], ['#00ff00']],
            [$response->json('result'), [$gone->color, (bool) $gone->deleted],
                InvestigationDrawing::query()->where('investigation_id', 'inv-lbr-case')->pluck('color')->all()],
            'nothing written into the deleted drawing; drawn anew, as a drawing deleted before the batch is'
        );
    }

    #[Test]
    public function test_a_batch_into_a_case_deleted_after_the_read_is_a_404_and_stores_nothing(): void
    {
        $ran = $this->afterTheRead(Investigation::class, 'inv-lbr-case',
            fn () => Investigation::query()->findOrFail('inv-lbr-case')->deleteWithValidation($this->owner->record_id));

        $response = $this->batch([
            ['record_id' => 'inv-lbr-drawing', 'tool' => 'pencil', 'points' => [['x' => 1, 'y' => 1]], 'color' => '#00ff00'],
            ['tool' => 'pencil', 'points' => [['x' => 2, 'y' => 2]]],
        ]);

        $this->assertTrue($ran(), 'the delete ran');
        $this->assertSame(
            [['value' => false, 'result' => 'Investigation not found', 'code' => 404], [['inv-lbr-drawing', '#ff0000', true]]],
            [$response->json(), InvestigationDrawing::withoutGlobalScopes()->orderBy('created_at')->get()
                ->map(fn (InvestigationDrawing $d): array => [$d->record_id, $d->color, (bool) $d->deleted])->all()],
            'its 404; nothing created into the deleted case, nothing written into its drawing'
        );
    }

    #[Test]
    public function test_a_drawing_deleted_before_the_batch_is_drawn_anew(): void
    {
        // the find returns none (the lock is not taken on nothing: `->first()->lockIfLive()` was a 500 here); passes on
        // the code before too, by design: the branch the race above now takes
        $gone = InvestigationDrawing::query()->findOrFail('inv-lbr-drawing');
        $gone->deleted_by = $this->owner->record_id;
        $gone->delete();

        $response = $this->batch([['record_id' => 'inv-lbr-drawing', 'tool' => 'pencil', 'points' => [['x' => 1, 'y' => 1]], 'color' => '#00ff00']]);

        $this->assertSame(
            [['message' => 'Drawings processed successfully', 'created' => 1, 'updated' => 0], ['#00ff00']],
            [$response->json('result'), InvestigationDrawing::query()->where('investigation_id', 'inv-lbr-case')->pluck('color')->all()],
            'drawn anew; the deleted drawing left as it was'
        );
    }

    #[Test]
    public function test_a_batch_writes_a_live_drawing_into_its_locked_row(): void
    {
        $response = $this->batch([['record_id' => 'inv-lbr-drawing', 'tool' => 'pencil', 'points' => [['x' => 1, 'y' => 1]], 'color' => '#00ff00']]);

        $this->assertSame(['message' => 'Drawings processed successfully', 'created' => 0, 'updated' => 1], $response->json('result'));
        $this->assertEquals([['inv-lbr-drawing', '#00ff00', [['x' => 1, 'y' => 1]]]], InvestigationDrawing::query()->get()
            ->map(fn (InvestigationDrawing $d): array => [$d->record_id, $d->color, $d->points])->all());
    }

    private function as(): static
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }

    /** @param  list<array<string, mixed>>  $drawings */
    private function batch(array $drawings): \Illuminate\Testing\TestResponse
    {
        return $this->as()->putJson('/api/investigations/inv-lbr-case/drawings/batch', ['drawings' => $drawings]);
    }

    /** @return array{0: float, 1: float, 2: bool} the node's stored x and y, and whether it is deleted */
    private function node(string $name): array
    {
        $node = InvestigationNode::query()->withoutGlobalScopes()->findOrFail("inv-lbr-node-{$name}");

        return [(float) $node->x, (float) $node->y, (bool) $node->deleted];
    }

    /**
     * Runs $other once, right after the first read of the record $id of $class (its 'retrieved' event).
     *
     * @param  class-string<Model>  $class
     * @return \Closure(): bool whether it ran
     */
    private function afterTheRead(string $class, string $id, \Closure $other): \Closure
    {
        $ran = false;
        Event::listen('eloquent.retrieved: '.$class, function (Model $model) use ($id, $other, &$ran): void {
            if ($ran || $model->getKey() !== $id) {
                return;
            }
            $ran = true; // first: the other request's own reads come through here too
            $other();
        });

        return function () use (&$ran): bool {
            return $ran;
        };
    }
}
