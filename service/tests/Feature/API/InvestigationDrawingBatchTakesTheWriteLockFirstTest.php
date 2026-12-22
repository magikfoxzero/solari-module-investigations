<?php

namespace Tests\Feature\API;

use NewSolari\Core\Testing\SqliteWriteWindow;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationDrawing;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The drawing batch on a FILE SQLite database with webos's SQLite settings (WAL, DEFERRED) takes the database's
 * write lock first, ahead of its finds (D8C-R, lane R-C: the case's lockIfLive() is the batch transaction's first
 * statement, and it calls WriteLock::takeFirst(); HELPER.md "SQLite: the write lock first"). Right after the
 * drawing's find, another connection writes: it must wait for the lock, and the batch's write is stored. In one
 * process the other connection cannot wait, so it gives up after its own busy_timeout of 100 ms, where a real
 * request would wait.
 *
 * Before, the transaction's first statement was that find: it only opened a snapshot, the other connection
 * committed, and the batch's first write failed at once ("database is locked", SQLITE_BUSY_SNAPSHOT; busy_timeout
 * does not wait for it): a 500. The template is folders' FolderRenameTakesTheWriteLockFirstTest. It runs in both
 * suites, on a SQLite file of its own (the module's migrations), through the real route. Core's
 * SqliteWriteWindow opens the file database, the second connection and the window.
 */
#[RequiresPhpExtension('pdo_sqlite')]
class InvestigationDrawingBatchTakesTheWriteLockFirstTest extends TestCase
{
    use SqliteWriteWindow;

    private IdentityUser $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSqliteWindow('iv');

        $partition = IdentityPartition::create(['record_id' => 'partition-invlock-01', 'name' => 'Lock', 'is_active' => true]);
        $this->user = IdentityUser::create([
            'record_id' => 'user-invlock-01', 'partition_id' => $partition->record_id,
            'username' => 'invlock', 'email' => 'invlock@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->user->setSystemUser(true);
        Investigation::create([
            'record_id' => 'inv-lock-case', 'title' => 'Case', 'case_number' => 'CASE-LOCK-001', 'status' => 'open', 'priority' => 'high',
            'partition_id' => $partition->record_id, 'created_by' => $this->user->record_id, 'is_public' => false,
        ]);
        InvestigationDrawing::create([
            'record_id' => 'inv-lock-drawing', 'investigation_id' => 'inv-lock-case', 'tool' => InvestigationDrawing::TOOL_PENCIL,
            'points' => [['x' => 10, 'y' => 20]], 'color' => '#ff0000', 'size' => 2, 'partition_id' => $partition->record_id,
        ]);
    }

    #[Test]
    public function test_no_other_connection_commits_between_the_batchs_find_and_its_write_and_the_drawing_is_stored(): void
    {
        // right after the drawing's find, inside the batch's transaction
        $this->commitFromAnotherConnectionAfter('select * from "investigation_drawings" where "record_id" = ?');

        $response = $this->authenticateAs($this->user)->putJson('/api/investigations/inv-lock-case/drawings/batch', ['drawings' => [
            ['record_id' => 'inv-lock-drawing', 'tool' => 'pencil', 'points' => [['x' => 1, 'y' => 1]], 'color' => '#00ff00'],
        ]]);

        $other = $this->otherSqliteConnection();
        $afterTheLock = $this->otherConnectionWritesAfter(); // the lock ends with the transaction
        $journal = $other->selectOne('pragma journal_mode');
        $this->assertSame(
            [200, null, '#00ff00', 'waits for the lock', ['after'], 'wal'],
            [
                $response->getStatusCode(), $this->loggedError('Batch update drawings failed'),
                $other->table('investigation_drawings')->where('record_id', 'inv-lock-drawing')->value('color'), $this->otherConnectionsWrite(),
                $afterTheLock,
                is_object($journal) ? ($journal->journal_mode ?? null) : null,
            ],
        );
    }
}
