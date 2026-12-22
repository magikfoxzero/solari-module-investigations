<?php

namespace Tests\Feature\API;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Str;
use NewSolari\Core\Testing\SqliteWriteWindow;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * POST /api/investigations/{id}/nodes/bulk on a FILE SQLite database with production's settings (core's
 * SqliteWriteWindow; SQLITE-SWEEP-PLAN, lane S-REST-A). The batch's transaction (InvestigationsController::
 * bulkStoreNodes()) looked each entry up (hasEntity(), a plain SELECT) before it created its node. Another
 * connection's commit right after that read made the node's INSERT fail at once ("database is locked",
 * SQLITE_BUSY_SNAPSHOT: busy_timeout does not wait for it): a 500 'Failed to add nodes'. The transaction
 * now takes the write lock first (WriteLock::transaction), so the other connection waits and the nodes
 * are stored.
 */
#[RequiresPhpExtension('pdo_sqlite')]
class InvestigationBulkAddTakesTheWriteLockFirstTest extends TestCase
{
    use SqliteWriteWindow;

    #[Test]
    public function test_a_bulk_add_is_stored_while_another_connection_writes_after_the_first_lookup(): void
    {
        $this->openSqliteWindow('ib');
        $partition = IdentityPartition::create(['record_id' => 'inv-bulklock-p1', 'name' => 'P1', 'description' => 't']);
        $owner = IdentityUser::create([
            'record_id' => 'inv-bulklock-owner', 'partition_id' => $partition->record_id, 'username' => 'invbulklockowner',
            'email' => 'invbulklockowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $investigation = Investigation::create([
            'record_id' => 'inv-bulklock-case', 'title' => 'Case', 'case_number' => 'CASE-BULKLOCK-001',
            'partition_id' => $partition->record_id, 'created_by' => $owner->record_id, 'is_public' => false,
        ]);
        $events = [];
        foreach (['Alpha', 'Beta'] as $title) {
            $events[] = Event::create([
                'title' => $title, 'description' => 'x', 'start_date' => '2026-01-01', 'end_date' => '2026-01-01',
                'partition_id' => $partition->record_id, 'created_by' => $owner->record_id, 'is_public' => false,
            ])->record_id;
        }
        // the first lookup of the canvas inside the batch's transaction (hasEntity())
        $this->commitFromAnotherConnectionAfter(static fn (QueryExecuted $q): bool => str_starts_with($q->sql, 'select') && str_contains($q->sql, 'from "investigation_nodes"'));

        $response = $this->authenticateAs($owner, $partition->record_id)->postJson(
            "/api/investigations/{$investigation->record_id}/nodes/bulk",
            ['entities' => array_map(static fn (string $id): array => ['entity_type' => 'event', 'entity_id' => $id], $events)],
        );

        sort($events); // the stored ids are compared in id order
        $this->assertSame(
            [201, null, $events, 'waits for the lock', ['after']],
            [
                $response->getStatusCode(),
                $this->loggedError('Bulk add nodes failed'),
                $this->otherSqliteConnection()->table('investigation_nodes')->where('investigation_id', $investigation->record_id)->orderBy('entity_id')->pluck('entity_id')->all(),
                $this->otherConnectionsWrite(),
                $this->otherConnectionWritesAfter(),
            ],
            (string) $response->getContent(),
        );
    }
}
