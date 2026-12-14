<?php

namespace Tests\Feature\API;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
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
 * A node's record, or the node itself, deleted while an AI request reads the canvas (another user's delete between
 * two reads of one request; staged here: the row is deleted at a given query). MUT-8 "Who can reach a method"
 * (2026-12-12): "the second lookup finds what the first found" is no invariant when a staged change reaches it.
 *  - the canvas summary checks the record is readable, then reads it again for its text: gone by then, the node's
 *    own label is sent (InvestigationAIController::nodeContentFor());
 *  - the suggestion analysis takes the visible nodes, then finds each node again for its record: a node gone by
 *    then is sent with no content, and the analysis answers (SuggestionAnalysisService::resolveNodeEntity()).
 * The AI is a Mockery double: no provider.
 */
class InvestigationRecordGoneMidRequestTest extends TestCase
{
    use RefreshDatabase;

    private const TABLE = 'inv_gone_records';

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    /** @var array<string, class-string> */
    private array $morphMap = [];

    /** @var array<string, array<int|string, mixed>> what each AI method was given */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-gone-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-gone-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invgoneowner',
            'email' => 'invgoneowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-gone-case', 'title' => 'Case', 'case_number' => 'CASE-GONE-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);

        $ai = \Mockery::mock(AIServiceInterface::class);
        $keep = function (string $method, array $result) {
            return function (array $given) use ($method, $result): array {
                $this->sent[$method] = $given;

                return $result;
            };
        };
        $ai->shouldReceive('summarizeInvestigation')->andReturnUsing($keep('summarizeInvestigation', [
            'overview' => 'o', 'totalNodes' => 1, 'totalConnections' => 0, 'mainThemes' => [], 'suggestions' => [],
        ]));
        $ai->shouldReceive('detectSemanticDuplicates')->andReturnUsing($keep('detectSemanticDuplicates', ['duplicates' => []]));
        $ai->shouldReceive('suggestMissingConnections')->andReturnUsing($keep('suggestMissingConnections', ['suggestions' => []]));
        $this->app->instance(AIServiceInterface::class, $ai);

        DB::statement(DB::getDriverName() === 'mysql' ? 'drop temporary table if exists `'.self::TABLE.'`' : 'drop table if exists "'.self::TABLE.'"');
        Schema::create(self::TABLE, static function (Blueprint $t): void {
            $t->temporary();
            $t->string('record_id', 36)->primary();
            $t->string('partition_id', 36);
            $t->string('created_by', 36);
            $t->string('updated_by', 36)->nullable();
            $t->boolean('is_public')->default(false);
            $t->boolean('deleted')->default(false);
            $t->string('title')->nullable();
            $t->timestamps();
        });
        $this->morphMap = Relation::morphMap();
        Relation::morphMap(['inv_gone_record' => InvestigationGoneRecord::class]);
    }

    protected function tearDown(): void
    {
        Relation::morphMap($this->morphMap, false);
        parent::tearDown();
    }

    private function node(string $title, ?string $label = null): InvestigationNode
    {
        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert(['record_id' => $id, 'partition_id' => $this->partition->record_id,
            'created_by' => $this->owner->record_id, 'title' => $title, 'created_at' => now(), 'updated_at' => now()]);

        return InvestigationNode::create([
            'investigation_id' => $this->investigation->record_id, 'entity_type' => 'inv_gone_record', 'entity_id' => $id,
            'label_override' => $label, 'x' => 0, 'y' => 0, 'partition_id' => $this->partition->record_id,
        ]);
    }

    /** @return array<string, string> node id => the content the AI got */
    private static function contentById(array $entities): array
    {
        $content = [];
        foreach ($entities as $entity) {
            $content[(string) $entity['id']] = (string) $entity['content'];
        }

        return $content;
    }

    #[Test]
    public function test_a_record_gone_after_the_access_check_sends_the_nodes_own_label(): void
    {
        $node = $this->node('Harbour ledger', 'Ledger (label)');
        // the first read of the record (the access check) finds it; it is deleted right after
        $deleted = false;
        DB::listen(function (QueryExecuted $query) use (&$deleted): void {
            if (! $deleted && str_contains($query->sql, self::TABLE) && stripos(ltrim($query->sql), 'select') === 0) {
                $deleted = true;
                DB::table(self::TABLE)->delete();
            }
        });

        $this->authenticateAs($this->owner, $this->partition->record_id)
            ->postJson("/api/investigations/{$this->investigation->record_id}/ai/summarize")
            ->assertStatus(200);

        $this->assertTrue($deleted, 'the record was read, then deleted');
        $this->assertSame([$node->record_id => 'Ledger (label)'], self::contentById($this->sent['summarizeInvestigation'] ?? []));
    }

    #[Test]
    public function test_a_node_gone_before_its_record_is_read_is_sent_without_content(): void
    {
        $kept = $this->node('Harbour ledger');
        $gone = $this->node('Pier 4 photo');
        // the node is deleted just before the analysis finds it again by its id for its record
        $deleted = false;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings, Connection $connection) use (&$deleted, $gone): void {
            $plain = str_replace(['`', '"'], '', $sql);
            if (! $deleted && str_contains($plain, 'from investigation_nodes where investigation_nodes.record_id = ?')
                && ($bindings[0] ?? null) === $gone->record_id) {
                $deleted = true;
                $connection->table('investigation_nodes')->where('record_id', $gone->record_id)->delete();
            }
        });

        $this->authenticateAs($this->owner, $this->partition->record_id)
            ->postJson("/api/investigations/{$this->investigation->record_id}/ai/analyze-suggestions")
            ->assertStatus(200)
            ->assertJsonPath('value', true);

        $this->assertTrue($deleted, 'the node was found by its id after the canvas was read');
        $sent = self::contentById($this->sent['detectSemanticDuplicates'] ?? []);
        $this->assertSame('', $sent[$gone->record_id] ?? null, 'the gone node: no content');
        $this->assertNotSame('', $sent[$kept->record_id] ?? '', 'the other node: its record');
    }
}

/** A linkable record with a title. */
class InvestigationGoneRecord extends BaseEntity
{
    protected $table = 'inv_gone_records';
}
