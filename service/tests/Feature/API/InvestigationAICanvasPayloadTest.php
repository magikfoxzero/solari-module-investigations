<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use NewSolari\AIService\Contracts\AIServiceInterface;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What the canvas summary and the correlation analysis send the AI besides the nodes' text: every
 * connection as from / to / relationship type ("related" when the connection has none), and for the
 * correlations each node's tags, its text tags only, as a list. An empty canvas is answered without
 * the AI. The AI is a Mockery double that keeps what it is given: no provider is called.
 */
class InvestigationAICanvasPayloadTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    /** @var array<string, array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}> AI method => [nodes, connections] */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-aipay-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-aipay-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invaipayowner',
            'email' => 'invaipayowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-aipay-investigation', 'title' => 'Case', 'case_number' => 'CASE-AIPAY-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);

        $ai = \Mockery::mock(AIServiceInterface::class);
        foreach (['summarizeInvestigation' => ['overview' => 'o'], 'analyzeCorrelations' => ['patterns' => []]] as $method => $answer) {
            $ai->shouldReceive($method)->andReturnUsing(function (array $nodes, array $connections) use ($method, $answer): array {
                $this->sent[$method] = [$nodes, $connections];

                return $answer;
            });
        }
        $this->app->instance(AIServiceInterface::class, $ai);
    }

    #[Test]
    public function test_an_empty_canvas_is_summarized_without_the_ai(): void
    {
        $response = $this->as()->postJson($this->url('summarize'));

        $response->assertStatus(200);
        $this->assertSame([
            'overview' => 'This investigation canvas is empty.',
            'totalNodes' => 0,
            'totalConnections' => 0,
            'mainThemes' => [],
            'suggestions' => ['Add entities to the canvas to begin your investigation.'],
        ], $response->json('result'));
        $this->assertSame([], $this->sent, 'the AI was not asked');
    }

    #[Test]
    public function test_the_summary_and_the_correlations_are_sent_every_connection_with_its_type(): void
    {
        [$a, $b, $c] = [$this->node('Alpha', 0, null), $this->node('Beta', 300, null), $this->node('Gamma', 600, null)];
        $this->connect($a, $b, 'employs');
        $this->connect($b, $c, null);
        $expected = [
            ['from' => $a->record_id, 'to' => $b->record_id, 'relationshipType' => 'employs'],
            ['from' => $b->record_id, 'to' => $c->record_id, 'relationshipType' => 'related'],
        ];

        $this->as()->postJson($this->url('summarize'))->assertStatus(200)->assertJsonPath('result', ['overview' => 'o']);
        $this->as()->postJson($this->url('correlations'))->assertStatus(200)->assertJsonPath('result', ['patterns' => []]);

        foreach (['summarizeInvestigation', 'analyzeCorrelations'] as $method) {
            $this->assertArrayHasKey($method, $this->sent, "{$method} was asked");
            $this->assertSame(self::byEnds($expected), self::byEnds($this->sent[$method][1]), $method);
        }
    }

    #[Test]
    public function test_the_correlations_are_sent_each_nodes_text_tags_as_a_list(): void
    {
        $tagged = $this->node('Alpha', 0, ['harbour', 7, 'night', ['nested']]);
        $untagged = $this->node('Beta', 300, null);

        $this->as()->postJson($this->url('correlations'))->assertStatus(200);

        $tags = [];
        foreach ($this->sent['analyzeCorrelations'][0] as $node) {
            $this->assertArrayHasKey('id', $node);
            $this->assertArrayHasKey('tags', $node);
            $tags[$node['id']] = $node['tags'];
        }
        // the nodes come in no promised order (MySQL returns them by key): compare by node id
        $expected = [$tagged->record_id => ['harbour', 'night'], $untagged->record_id => []];
        ksort($expected);
        ksort($tags);
        $this->assertSame($expected, $tags);
    }

    /** @param list<mixed>|null $tags */
    private function node(string $title, int $x, ?array $tags): InvestigationNode
    {
        $event = Event::create([
            'title' => $title, 'description' => "{$title} notes", 'start_date' => '2026-03-14', 'end_date' => '2026-03-14',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);

        return InvestigationNode::create([
            'investigation_id' => $this->investigation->record_id, 'entity_type' => 'event', 'entity_id' => $event->record_id,
            'x' => $x, 'y' => 0, 'partition_id' => $this->partition->record_id, 'tags' => $tags,
        ]);
    }

    private function connect(InvestigationNode $from, InvestigationNode $to, ?string $type): void
    {
        InvestigationConnection::create([
            'investigation_id' => $this->investigation->record_id, 'from_node_id' => $from->record_id, 'to_node_id' => $to->record_id,
            'relationship_type' => $type, 'partition_id' => $this->partition->record_id,
        ]);
        $this->assertSame($type, InvestigationConnection::where('from_node_id', $from->record_id)->value('relationship_type'), 'stored as given');
    }

    /**
     * @param  list<array<string, mixed>>  $connections
     * @return list<array<string, mixed>> in a fixed order (the query has none)
     */
    private static function byEnds(array $connections): array
    {
        usort($connections, static fn (array $x, array $y): int => strcmp(json_encode($x) ?: '', json_encode($y) ?: ''));

        return $connections;
    }

    private function url(string $tool): string
    {
        return "/api/investigations/{$this->investigation->record_id}/ai/{$tool}";
    }

    private function as(): static
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }
}
