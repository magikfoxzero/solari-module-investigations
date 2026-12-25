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
use NewSolari\Investigations\InvestigationsPlugin;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Records a node can link, beyond the columns the installed modules' tables guarantee (MUT-8 "Who can reach a
 * method", 2026-12-12: a stand-in record or a direct call reaches what "every record has ..." arguments called
 * unreachable). Stand-ins are models with a type key of their own in the morph map, over temporary tables (MySQL
 * creates and drops those without committing the test's transaction). The AI is a Mockery double: no provider.
 *  - a person with a first name and no last name sends no "Full Name" line;
 *  - a record with both a title and a name is matched by an applied mind map under its title (full name, then
 *    title, then name);
 *  - InvestigationsPlugin::getInvestigationsQuery() loads the nodes and the connections only when asked.
 */
class InvestigationStandInRecordsTest extends TestCase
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
        $this->partition = IdentityPartition::create(['record_id' => 'inv-standin-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-standin-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invstandinowner',
            'email' => 'invstandinowner@example.com', 'password_hash' => 'password', 'is_active' => true,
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
            'record_id' => 'inv-standin-case', 'title' => 'Case', 'case_number' => 'CASE-STANDIN-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        $ai = \Mockery::mock(AIServiceInterface::class);
        $ai->shouldReceive('summarizeText')->andReturnUsing(function (string $text): array {
            $this->sent[] = $text;

            return ['summary' => 's', 'keyPoints' => []];
        });
        $this->app->instance(AIServiceInterface::class, $ai);

        foreach (['inv_standin_people' => ['first_name', 'last_name', 'notes'], 'inv_standin_named' => ['title', 'name']] as $table => $columns) {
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
        Relation::morphMap(['inv_standin_person' => InvestigationStandInPerson::class, 'inv_standin_named' => InvestigationStandInNamed::class]);
    }

    protected function tearDown(): void
    {
        Relation::morphMap($this->morphMap, false);
        parent::tearDown();
    }

    /** @param array<string, mixed> $values */
    private function node(string $type, string $table, array $values, array $node = []): InvestigationNode
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert(['record_id' => $id, 'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id,
            'created_at' => now(), 'updated_at' => now()] + $values);

        return InvestigationNode::create($node + [
            'investigation_id' => $this->investigation->record_id, 'entity_type' => $type, 'entity_id' => $id,
            'x' => 0, 'y' => 0, 'partition_id' => $this->partition->record_id,
        ]);
    }

    #[Test]
    public function test_a_person_without_a_last_name_sends_no_full_name(): void
    {
        // the 'person' case of extractEntityContent() reads the type the node names: a stand-in under 'person'
        Relation::morphMap(['person' => InvestigationStandInPerson::class]);
        $node = $this->node('person', 'inv_standin_people', ['first_name' => 'Ada', 'last_name' => null, 'notes' => 'mathematician']);

        $this->authenticateAs($this->owner, $this->partition->record_id)
            ->postJson("/api/investigations/{$this->investigation->record_id}/ai/summarize-node", ['node_id' => $node->record_id])
            ->assertStatus(200);

        $this->assertSame(['Notes: mathematician'], $this->sent);
    }

    #[Test]
    public function test_a_mind_map_matches_a_record_with_a_title_and_a_name_by_its_title(): void
    {
        $node = $this->node('inv_standin_named', 'inv_standin_named', ['title' => 'Ledger', 'name' => 'Old ledger']);

        $response = $this->authenticateAs($this->owner, $this->partition->record_id)
            ->postJson("/api/investigations/{$this->investigation->record_id}/ai/apply-mindmap", ['nodes' => [
                ['id' => 'l', 'content' => 'Ledger', 'type' => 'note'],
            ]]);

        $response->assertStatus(200);
        $this->assertSame([['id' => $node->record_id, 'title' => 'Ledger', 'reused' => true]], $response->json('result.reusedNodes'));
        $this->assertSame(0, $response->json('result.nodesCreated'));
    }

    #[Test]
    public function test_the_investigations_query_loads_the_canvas_only_when_asked(): void
    {
        $plugin = new InvestigationsPlugin;

        $this->assertSame([], array_keys($plugin->getInvestigationsQuery($this->owner)->getEagerLoads()));
        $this->assertSame(['nodes', 'connections'], array_keys($plugin->getInvestigationsQuery($this->owner, [], true)->getEagerLoads()));
    }
}

/** A person with only the name columns, both nullable. */
class InvestigationStandInPerson extends BaseEntity
{
    protected $table = 'inv_standin_people';
}

/** A record with both a title and a name. */
class InvestigationStandInNamed extends BaseEntity
{
    protected $table = 'inv_standin_named';
}
