<?php

namespace Tests\Feature\API;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use NewSolari\AIService\Contracts\AIServiceInterface;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A node whose record has none of the fields a summary sends (a task with no title, description, status,
 * priority or due date): the summary answers "No content available to summarize." with no key points, and the
 * AI is not called. The task is a stand-in with the tasks table's columns, all nullable, registered under the
 * type key (the tasks module is not installed in this service). MUT-8 "Who can reach a method" (2026-12-12): a
 * stand-in record reaches the branch, so "every record has a NOT NULL name or title" does not make it unreachable.
 */
class InvestigationAIEmptyRecordTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, class-string> */
    private array $morphMap = [];

    protected function tearDown(): void
    {
        Relation::morphMap($this->morphMap, false);
        parent::tearDown();
    }

    #[Test]
    public function test_a_record_with_no_text_is_answered_without_the_ai(): void
    {
        Http::preventStrayRequests();
        $partition = IdentityPartition::create(['record_id' => 'inv-aiempty-p1', 'name' => 'P1', 'description' => 't']);
        $owner = IdentityUser::create([
            'record_id' => 'inv-aiempty-owner', 'partition_id' => $partition->record_id, 'username' => 'invaiemptyowner',
            'email' => 'invaiemptyowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $investigation = Investigation::create([
            'record_id' => 'inv-aiempty-case', 'title' => 'Case', 'case_number' => 'CASE-AIEMPTY-001',
            'partition_id' => $partition->record_id, 'created_by' => $owner->record_id, 'is_public' => false,
        ]);
        $ai = \Mockery::mock(AIServiceInterface::class);
        $ai->shouldNotReceive('summarizeText');
        $this->app->instance(AIServiceInterface::class, $ai);

        // the tasks table's columns, all nullable, as a temporary table (MySQL creates and drops it without
        // committing the test's transaction)
        $table = 'inv_empty_standin_tasks';
        DB::statement(DB::getDriverName() === 'mysql' ? "drop temporary table if exists `{$table}`" : "drop table if exists \"{$table}\"");
        Schema::create($table, static function (Blueprint $t): void {
            $t->temporary();
            $t->string('record_id', 36)->primary();
            $t->string('partition_id', 36);
            $t->string('created_by', 36);
            $t->string('updated_by', 36)->nullable();
            $t->boolean('is_public')->default(false);
            $t->boolean('deleted')->default(false);
            foreach (['title', 'description', 'status', 'priority', 'due_date'] as $column) {
                $t->string($column)->nullable();
            }
            $t->timestamps();
        });
        $this->morphMap = Relation::morphMap();
        Relation::morphMap(['task' => InvestigationAIEmptyRecordStandInTask::class]);
        $taskId = (string) Str::uuid();
        DB::table($table)->insert([
            'record_id' => $taskId, 'partition_id' => $partition->record_id, 'created_by' => $owner->record_id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $node = InvestigationNode::create([
            'investigation_id' => $investigation->record_id, 'entity_type' => 'task', 'entity_id' => $taskId,
            'x' => 300, 'y' => 0, 'partition_id' => $partition->record_id,
        ]);

        $this->authenticateAs($owner, $partition->record_id)
            ->postJson("/api/investigations/{$investigation->record_id}/ai/summarize-node", ['node_id' => $node->record_id])
            ->assertStatus(200)
            ->assertExactJson([
                'value' => true,
                'result' => ['summary' => 'No content available to summarize.', 'keyPoints' => []],
                'code' => 200,
            ]);
    }
}

/** A task as the tasks module stores it, every text column empty. */
class InvestigationAIEmptyRecordStandInTask extends BaseEntity
{
    protected $table = 'inv_empty_standin_tasks';
}
