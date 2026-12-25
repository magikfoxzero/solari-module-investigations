<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event as LaravelEvent;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Events\NodeAdded;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Adding many records to a canvas at once (POST /{id}/nodes/bulk): every entry is judged on its own
 * and the batch goes on past one it cannot add - skipped with its index in the batch and the
 * reason (no type or id, not text, a type the canvas does not link, already on the canvas, no such
 * record, a record the caller may not read). A node goes where the entry asks, else at 100 + 50 for
 * each node added before it, on both axes. Each added node is announced (NodeAdded). A batch of 100
 * is taken; a position off the canvas refuses the batch with the field's message.
 */
class InvestigationBulkAddAnswersTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private IdentityUser $other;

    private Investigation $investigation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-bulk-p1', 'name' => 'P1', 'description' => 't']);
        foreach (['owner', 'other'] as $role) {
            $this->{$role} = IdentityUser::create([
                'record_id' => "inv-bulk-{$role}", 'partition_id' => $this->partition->record_id, 'username' => "invbulk{$role}",
                'email' => "invbulk{$role}@example.com", 'password_hash' => 'password', 'is_active' => true,
            ]);
        }
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-bulk-investigation', 'title' => 'Case', 'case_number' => 'CASE-BULK-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    #[Test]
    public function test_each_entry_is_added_or_skipped_with_its_index_and_reason_and_the_batch_goes_on(): void
    {
        LaravelEvent::fake([NodeAdded::class]);
        [$a, $b, $c, $onCanvas] = [$this->event('Alpha'), $this->event('Beta'), $this->event('Gamma'), $this->event('Delta')];
        InvestigationNode::create([
            'investigation_id' => $this->investigation->record_id, 'entity_type' => 'event', 'entity_id' => $onCanvas->record_id,
            'x' => 0, 'y' => 0, 'partition_id' => $this->partition->record_id,
        ]);
        $private = $this->event('Informant', $this->other);

        $response = $this->bulk([
            ['entity_type' => 'event', 'entity_id' => $a->record_id],
            ['entity_type' => 'event'],
            ['entity_type' => 'bogus', 'entity_id' => 'x'],
            ['entity_type' => 'event', 'entity_id' => $onCanvas->record_id],
            ['entity_type' => 'event', 'entity_id' => 'event-missing'],
            ['entity_type' => 'event', 'entity_id' => $private->record_id],
            ['entity_type' => 'event', 'entity_id' => ['not', 'text']],
            ['entity_type' => 'event', 'entity_id' => $b->record_id],
            ['entity_type' => 'event', 'entity_id' => $c->record_id, 'x' => '250.5', 'y' => 300],
        ]);

        $response->assertStatus(201);
        $this->assertSame([
            ['index' => 1, 'reason' => 'Missing entity_type or entity_id'],
            ['index' => 2, 'reason' => 'Invalid entity type'],
            ['index' => 3, 'reason' => 'Entity already on canvas'],
            ['index' => 4, 'reason' => 'Entity not found'],
            ['index' => 5, 'reason' => 'Entity not found'], // somebody's private record: as one that is not there
            ['index' => 6, 'reason' => 'entity_type and entity_id must be strings'],
        ], $response->json('result.skipped'));
        $this->assertSame([3, 6, 'Bulk add completed'], [$response->json('result.created_count'), $response->json('result.skipped_count'), $response->json('result.message')]);

        $added = [];
        foreach ((array) $response->json('result.nodes') as $node) {
            $added[$node['entity_id']] = [$node['x'], $node['y']];
        }
        $this->assertEquals([$a->record_id => [100, 100], $b->record_id => [150, 150], $c->record_id => [250.5, 300]], $added);
        $stored = [];
        foreach (InvestigationNode::where('investigation_id', $this->investigation->record_id)->where('entity_id', '!=', $onCanvas->record_id)->get() as $node) {
            $stored[$node->entity_id] = [$node->x, $node->y];
        }
        $expectedStored = [$a->record_id => [100.0, 100.0], $b->record_id => [150.0, 150.0], $c->record_id => [250.5, 300.0]];
        ksort($expectedStored);
        ksort($stored);
        $this->assertSame($expectedStored, $stored);

        $announced = [];
        LaravelEvent::assertDispatched(NodeAdded::class, function (NodeAdded $event) use (&$announced): bool {
            $announced[] = $event->node->entity_id;

            return $event->user->getRecordId() === $this->owner->record_id;
        });
        sort($announced);
        $expected = [$a->record_id, $b->record_id, $c->record_id];
        sort($expected);
        $this->assertSame($expected, $announced);
    }

    #[Test]
    public function test_a_batch_of_one_hundred_entries_is_taken(): void
    {
        $response = $this->bulk(array_fill(0, 100, ['entity_type' => 'bogus', 'entity_id' => 'x']));

        $response->assertStatus(201);
        $this->assertSame([0, 100], [$response->json('result.created_count'), $response->json('result.skipped_count')]);
    }

    #[Test]
    public function test_a_position_off_the_canvas_refuses_the_batch_with_the_fields_message(): void
    {
        $event = $this->event('Alpha');

        $response = $this->bulk([
            ['entity_type' => 'event', 'entity_id' => $event->record_id, 'x' => 10],
            ['entity_type' => 'event', 'entity_id' => $event->record_id, 'x' => 10, 'y' => -100001],
        ]);

        $response->assertStatus(422);
        $this->assertSame(['value' => false, 'result' => 'Validation failed', 'code' => 422, 'errors' => [
            'entities.1.y' => ['The y of a node must be between -100000 and 100000.'],
        ]], $response->json());
        $this->assertSame(0, InvestigationNode::count());
    }

    private function event(string $title, ?IdentityUser $by = null): Event
    {
        return Event::create([
            'title' => $title, 'description' => 'x', 'start_date' => '2026-01-01', 'end_date' => '2026-01-01',
            'partition_id' => $this->partition->record_id, 'created_by' => ($by ?? $this->owner)->record_id, 'is_public' => false,
        ]);
    }

    /** @param list<array<string, mixed>> $entities */
    private function bulk(array $entities): TestResponse
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id)
            ->postJson("/api/investigations/{$this->investigation->record_id}/nodes/bulk", ['entities' => $entities]);
    }
}
