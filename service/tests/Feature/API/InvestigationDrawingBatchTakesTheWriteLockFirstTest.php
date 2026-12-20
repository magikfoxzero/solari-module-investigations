<?php

namespace Tests\Feature\API;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationDrawing;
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
 * suites, on a SQLite file of its own (the module's migrations), through the real route.
 */
class InvestigationDrawingBatchTakesTheWriteLockFirstTest extends TestCase
{
    private string $file = '';

    private string $defaultConnection = '';

    /** What the other connection's write in the window met. */
    private ?string $other = null;

    private IdentityUser $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->defaultConnection = DB::getDefaultConnection();
        $this->file = storage_path('framework/d8crc_inv_writelock_'.getmypid().'.sqlite');
        $this->removeFiles();
        touch($this->file);
        // webos/config/database.php's SQLite settings (see the template): a rollback journal, Laravel's default
        // here, holds the other connection's commit back, and the window does not open
        $base = config('database.connections.sqlite');
        $base = array_merge(is_array($base) ? $base : [], [
            'database' => $this->file, 'url' => null, 'busy_timeout' => 5000, 'journal_mode' => 'wal',
            'synchronous' => 'normal', 'transaction_mode' => 'DEFERRED',
        ]);
        config(['database.connections.iv_a' => $base, 'database.connections.iv_b' => array_merge($base, ['busy_timeout' => 100])]);
        DB::setDefaultConnection('iv_a');
        $this->artisan('migrate', ['--database' => 'iv_a', '--force' => true])->assertSuccessful();
        Schema::connection('iv_a')->create('iv_other', function (Blueprint $t) {
            $t->string('id')->primary();
        });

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

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->defaultConnection);
        DB::purge('iv_a');
        DB::purge('iv_b');
        $this->removeFiles();
        parent::tearDown();
    }

    #[Test]
    public function test_no_other_connection_commits_between_the_batchs_find_and_its_write_and_the_drawing_is_stored(): void
    {
        // right after the drawing's find, inside the batch's transaction
        DB::listen(function (QueryExecuted $query): void {
            if ($this->other !== null || $query->connectionName !== 'iv_a'
                || ! str_starts_with($query->sql, 'select * from "investigation_drawings" where "record_id" = ?')
                || DB::connection('iv_a')->transactionLevel() < 1) {
                return;
            }
            try {
                DB::connection('iv_b')->table('iv_other')->insert(['id' => 'x']); // another request's write
                $this->other = 'committed';
            } catch (QueryException $e) {
                $this->other = str_contains($e->getMessage(), 'database is locked') ? 'waits for the lock' : $e->getMessage();
            }
        });
        $failed = null; // what the batch logged when it failed (its 500)
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$failed): void {
            $error = $log->context['error'] ?? null;
            if ($log->message === 'Batch update drawings failed' && is_string($error)) {
                $failed = str_contains($error, 'database is locked') ? 'database is locked' : $error;
            }
        });

        $response = $this->authenticateAs($this->user)->putJson('/api/investigations/inv-lock-case/drawings/batch', ['drawings' => [
            ['record_id' => 'inv-lock-drawing', 'tool' => 'pencil', 'points' => [['x' => 1, 'y' => 1]], 'color' => '#00ff00'],
        ]]);

        $other = DB::connection('iv_b');
        $other->table('iv_other')->insert(['id' => 'after']); // the lock ends with the transaction
        $journal = $other->selectOne('pragma journal_mode');
        $this->assertSame(
            [200, null, '#00ff00', 'waits for the lock', ['after'], 'wal'],
            [
                $response->getStatusCode(), $failed,
                $other->table('investigation_drawings')->where('record_id', 'inv-lock-drawing')->value('color'), $this->other,
                $other->table('iv_other')->orderBy('id')->pluck('id')->all(),
                is_object($journal) ? ($journal->journal_mode ?? null) : null,
            ],
        );
    }

    private function removeFiles(): void
    {
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if ($this->file !== '' && is_file($this->file.$suffix)) {
                unlink($this->file.$suffix);
            }
        }
    }
}
