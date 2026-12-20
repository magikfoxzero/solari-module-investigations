<?php

namespace Tests\Feature\API;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A PUT /api/investigations/{id} on SQLite as webos runs it (a database file, WAL, DEFERRED transactions:
 * webos/config/database.php) while another request writes (REVIEW8C-D F1; coordinator 2026-12-13/19, lane
 * D8C-D2's sites).
 *
 * The PUT's transaction (InvestigationsController::update(), around MetaAppBase::updateContainerItem(), which
 * takes no lock of its own) starts with lockIfLive() and writes later. SQLite has no FOR UPDATE, so that read
 * only opened a snapshot: another connection's commit in between, here from the case's 'saving' event right
 * before its UPDATE, made SQLite refuse that write at once (SQLITE_BUSY_SNAPSHOT, "database is locked":
 * busy_timeout does not wait for it), and the PUT answered 500. lockIfLive() now takes the database's write lock
 * first (WriteLock::takeFirst()), so the other connection's write waits for the PUT instead, and nothing in the
 * action has to change. In one process the other connection cannot wait for the lock, so it gives up after its
 * own busy_timeout of 100 ms where a real request would wait (as core's LockIfLiveTakesTheWriteLockFirstTest).
 *
 * Not RefreshDatabase: its transaction around the test would nest the PUT's (and in-memory SQLite has no second
 * connection). Its own database file, migrated in setUp(), removed in tearDown().
 */
class InvestigationUpdateWhileAnotherRequestCommitsOnSqliteTest extends TestCase
{
    private string $file;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    /** What the other connection's write in the window met. */
    private ?string $other = null;

    /** @var list<string> the request's error logs: what failed, and whether it was SQLite's lock */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = storage_path('framework/d8c2_investigation_put_'.getmypid().'.sqlite');
        $this->removeFiles();
        touch($this->file);
        $settings = [
            'driver' => 'sqlite', 'database' => $this->file, 'prefix' => '', 'foreign_key_constraints' => true,
            // webos/config/database.php's sqlite settings
            'busy_timeout' => 5000, 'journal_mode' => 'wal', 'synchronous' => 'normal', 'transaction_mode' => 'DEFERRED',
        ];
        config(['database.connections.d8c2a' => $settings, 'database.connections.d8c2b' => array_merge($settings, ['busy_timeout' => 100])]);
        DB::setDefaultConnection('d8c2a');
        $this->artisan('migrate', ['--database' => 'd8c2a', '--force' => true])->assertExitCode(0);
        Schema::connection('d8c2a')->create('d8c2_other', function (Blueprint $table): void {
            $table->string('id')->primary();
        });

        $this->partition = IdentityPartition::create(['record_id' => 'inv-sqlite-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-sqlite-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invsqliteowner',
            'email' => 'invsqliteowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
    }

    protected function tearDown(): void
    {
        DB::purge('d8c2a');
        DB::purge('d8c2b');
        $this->removeFiles();
        parent::tearDown();
    }

    #[Test]
    public function test_no_other_connection_commits_inside_the_puts_transaction_and_the_change_is_written(): void
    {
        $id = Investigation::create([
            'record_id' => 'inv-sqlite-case', 'title' => 'Case', 'case_number' => 'CASE-SQLITE-001', 'status' => 'open',
            'priority' => 'high', 'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id,
            'is_public' => false,
        ])->record_id;
        $fired = false;
        Event::listen('eloquent.saving: '.Investigation::class, function () use (&$fired): void {
            if ($fired) {
                return;
            }
            $fired = true;
            try {
                DB::connection('d8c2b')->table('d8c2_other')->insert(['id' => 'x']); // another request's write
                $this->other = 'committed';
            } catch (QueryException $e) {
                $this->other = str_contains($e->getMessage(), 'database is locked') ? 'waits for the lock' : $e->getMessage();
            }
        });

        Event::listen(MessageLogged::class, function (MessageLogged $log): void {
            if ($log->level === 'error') {
                $error = $log->context['error'] ?? null;
                $this->logged[] = $log->message.(is_string($error) && str_contains($error, 'database is locked') ? ': database is locked' : '');
            }
        });

        $response = $this->authenticateAs($this->owner, $this->partition->record_id)
            ->putJson("/api/investigations/{$id}", ['title' => 'Changed']);

        $other = DB::connection('d8c2b');
        $other->table('d8c2_other')->insert(['id' => 'after']); // the lock ends with the PUT's transaction
        $journal = $other->selectOne('pragma journal_mode');
        $this->assertSame(
            [200, [], 'waits for the lock', 'Changed', ['after'], 'wal'],
            [
                $response->status(), $this->logged, $this->other, $other->table('investigations')->where('record_id', $id)->value('title'),
                $other->table('d8c2_other')->pluck('id')->all(), is_object($journal) ? ($journal->journal_mode ?? null) : null,
            ],
            (string) $response->getContent(),
        );
    }

    private function removeFiles(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            if (is_file($this->file.$suffix)) {
                unlink($this->file.$suffix);
            }
        }
    }
}
