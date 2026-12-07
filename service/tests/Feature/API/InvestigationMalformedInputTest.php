<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use NewSolari\AIService\Contracts\AIServiceInterface;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use Tests\TestCase;

/**
 * Client input of the wrong shape is the client's error (422, or the entry skipped where the
 * endpoint skips bad entries), never a 500. Each of these was a 500 (reproduced 2026-11-29,
 * found while taking investigations to PHPStan level 10):
 *  - GET /investigations?search= (null after ConvertEmptyStringsToNull) or ?search[]=x reached
 *    applySearchFilter(string): a TypeError;
 *  - POST /nodes with an entity_id array reached resolveEntity(string, string): a TypeError;
 *  - re-adding a removed node took x/y/width/height unchecked: an array failed at the UPDATE,
 *    a null violated the NOT NULL column;
 *  - POST /nodes/bulk with an entity_id array reached hasEntity(string, string): a TypeError
 *    that failed the whole batch;
 *  - PUT /nodes/positions with a node_id array: "Array to string conversion" in a (string) cast;
 *  - GET /timeline?start_date[]=x reached filterByDateRange(?string), ?start_date=abc
 *    Carbon::parse() there;
 *  - POST /layout with layout_type null or an array reached isValidLayoutType(string);
 *  - POST /ai/generate with an empty detail_level (a form's empty field) passed null to
 *    generateMindMap(string).
 */
class InvestigationMalformedInputTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    private Event $event;

    /** @var list<string> the detail levels the AI service was asked for */
    private array $detailLevels = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'inv-malformed-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-malformed-owner',
            'partition_id' => $this->partition->record_id,
            'username' => 'invmalformedowner',
            'email' => 'invmalformedowner@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        foreach (['read', 'update'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(),
                'name' => "investigations.{$action}",
                'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}",
                'permission_type' => 'action',
                'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id,
                'created_by' => 'system',
                'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-malformed-investigation',
            'title' => 'Case',
            'case_number' => 'CASE-MALFORMED-001',
            'partition_id' => $this->partition->record_id,
            'created_by' => $this->owner->record_id,
            'is_public' => false,
        ]);
        $this->event = Event::create([
            'title' => 'Harbour meeting',
            'start_date' => '2026-03-14',
            'end_date' => '2026-03-14',
            'partition_id' => $this->partition->record_id,
            'created_by' => $this->owner->record_id,
            'is_public' => false,
        ]);

        $ai = \Mockery::mock(AIServiceInterface::class);
        $ai->shouldReceive('generateMindMap')->andReturnUsing(function (UploadedFile $file, string $detailLevel) {
            $this->detailLevels[] = $detailLevel;

            return ['nodes' => [], 'connections' => []];
        });
        $this->app->instance(AIServiceInterface::class, $ai);
    }

    /**
     * The list's and search's per_page and the export's limit by core's rule (NewSolari\Core\
     * Support\Pagination; their own maximums, 100 and 500/5000, as before), which replaced the
     * controller's perPage() and the export's read: `nullable|integer|min:1` took a JSON true as 1
     * and 5.0 as 5, and without bail handed "\f5" (a caller without TrimStrings) to Brick\Math in
     * min:1, a NumberFormatException: a 500.
     */
    public function test_a_page_size_or_export_limit_is_a_positive_integer_only(): void
    {
        $this->owner->assignPermission(Permission::create([
            'record_id' => (string) Str::uuid(), 'name' => 'investigations.export', 'display_name' => 'Investigations export',
            'description' => 'investigations.export', 'permission_type' => 'action', 'entity_type' => 'investigations',
            'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
        ]));
        $cases = [['/api/investigations?', 'per_page'], ['/api/investigations/search?q=Case&', 'per_page'], ['/api/investigations/export?', 'limit']];

        $this->api()->getJson('/api/investigations?per_page=5')->assertOk()->assertJsonPath('result.pagination.per_page', 5);
        $this->api()->getJson('/api/investigations/search?q=Case&per_page=5')->assertOk()->assertJsonPath('result.pagination.per_page', 5);
        $this->api()->getJson('/api/investigations/export?limit=5')->assertOk()->assertJsonPath('result.limit', 5);
        $this->api()->getJson('/api/investigations/export?limit=99999')->assertOk()->assertJsonPath('result.limit', 5000);
        foreach ($cases as [$url, $field]) {
            $this->api()->json('GET', $url, [$field => true])->assertStatus(422);
            $this->api()->json('GET', $url, [$field => 5.0], [], JSON_PRESERVE_ZERO_FRACTION)->assertStatus(422);
            $this->api()->getJson("{$url}{$field}=5.0")->assertStatus(422);
        }
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\TrimStrings::class);
        foreach ($cases as [$url, $field]) {
            $this->api()->getJson("{$url}{$field}=%0C5")->assertStatus(422);
        }
    }

    private function api(): self
    {
        $this->flushHeaders();

        return $this->authenticateAs($this->owner, $this->partition->record_id);
    }

    private function url(string $path = ''): string
    {
        return "/api/investigations/{$this->investigation->record_id}{$path}";
    }

    private function eventNode(): InvestigationNode
    {
        return InvestigationNode::create([
            'investigation_id' => $this->investigation->record_id,
            'entity_type' => 'event',
            'entity_id' => $this->event->record_id,
            'x' => 10,
            'y' => 20,
            'partition_id' => $this->partition->record_id,
        ]);
    }

    public function test_a_list_search_that_is_empty_or_not_text_is_no_500(): void
    {
        $response = $this->api()->getJson('/api/investigations?search=');
        $this->assertSame(200, $response->status(), 'empty search: '.$response->getContent());
        $this->assertSame([$this->investigation->record_id], array_column($response->json('result.investigations'), 'record_id'));

        $response = $this->api()->getJson('/api/investigations?search[]=Case');
        $this->assertSame(422, $response->status(), 'search[]: '.$response->getContent());
        $this->assertArrayHasKey('search', $response->json('errors') ?? []);
    }

    public function test_a_node_whose_entity_id_is_not_text_is_refused(): void
    {
        $response = $this->api()->postJson($this->url('/nodes'), ['entity_type' => 'event', 'entity_id' => [$this->event->record_id]]);

        $this->assertSame(422, $response->status(), $response->getContent());
        $this->assertSame(0, InvestigationNode::where('investigation_id', $this->investigation->record_id)->count());
    }

    public function test_re_adding_a_removed_node_checks_its_position(): void
    {
        $node = $this->eventNode();
        $this->api()->deleteJson($this->url("/nodes/{$node->record_id}"))->assertOk();

        $response = $this->api()->postJson($this->url('/nodes'), ['entity_type' => 'event', 'entity_id' => $this->event->record_id, 'x' => ['a']]);
        $this->assertSame(422, $response->status(), 'x array: '.$response->getContent());
        $this->assertArrayHasKey('x', $response->json('errors') ?? []);

        // a null keeps the stored position (it violated the NOT NULL column)
        $response = $this->api()->postJson($this->url('/nodes'), ['entity_type' => 'event', 'entity_id' => $this->event->record_id, 'x' => null, 'y' => 75]);
        $this->assertSame(201, $response->status(), 'x null: '.$response->getContent());
        $restored = $node->fresh();
        $this->assertFalse($restored->deleted);
        $this->assertEquals(10, $restored->x);
        $this->assertEquals(75, $restored->y);
    }

    public function test_bulk_add_skips_an_entity_whose_id_is_not_text(): void
    {
        $response = $this->api()->postJson($this->url('/nodes/bulk'), ['entities' => [
            ['entity_type' => 'event', 'entity_id' => ['not-an-id']],
            ['entity_type' => 'event', 'entity_id' => $this->event->record_id],
        ]]);

        $this->assertSame(201, $response->status(), $response->getContent());
        $this->assertSame(1, $response->json('result.created_count'));
        $this->assertSame([0], array_column($response->json('result.skipped'), 'index'));
    }

    /**
     * Not a 500 (the "Array to string conversion" of the (string) cast). Since D-15 (2026-12-06)
     * the entry is refused with the batch (422 naming it, nothing moved) instead of skipped:
     * InvestigationCanvasBoundsTest::test_the_positions_batch_refuses_a_malformed_entry.
     */
    public function test_node_positions_refuse_an_entry_whose_node_id_is_not_text(): void
    {
        $node = $this->eventNode();
        $before = [$node->fresh()->x, $node->fresh()->y];

        $response = $this->api()->putJson($this->url('/nodes/positions'), ['positions' => [
            ['node_id' => [$node->record_id], 'x' => 1, 'y' => 2],
            ['node_id' => $node->record_id, 'x' => 300, 'y' => 400],
        ]]);

        $this->assertSame(422, $response->status(), $response->getContent());
        $response->assertJsonValidationErrors(['positions.0.node_id']);
        $this->assertEquals($before, [$node->fresh()->x, $node->fresh()->y]);
    }

    public function test_timeline_dates_that_are_not_dates_are_refused(): void
    {
        foreach (['start_date[]=2026-01-01', 'start_date=not-a-date', 'end_date[]=x'] as $query) {
            $response = $this->api()->getJson($this->url("/timeline?{$query}"));
            $this->assertSame(422, $response->status(), "{$query}: ".$response->getContent());
        }

        $this->api()->getJson($this->url('/timeline?start_date=2026-01-01&end_date=2026-12-31'))->assertOk();
    }

    public function test_a_layout_type_that_is_null_is_the_grid_and_one_that_is_not_text_is_refused(): void
    {
        $this->eventNode();

        $response = $this->api()->postJson($this->url('/layout'), ['layout_type' => null]);
        $this->assertSame(200, $response->status(), 'null: '.$response->getContent());
        $this->assertSame('grid', $response->json('result.layout.layout_type'));

        $response = $this->api()->postJson($this->url('/layout'), ['layout_type' => ['grid']]);
        $this->assertSame(422, $response->status(), 'array: '.$response->getContent());
        $this->assertArrayHasKey('layout_type', $response->json('errors') ?? []);
    }

    public function test_a_mind_map_with_an_empty_detail_level_is_standard(): void
    {
        $response = $this->api()->post($this->url('/ai/generate'), [
            'file' => UploadedFile::fake()->createWithContent('notes.txt', "the harbour meeting\n"),
            'detail_level' => '',
        ], ['Accept' => 'application/json']);

        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertSame(['standard'], $this->detailLevels);
    }
}
