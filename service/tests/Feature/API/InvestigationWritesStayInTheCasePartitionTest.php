<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use NewSolari\AIService\Contracts\AIServiceInterface;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Everything a case's canvas gets is stored in the case's partition, whoever adds it. Only a system
 * user can work outside their home partition (AuthenticationMiddleware refuses it to anyone else):
 * here one whose home is $home works on a case of $work. The AI mind map stored its records, nodes
 * and connections, and an accepted connection suggestion its connection, in the caller's HOME
 * partition: text of the case lay where the home partition's admins read it, the case named records
 * nobody in its partition can open, and neither a second run of the map nor the case's deletion found
 * them (REVIEW-HOME M1, 2026-12-22). The AI is a Mockery double: no provider is called.
 */
class InvestigationWritesStayInTheCasePartitionTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = 'inv-wcp-home';

    private const WORK = 'inv-wcp-work';

    /** the kinds of record a mind map makes, and their tables */
    private const KINDS = ['person', 'place', 'organization', 'event', 'hypothesis', 'motive', 'object', 'note'];

    private const RECORD_TABLES = ['people', 'places', 'entities', 'events', 'hypotheses', 'motives', 'inventory_objects', 'notes'];

    private const DRAWING = ['tool' => 'pencil', 'points' => [['x' => 0, 'y' => 0], ['x' => 10, 'y' => 10]]];

    private IdentityUser $system;

    private Investigation $case;

    /** @var list<string> every text the AI was given, as JSON */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        foreach ([self::HOME, self::WORK] as $id) {
            IdentityPartition::create(['record_id' => $id, 'name' => $id, 'description' => 't']);
        }
        $this->system = IdentityUser::create([
            'record_id' => 'inv-wcp-system', 'partition_id' => self::HOME, 'username' => 'invwcpsystem',
            'email' => 'invwcpsystem@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->system->setSystemUser(true);
        $this->case = Investigation::create([
            'record_id' => 'inv-wcp-case', 'title' => 'Case of the other partition', 'case_number' => 'CASE-WCP-001',
            'partition_id' => self::WORK, 'created_by' => $this->system->record_id, 'is_public' => false,
        ]);

        $ai = \Mockery::mock(AIServiceInterface::class);
        foreach ([
            'summarizeText' => ['summary' => 's', 'keyPoints' => []],
            'summarizeInvestigation' => ['overview' => 'o', 'totalNodes' => 0, 'totalConnections' => 0, 'mainThemes' => [], 'suggestions' => []],
            'analyzeCorrelations' => ['correlations' => []],
            'detectSemanticDuplicates' => ['duplicates' => []],
            'suggestMissingConnections' => ['suggestions' => []],
        ] as $method => $answer) {
            $ai->shouldReceive($method)->andReturnUsing(function (mixed ...$given) use ($answer): array {
                $this->sent[] = json_encode($given, JSON_THROW_ON_ERROR);

                return $answer;
            });
        }
        $this->app->instance(AIServiceInterface::class, $ai);
    }

    #[Test]
    public function test_an_applied_mind_map_stores_every_kind_of_record_its_nodes_and_its_connections_in_the_cases_partition(): void
    {
        $this->applyMap()->assertOk()->assertJsonPath('result.nodesCreated', 8)->assertJsonPath('result.connectionsCreated', 7);

        foreach (self::RECORD_TABLES as $table) {
            $this->assertSame([self::WORK], $this->partitionsIn($table), "{$table}: the map's one record");
        }
        $this->assertSame(array_fill(0, 8, self::WORK), $this->partitionsIn('investigation_nodes'));
        $this->assertSame(array_fill(0, 7, self::WORK), $this->partitionsIn('investigation_connections'));

        // so the case opens in its partition with every node's record
        $nodes = (array) $this->api('get', '')->assertOk()->json('result.investigation.nodes');
        $this->assertSame(array_fill(0, 8, 'full'), array_column($nodes, 'display_mode'));
    }

    /** (No organization here: it is matched by its full name, "<name> (Organization)", whoever applies the map.) */
    #[Test]
    public function test_the_same_map_applied_again_finds_what_the_first_run_made(): void
    {
        $kinds = array_values(array_diff(self::KINDS, ['organization']));
        $this->applyMap($kinds)->assertOk()->assertJsonPath('result.nodesCreated', 7);
        $this->applyMap($kinds)->assertOk()
            ->assertJsonPath('result.nodes', [])->assertJsonPath('result.nodesReused', 7)
            ->assertJsonPath('result.connectionsCreated', 0)->assertJsonPath('result.connectionsSkipped', 6);
    }

    #[Test]
    public function test_the_cases_deletion_finds_the_records_its_map_made(): void
    {
        $this->applyMap()->assertOk();
        $this->api('delete', '?delete_records=1')->assertOk()
            ->assertJsonPath('result.records_deleted', 8)->assertJsonPath('result.records_kept', 0);

        foreach (self::RECORD_TABLES as $table) {
            $this->assertSame(0, DB::table($table)->where('deleted', false)->count(), "{$table}: left behind by the case");
        }
    }

    #[Test]
    public function test_an_accepted_connection_suggestion_is_stored_in_the_cases_partition(): void
    {
        [$from, $to] = [$this->node(self::WORK, 'Ferry'), $this->node(self::WORK, 'Harbour')];

        $this->api('post', '/ai/accept-connection', ['fromNodeId' => $from->record_id, 'toNodeId' => $to->record_id])
            ->assertOk()->assertJsonPath('result.connection.partition_id', self::WORK);

        $this->assertSame([self::WORK], $this->partitionsIn('investigation_connections'));
    }

    #[Test]
    public function test_every_other_write_to_the_canvas_is_stored_in_the_cases_partition(): void
    {
        [$first, $second, $third] = array_map(fn (string $title): string => $this->event(self::WORK, $title)->record_id, ['One', 'Two', 'Three']);

        $added = $this->api('post', '/nodes', ['entity_type' => 'event', 'entity_id' => $first])->assertStatus(201)->json('result.node.record_id');
        $bulk = $this->api('post', '/nodes/bulk', ['entities' => [
            ['entity_type' => 'event', 'entity_id' => $second], ['entity_type' => 'event', 'entity_id' => $third],
        ]])->assertStatus(201)->assertJsonPath('result.created_count', 2)->json('result.nodes.0.record_id');
        $this->api('post', '/connections', ['from_node_id' => $added, 'to_node_id' => $bulk])->assertStatus(201);
        $this->api('post', '/drawings', self::DRAWING)->assertStatus(201);
        $this->api('put', '/drawings/batch', ['drawings' => [self::DRAWING]])->assertOk();

        $this->assertSame(array_fill(0, 3, self::WORK), $this->partitionsIn('investigation_nodes'));
        $this->assertSame([self::WORK], $this->partitionsIn('investigation_connections'));
        $this->assertSame([self::WORK, self::WORK], $this->partitionsIn('investigation_drawings'));
    }

    /**
     * The other direction: what the AI is told about a case. A node may name a record of another
     * partition (the map above left such nodes); its text stays out of every prompt.
     */
    #[Test]
    public function test_no_ai_tool_sends_a_record_of_another_partition(): void
    {
        $here = $this->node(self::WORK, 'Ferry of the case');
        $other = $this->node(self::WORK, 'Harbour of the case');
        $foreign = $this->node(self::HOME, 'Payroll of the home partition');

        $this->api('post', '/ai/summarize-node', ['node_id' => $foreign->record_id])->assertNotFound();
        $this->assertSame([], $this->sent);

        $this->api('post', '/ai/summarize-node', ['node_id' => $here->record_id])->assertOk();
        $this->api('post', '/ai/summarize')->assertOk();
        $this->api('post', '/ai/correlations')->assertOk();
        $this->api('post', '/ai/analyze-suggestions')->assertOk();

        $this->assertCount(5, $this->sent, 'one call each, two for the suggestions');
        foreach ($this->sent as $prompt) {
            $this->assertStringContainsString('Ferry of the case', $prompt);
            $this->assertStringNotContainsString('Payroll', $prompt);
        }
        $this->assertStringContainsString($other->record_id, $this->sent[1], 'the canvas summary names the nodes');
    }

    /**
     * A map with one node of each kind, connected in a row.
     *
     * @param  list<string>  $kinds
     */
    private function applyMap(array $kinds = self::KINDS): TestResponse
    {
        $nodes = [];
        foreach ($kinds as $i => $type) {
            $nodes[] = ['id' => "n{$i}", 'content' => "Secret {$type}", 'type' => $type, 'description' => "text of the case, {$type}"];
        }
        $connections = array_map(static fn (int $i): array => ['fromId' => "n{$i}", 'toId' => 'n'.($i + 1), 'label' => 'then'], range(0, count($kinds) - 2));

        return $this->api('post', '/ai/apply-mindmap', ['nodes' => $nodes, 'connections' => $connections]);
    }

    /** @param  array<string, mixed>  $data */
    private function api(string $method, string $path, array $data = []): TestResponse
    {
        return $this->authenticateAs($this->system, self::WORK)
            ->json($method, "/api/investigations/{$this->case->record_id}{$path}", $data);
    }

    private function event(string $partition, string $title): Event
    {
        return Event::create([
            'title' => $title, 'start_date' => '2026-03-14', 'end_date' => '2026-03-14',
            'partition_id' => $partition, 'created_by' => $this->system->record_id, 'is_public' => false,
        ]);
    }

    private function node(string $recordPartition, string $title): InvestigationNode
    {
        return InvestigationNode::create([
            'investigation_id' => $this->case->record_id, 'entity_type' => 'event', 'entity_id' => $this->event($recordPartition, $title)->record_id,
            'x' => 0, 'y' => 0, 'partition_id' => self::WORK,
        ]);
    }

    /** @return list<mixed> the partition of each row of $table */
    private function partitionsIn(string $table): array
    {
        return array_values(DB::table($table)->pluck('partition_id')->all());
    }
}
