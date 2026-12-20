<?php

namespace Tests\Feature\API;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use NewSolari\Events\Models\Event as CalendarEvent;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A write that loses a race with a soft delete answers the module's own 404 and writes nothing into the deleted
 * row (owner 2026-12-13, DECISIONS-8C; model verification/tla/updatedelete):
 *
 * - PUT /api/investigations/{id}, the case soft-deleted (DELETE: deleteContainerItem() -> deleteWithValidation(),
 *   deleted = true) after the write committed: the re-read (freshIfLive()) finds it gone. refresh() drops the
 *   global scopes: the PUT answered 200 with the deleted case.
 * - The same PUT, the case deleted before the write: refused under the case's row lock, which the action now
 *   takes (MetaAppBase::updateContainerItem() takes none). The change was written into the deleted row, with a 200.
 * - POST /api/investigations/{id}/nodes bringing back a removed node, the node removed again (DELETE .../nodes/{id}:
 *   delete()) right after the restore: the re-read finds it gone and the action answers its 'Node not found'. fresh()
 *   found the deleted node: a 200 with it.
 *
 * The delete runs once, on its own instance: after the write from the record's 'saved' event; before it right
 * after the controller's find() (the request's first read of the row through the global scopes).
 */
class InvestigationUpdateRacesASoftDeleteTest extends TestCase
{
    use RefreshDatabase;

    private const GONE = ['value' => false, 'result' => 'Investigation not found', 'code' => 404];

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-race-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-race-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invraceowner',
            'email' => 'invraceowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-race-case', 'title' => 'Case', 'case_number' => 'CASE-RACE-001', 'status' => 'open', 'priority' => 'high',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    #[Test]
    public function test_a_change_whose_case_is_deleted_after_the_write_answers_404(): void
    {
        $id = $this->investigation->record_id;
        $ran = $this->deleteOnTheSave(Investigation::class, $id, fn () => $this->deleteCase($id));

        $response = $this->as()->putJson("/api/investigations/{$id}", ['title' => 'Changed']);

        $this->assertTrue($ran(), 'the delete ran');
        $this->assertSame(self::GONE, $response->assertStatus(404)->json());
        $this->assertSame(['Changed', true], $this->row($id), 'the write came first, then the delete');
    }

    #[Test]
    public function test_a_change_whose_case_is_deleted_before_the_write_is_refused_and_writes_nothing(): void
    {
        $id = $this->investigation->record_id;
        $ran = false;
        DB::listen(function (QueryExecuted $query) use ($id, &$ran): void {
            if ($ran || ! in_array($id, $query->bindings, true)
                || preg_match('/^select .* from [`"]investigations[`"] where .*[`"]deleted[`"] = \?/', $query->sql) !== 1) {
                return;
            }
            $ran = true; // first: the delete's own reads run through here too
            $this->deleteCase($id);
        });

        $response = $this->as()->putJson("/api/investigations/{$id}", ['title' => 'Changed']);

        $this->assertTrue($ran, 'the delete ran');
        $this->assertSame(self::GONE, $response->assertStatus(404)->json(), 'the module\'s body, not the handler\'s');
        $this->assertSame(['Case', true], $this->row($id), 'nothing written into the deleted case');
    }

    /**
     * The answer keeps its shape (coordinator's condition, GO 8C): it was the case after refresh(), which reloads
     * the row and whatever relation was loaded on the case during the request. None is: the access checks query the
     * shares directly (core Shareable::userHasShareAccess()), the model has no $with or $appends, and no save hook
     * reads a relation. So the answer was the stored row's attributes, and the re-read (freshIfLive()) gives the
     * same keys. The SPA's store puts the answer in place of the list's item and of the open case
     * (frontend/store.ts updateInvestigation), so a key that dropped out would drop out of the page. This passes
     * on the code before the fix too (run_with_orig): it shows the shape did not change.
     */
    #[Test]
    public function test_a_change_answers_the_case_as_stored_with_the_keys_it_always_had(): void
    {
        $id = $this->investigation->record_id;

        $answer = $this->as()->putJson("/api/investigations/{$id}", ['title' => 'Changed'])->assertOk()->json('result.investigation');

        $this->assertIsArray($answer);
        $this->assertEqualsCanonicalizing(array_keys(Investigation::withoutGlobalScopes()->findOrFail($id)->toArray()), array_keys($answer));
        $this->assertSame('Changed', $answer['title']);
    }

    #[Test]
    public function test_a_node_brought_back_and_removed_again_right_after_answers_404(): void
    {
        $event = CalendarEvent::create([
            'title' => 'Harbour meeting', 'description' => 'x', 'start_date' => '2026-01-01', 'end_date' => '2026-01-01',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        $node = InvestigationNode::create([
            'investigation_id' => $this->investigation->record_id, 'entity_type' => 'event', 'entity_id' => $event->record_id,
            'x' => 100, 'y' => 100, 'partition_id' => $this->partition->record_id,
        ]);
        $node->delete();
        $nodeId = $node->record_id;
        $ran = $this->deleteOnTheSave(InvestigationNode::class, $nodeId, function () use ($nodeId): void {
            $again = InvestigationNode::withoutGlobalScopes()->findOrFail($nodeId);
            $again->deleted_by = $this->owner->record_id; // as destroyNode()
            $again->delete();
        });

        $response = $this->as()->postJson("/api/investigations/{$this->investigation->record_id}/nodes", ['entity_type' => 'event', 'entity_id' => $event->record_id]);

        $this->assertTrue($ran(), 'the delete ran');
        $this->assertSame(['value' => false, 'result' => 'Node not found', 'code' => 404], $response->assertStatus(404)->json());
        $this->assertTrue((bool) InvestigationNode::withoutGlobalScopes()->findOrFail($nodeId)->deleted, 'restored, then removed again');
    }

    private function as(): static
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }

    private function deleteCase(string $id): void
    {
        Investigation::withoutGlobalScopes()->findOrFail($id)->deleteWithValidation($this->owner->record_id);
    }

    /** @return array{0: mixed, 1: bool} the case's title and whether it is deleted */
    private function row(string $id): array
    {
        $case = Investigation::withoutGlobalScopes()->findOrFail($id);

        return [$case->title, (bool) $case->deleted];
    }

    /**
     * Runs $delete once, at the first 'saved' of the record $id of $class.
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $class
     * @return \Closure(): bool whether it ran
     */
    private function deleteOnTheSave(string $class, string $id, \Closure $delete): \Closure
    {
        $ran = false;
        Event::listen('eloquent.saved: '.$class, function (\Illuminate\Database\Eloquent\Model $model) use ($id, $delete, &$ran): void {
            if ($ran || $model->getKey() !== $id) {
                return; // the delete's own save
            }
            $ran = true;
            $delete();
        });

        return function () use (&$ran): bool {
            return $ran;
        };
    }
}
