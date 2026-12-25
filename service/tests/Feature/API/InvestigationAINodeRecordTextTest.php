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
use NewSolari\Events\Models\Event;
use NewSolari\Hypotheses\Models\Hypothesis;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use NewSolari\Notes\Models\Note;
use NewSolari\People\Models\Person;
use NewSolari\Places\Models\Place;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The text a node's summary sends the AI (POST /{id}/ai/summarize-node): "<Label>: <value>" for each
 * field its record has, one per line - name, title, description, content and notes for every kind
 * of record, then the kind's own: a person's full name; a place's address, city, state, postal code
 * and country; an event's start and end dates and location; a hypothesis's status; a task's status,
 * priority and due date; a file's name and type. Tasks and files are
 * records of modules this service does not install (webos has them): they are stand-in models with
 * the real tables' columns, registered under the type keys as those modules register theirs. A file
 * has no name or title: an applied mind map matches its node by the node's label. The AI is a
 * Mockery double that keeps the text: no provider is called.
 */
class InvestigationAINodeRecordTextTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    /** @var array<string, class-string> */
    private array $morphMap = [];

    /** @var list<string> what summarizeText was given, call by call */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-aint-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-aint-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invaintowner',
            'email' => 'invaintowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->mayCreateRecords($this->owner);
        $this->investigation = Investigation::create([
            'record_id' => 'inv-aint-investigation', 'title' => 'Case', 'case_number' => 'CASE-AINT-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);

        $ai = \Mockery::mock(AIServiceInterface::class);
        $ai->shouldReceive('summarizeText')->andReturnUsing(function (string $text): array {
            $this->sent[] = $text;

            return ['summary' => 's', 'keyPoints' => []];
        });
        $this->app->instance(AIServiceInterface::class, $ai);

        // the tasks and files modules' tables (their columns the summary reads) and type keys: as
        // temporary tables, which MySQL creates and drops without committing the test's transaction
        // (a CREATE TABLE would commit it, and this test's rows would stay for the next tests)
        foreach (['inv_standin_tasks' => ['title', 'description', 'status', 'priority', 'due_date'], 'inv_standin_files' => ['description', 'file_type', 'original_filename']] as $table => $columns) {
            DB::statement(DB::getDriverName() === 'mysql' ? "drop temporary table if exists `{$table}`" : "drop table if exists \"{$table}\"");
            Schema::create($table, static function (Blueprint $t) use ($columns): void {
                $t->temporary();
                $t->string('record_id', 36)->primary();
                $t->string('partition_id', 36);
                $t->string('created_by', 36);
                $t->string('updated_by', 36)->nullable();
                $t->boolean('is_public')->default(false);
                $t->boolean('deleted')->default(false);
                foreach ($columns as $column) {
                    $t->string($column)->nullable();
                }
                $t->timestamps();
            });
        }
        $this->morphMap = Relation::morphMap();
        Relation::morphMap(['task' => InvestigationAINodeRecordTextStandInTask::class, 'file' => InvestigationAINodeRecordTextStandInFile::class]);
    }

    protected function tearDown(): void
    {
        Relation::morphMap($this->morphMap, false);
        parent::tearDown();
    }

    #[Test]
    public function test_each_kind_of_record_sends_its_fields_with_their_labels(): void
    {
        $owned = ['partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false];
        $records = [
            'event' => [Event::create($owned + [
                'title' => 'Harbour meeting', 'description' => 'talk about boats', 'location' => 'Pier 4', 'notes' => 'bring the ledger',
                'start_date' => '2026-03-14', 'start_time' => '09:30:00', 'end_date' => '2026-03-14', 'end_time' => '17:00:00',
            ]), "Title: Harbour meeting\nDescription: talk about boats\nNotes: bring the ledger\n"
                ."Start date: 2026-03-14\nStart time: 09:30:00\nEnd date: 2026-03-14\nEnd time: 17:00:00\nLocation: Pier 4"],
            'person' => [Person::create($owned + ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'title' => 'Countess', 'notes' => 'mathematician']),
                "Title: Countess\nNotes: mathematician\nFull Name: Ada Lovelace"],
            'place' => [Place::create($owned + ['name' => 'Old Mill', 'description' => 'by the river', 'city' => 'Millbrook']),
                "Name: Old Mill\nDescription: by the river\nCity: Millbrook"],
            'note' => [Note::create($owned + ['title' => 'Tide table', 'content' => 'high water at 2']), "Title: Tide table\nContent: high water at 2"],
            'hypothesis' => [Hypothesis::create($owned + ['name' => 'Smuggling ring', 'description' => 'boats at night', 'status' => 'testing']),
                "Name: Smuggling ring\nDescription: boats at night\nStatus: testing"],
            'task' => [$this->standIn(InvestigationAINodeRecordTextStandInTask::class, $owned + [
                'title' => 'File the report', 'description' => 'by Friday', 'status' => 'todo', 'priority' => 'high', 'due_date' => '2026-04-01',
            ]), "Title: File the report\nDescription: by Friday\nStatus: todo\nPriority: high\nDue: 2026-04-01"],
            'file' => [$this->standIn(InvestigationAINodeRecordTextStandInFile::class, $owned + [
                'description' => 'scan of the ledger', 'file_type' => 'document', 'original_filename' => 'ledger.pdf',
            ]), "Description: scan of the ledger\nFile: ledger.pdf\nType: document"],
        ];

        $x = 0;
        foreach ($records as $type => [$record, $text]) {
            $node = InvestigationNode::create([
                'investigation_id' => $this->investigation->record_id, 'entity_type' => $type, 'entity_id' => $record->getKey(),
                'x' => $x += 300, 'y' => 0, 'partition_id' => $this->partition->record_id,
            ]);
            $this->sent = [];

            $this->authenticateAs($this->owner, $this->partition->record_id)
                ->postJson("/api/investigations/{$this->investigation->record_id}/ai/summarize-node", ['node_id' => $node->record_id])
                ->assertStatus(200)->assertJsonPath('result.summary', 's');

            $this->assertSame([$text], $this->sent, $type);
        }
    }

    #[Test]
    public function test_an_applied_mind_map_matches_a_node_without_a_titled_record_by_its_label(): void
    {
        // a file has no full name, title or name: the canvas shows its node's label, and a mind map
        // node of that title is that node
        $file = $this->standIn(InvestigationAINodeRecordTextStandInFile::class, [
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
            'description' => 'scan of the ledger', 'file_type' => 'document', 'original_filename' => 'ledger.pdf',
        ]);
        $node = InvestigationNode::create([
            'investigation_id' => $this->investigation->record_id, 'entity_type' => 'file', 'entity_id' => $file->getKey(),
            'x' => 0, 'y' => 0, 'partition_id' => $this->partition->record_id, 'label_override' => 'Ledger scan',
        ]);

        $response = $this->authenticateAs($this->owner, $this->partition->record_id)
            ->postJson("/api/investigations/{$this->investigation->record_id}/ai/apply-mindmap", ['nodes' => [
                ['id' => 'f', 'content' => 'Ledger scan', 'type' => 'note'],
            ]]);

        $response->assertStatus(200);
        $this->assertSame([['id' => $node->record_id, 'title' => 'Ledger scan', 'reused' => true]], $response->json('result.reusedNodes'));
        $this->assertSame(0, $response->json('result.nodesCreated'));
    }

    /**
     * @param  class-string<BaseEntity>  $class
     * @param  array<string, mixed>  $values
     */
    private function standIn(string $class, array $values): BaseEntity
    {
        $id = (string) Str::uuid();
        DB::table((new $class)->getTable())->insert(['record_id' => $id, 'created_at' => now(), 'updated_at' => now()] + $values);

        return $class::findOrFail($id);
    }
}

/** A task as the tasks module stores it (tasks: title, description, status, priority, due_date, a date cast). */
class InvestigationAINodeRecordTextStandInTask extends BaseEntity
{
    protected $table = 'inv_standin_tasks';

    protected $casts = ['due_date' => 'date'];
}

/** A file as the files module stores it (files: description, file_type, original_filename). */
class InvestigationAINodeRecordTextStandInFile extends BaseEntity
{
    protected $table = 'inv_standin_files';
}
