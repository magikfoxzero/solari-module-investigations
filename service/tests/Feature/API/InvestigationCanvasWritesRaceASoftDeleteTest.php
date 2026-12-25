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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The canvas writes that read, then wrote the copy they read with no lock (D8C-R, BACKLOG "DECISIONS-8C reviews";
 * REVIEW8C-D2 F2; the owner's rule of 2026-12-13, DECISIONS-8C: "an update that loses a race with a soft delete
 * answers 404 with the module's usual not-found body, and stores nothing"; model verification/tla/updatedelete):
 * PUT /api/investigations/{id}/canvas, .../nodes/{nodeId}, .../connections/{connectionId} and
 * .../drawings/{drawingId}. Each found its record through the global scopes, then saved that instance: a record
 * soft-deleted in between (on its own, DELETE .../{id}: deleted_by + delete(); or with its case, whose
 * deleteWithValidation() cascades to its nodes, connections and drawings) was written into and the answer was 200.
 * Now each writes in one transaction under the record's row lock (lockIfLive()): gone, it answers its own 404 and
 * writes nothing. The write is made on the locked row, so a change another request committed in between is
 * merged into (the canvas state) or overwritten by what this request sent (a field it sends with the value it
 * read was not dirty on the stale copy: the other value stayed, and the answer showed this request's).
 *
 * The other request runs once, on its own instance, right after the action's read of the record (the model's
 * 'retrieved' event for that key).
 */
class InvestigationCanvasWritesRaceASoftDeleteTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-cwr-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-cwr-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invcwrowner',
            'email' => 'invcwrowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-cwr-case', 'title' => 'Case', 'case_number' => 'CASE-CWR-001', 'status' => 'open', 'priority' => 'high',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
            'canvas_state' => ['zoom' => 1],
        ]);
        $p = $this->partition->record_id;
        foreach (['a', 'b'] as $name) {
            InvestigationNode::create([
                'record_id' => "inv-cwr-node-{$name}", 'investigation_id' => 'inv-cwr-case', 'entity_type' => 'event',
                'entity_id' => $this->ownEvent("event-cwr-{$name}", $this->owner), 'x' => 10, 'y' => 20, 'label_override' => 'Old', 'partition_id' => $p,
            ]);
        }
        InvestigationConnection::create([
            'record_id' => 'inv-cwr-connection', 'investigation_id' => 'inv-cwr-case', 'from_node_id' => 'inv-cwr-node-a',
            'to_node_id' => 'inv-cwr-node-b', 'notes' => 'Old', 'partition_id' => $p,
        ]);
        InvestigationDrawing::create([
            'record_id' => 'inv-cwr-drawing', 'investigation_id' => 'inv-cwr-case', 'tool' => InvestigationDrawing::TOOL_PENCIL,
            'points' => [['x' => 10, 'y' => 20]], 'color' => '#ff0000', 'size' => 2, 'text' => 'Old', 'partition_id' => $p,
        ]);
    }

    /**
     * @return array<string, array{0: class-string<InvestigationNode|InvestigationConnection|InvestigationDrawing>, 1: string, 2: string, 3: string, 4: string}>
     *  the model, its id, the route's segment, the changed field, the answer's key
     */
    public static function records(): array
    {
        return [
            'node' => [InvestigationNode::class, 'inv-cwr-node-a', 'nodes', 'label_override', 'node'],
            'connection' => [InvestigationConnection::class, 'inv-cwr-connection', 'connections', 'notes', 'connection'],
            'drawing' => [InvestigationDrawing::class, 'inv-cwr-drawing', 'drawings', 'text', 'drawing'],
        ];
    }

    /** @param class-string<InvestigationNode|InvestigationConnection|InvestigationDrawing> $model */
    #[Test]
    #[DataProvider('records')]
    public function test_a_change_of_a_record_deleted_after_the_read_is_its_404_and_writes_nothing(
        string $model, string $id, string $segment, string $field, string $key
    ): void {
        $ran = $this->afterTheRead($model, $id, function () use ($model, $id): void {
            $gone = $model::query()->findOrFail($id);
            $gone->deleted_by = $this->owner->record_id; // as the route's destroy action
            $gone->delete();
        });

        $response = $this->as()->putJson("/api/investigations/inv-cwr-case/{$segment}/{$id}", [$field => 'New']);

        $this->assertTrue($ran(), 'the delete ran');
        $this->assertSame(['value' => false, 'result' => ucfirst($key).' not found', 'code' => 404], $response->json());
        $this->assertSame(['Old', true], $this->row($model, $id, $field), 'nothing written into the deleted row');
    }

    /** @param class-string<InvestigationNode|InvestigationConnection|InvestigationDrawing> $model */
    #[Test]
    #[DataProvider('records')]
    public function test_a_change_of_a_record_whose_case_is_deleted_after_the_read_is_its_404_and_writes_nothing(
        string $model, string $id, string $segment, string $field, string $key
    ): void {
        $ran = $this->afterTheRead($model, $id, fn () => Investigation::query()->findOrFail('inv-cwr-case')->deleteWithValidation($this->owner->record_id));

        $response = $this->as()->putJson("/api/investigations/inv-cwr-case/{$segment}/{$id}", [$field => 'New']);

        $this->assertTrue($ran(), 'the case\'s delete ran');
        $this->assertSame(['value' => false, 'result' => ucfirst($key).' not found', 'code' => 404], $response->json());
        $this->assertSame(['Old', true], $this->row($model, $id, $field), 'deleted with its case, nothing written');
    }

    /** @param class-string<InvestigationNode|InvestigationConnection|InvestigationDrawing> $model */
    #[Test]
    #[DataProvider('records')]
    public function test_a_change_committed_after_the_read_is_overwritten_with_what_the_request_sent(
        string $model, string $id, string $segment, string $field, string $key
    ): void {
        $ran = $this->afterTheRead($model, $id, function () use ($model, $id, $field): void {
            $other = $model::query()->findOrFail($id);
            $other->{$field} = 'Other'; // another request's change, committed
            $other->save();
        });

        // the value this request read: on the stale copy it was not dirty, so nothing was written
        $response = $this->as()->putJson("/api/investigations/inv-cwr-case/{$segment}/{$id}", [$field => 'Old']);

        $this->assertTrue($ran(), 'the other change ran');
        $this->assertSame(
            [200, 'Old', ['Old', false]],
            [$response->status(), $response->json("result.{$key}.{$field}"), $this->row($model, $id, $field)],
            'stored as sent and answered as stored'
        );
    }

    #[Test]
    public function test_a_canvas_state_of_a_case_deleted_after_the_read_is_a_404_and_writes_nothing(): void
    {
        $ran = $this->afterTheRead(Investigation::class, 'inv-cwr-case',
            fn () => Investigation::query()->findOrFail('inv-cwr-case')->deleteWithValidation($this->owner->record_id));

        $response = $this->as()->putJson('/api/investigations/inv-cwr-case/canvas', ['zoom' => 2]);

        $this->assertTrue($ran(), 'the delete ran');
        $this->assertSame(['value' => false, 'result' => 'Investigation not found', 'code' => 404], $response->json());
        $case = Investigation::withoutGlobalScopes()->findOrFail('inv-cwr-case');
        $this->assertEquals([['zoom' => 1], true], [$case->canvas_state, (bool) $case->deleted], 'nothing written into the deleted case');
    }

    #[Test]
    public function test_a_canvas_state_committed_after_the_read_is_merged_into(): void
    {
        $ran = $this->afterTheRead(Investigation::class, 'inv-cwr-case',
            fn () => Investigation::query()->findOrFail('inv-cwr-case')->updateCanvasState(['panX' => 50])); // another request's pan

        $response = $this->as()->putJson('/api/investigations/inv-cwr-case/canvas', ['zoom' => 2]);

        $this->assertTrue($ran(), 'the other change ran');
        $this->assertSame(200, $response->status(), (string) $response->getContent());
        $merged = ['zoom' => 2, 'panX' => 50];
        $this->assertEquals(
            [$merged, $merged],
            [Investigation::query()->findOrFail('inv-cwr-case')->canvas_state, $response->json('result.canvas_state')],
            'the pan kept, and answered as stored'
        );
    }

    private function as(): static
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }

    /**
     * @param  class-string<InvestigationNode|InvestigationConnection|InvestigationDrawing>  $model
     * @return array{0: mixed, 1: bool} the field's stored value and whether the row is deleted
     */
    private function row(string $model, string $id, string $field): array
    {
        $row = $model::query()->withoutGlobalScopes()->findOrFail($id);

        return [$row->{$field}, (bool) $row->deleted];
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
