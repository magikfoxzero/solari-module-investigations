<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The records an applied mind map creates (POST /{id}/ai/apply-mindmap), by the AI node's type
 * (any case): a person (name split at its first space, a one-word name as both first and last
 * name, the description as notes), an organization (an entity of type organization), an event (its
 * dates), a place, a hypothesis (also for "idea"), a motive, an inventory object (also for
 * "object"), and a note for "concept", "note" and every other type (content and description as
 * title and text). A record that cannot be stored is logged as a warning with its type, title and
 * error and skipped; the map's other nodes are still made.
 */
class InvestigationMindMapRecordsTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> level, message, context */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->partition = IdentityPartition::create(['record_id' => 'inv-mmr-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-mmr-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invmmrowner',
            'email' => 'invmmrowner@example.com', 'password_hash' => 'password', 'is_active' => true,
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
            'record_id' => 'inv-mmr-investigation', 'title' => 'Case', 'case_number' => 'CASE-MMR-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        Log::listen(function (MessageLogged $message): void {
            $context = $message->context;
            unset($context['request_id']);
            $this->logged[] = [$message->level, $message->message, $context];
        });
    }

    #[Test]
    public function test_each_ai_node_type_becomes_its_kind_of_record_with_its_fields(): void
    {
        $response = $this->apply([
            ['id' => 'p1', 'content' => 'Ada King Lovelace', 'type' => 'Person', 'description' => 'mathematician'],
            ['id' => 'p2', 'content' => 'Plato', 'type' => 'person', 'description' => 'philosopher'],
            ['id' => 'o', 'content' => 'Harbour Trust', 'type' => 'organization', 'description' => 'owns the quay'],
            ['id' => 'e', 'content' => 'Night crossing', 'type' => 'event', 'description' => 'the ferry', 'startDate' => '2026-03-01', 'endDate' => '2026-03-02'],
            ['id' => 'pl', 'content' => 'Old Mill', 'type' => 'place', 'description' => 'by the river'],
            ['id' => 'h', 'content' => 'Smuggling ring', 'type' => 'hypothesis', 'description' => 'boats at night'],
            ['id' => 'i', 'content' => 'Insurance fraud', 'type' => 'idea', 'description' => 'the claim'],
            ['id' => 'm', 'content' => 'Revenge', 'type' => 'motive', 'description' => 'an old feud'],
            ['id' => 'ob', 'content' => 'Brass key', 'type' => 'object', 'description' => 'found at the mill'],
            ['id' => 'io', 'content' => 'Ledger', 'type' => 'inventory_object', 'description' => 'the harbour book'],
            ['id' => 'c', 'content' => 'Trust', 'type' => 'concept', 'description' => 'who trusts whom'],
            ['id' => 'n', 'content' => 'Tide table', 'type' => 'note', 'description' => 'high water at 2'],
            ['id' => 'w', 'content' => 'Revolver', 'type' => 'weapon', 'description' => 'a Webley'],
        ]);

        $response->assertStatus(200)->assertJsonPath('result.nodesCreated', 13);
        $types = [];
        foreach ((array) $response->json('result.nodes') as $node) {
            $types[$node['title']] = $node['entity_type'];
        }
        $this->assertSame([
            'Ada King Lovelace' => 'person', 'Plato' => 'person', 'Harbour Trust' => 'entity', 'Night crossing' => 'event',
            'Old Mill' => 'place', 'Smuggling ring' => 'hypothesis', 'Insurance fraud' => 'hypothesis', 'Revenge' => 'motive',
            'Brass key' => 'inventory_object', 'Ledger' => 'inventory_object', 'Trust' => 'note', 'Tide table' => 'note', 'Revolver' => 'note',
        ], $types);

        $this->assertSame([
            ['first_name' => 'Ada', 'last_name' => 'King Lovelace', 'notes' => 'mathematician'],
            ['first_name' => 'Plato', 'last_name' => 'Plato', 'notes' => 'philosopher'],
        ], $this->rows('people', ['first_name', 'last_name', 'notes'], 'first_name'));
        $this->assertSame([['name' => 'Harbour Trust', 'description' => 'owns the quay', 'entity_type' => 'organization']],
            $this->rows('entities', ['name', 'description', 'entity_type'], 'name'));
        $this->assertSame([['title' => 'Night crossing', 'description' => 'the ferry']], $this->rows('events', ['title', 'description'], 'title'));
        $this->assertSame([['name' => 'Old Mill', 'description' => 'by the river']], $this->rows('places', ['name', 'description'], 'name'));
        $this->assertSame([['name' => 'Insurance fraud', 'description' => 'the claim'], ['name' => 'Smuggling ring', 'description' => 'boats at night']],
            $this->rows('hypotheses', ['name', 'description'], 'name'));
        $this->assertSame([['name' => 'Revenge', 'description' => 'an old feud']], $this->rows('motives', ['name', 'description'], 'name'));
        $this->assertSame([['name' => 'Brass key', 'description' => 'found at the mill'], ['name' => 'Ledger', 'description' => 'the harbour book']],
            $this->rows('inventory_objects', ['name', 'description'], 'name'));
        $this->assertSame([
            ['title' => 'Revolver', 'content' => 'a Webley'], ['title' => 'Tide table', 'content' => 'high water at 2'], ['title' => 'Trust', 'content' => 'who trusts whom'],
        ], $this->rows('notes', ['title', 'content'], 'title'));
        $this->assertSame([], $this->warnings(), 'every record was stored');
    }

    #[Test]
    public function test_a_record_that_cannot_be_stored_is_logged_and_skipped_and_the_rest_is_made(): void
    {
        DB::connection()->beforeExecuting(static function (string $query): void {
            if (preg_match('/^insert into [`"]?people[`"]? /i', $query) === 1) {
                throw new \RuntimeException('people are read-only here (staged)');
            }
        });

        $response = $this->apply([
            ['id' => 'p', 'content' => 'Ada Lovelace', 'type' => 'person'],
            ['id' => 'n', 'content' => 'Tide table', 'type' => 'note'],
        ], [['fromId' => 'p', 'toId' => 'n']]);

        $response->assertStatus(200);
        $this->assertSame([1, 0], [$response->json('result.nodesCreated'), $response->json('result.connectionsCreated')]);
        $this->assertSame('note', $response->json('result.nodes.0.entity_type'));
        $this->assertSame(['Tide table'], DB::table('notes')->pluck('title')->all());
        $this->assertSame(0, DB::table('people')->count());
        $this->assertSame([['warning', 'Failed to create entity from AI node', [
            'type' => 'person', 'content' => 'Ada Lovelace', 'error' => 'people are read-only here (staged)',
        ]]], $this->warnings());
    }

    /**
     * @param  list<string>  $columns
     * @return list<array<string, mixed>> the table's rows this map made, ordered by $order
     */
    private function rows(string $table, array $columns, string $order): array
    {
        return DB::table($table)->where('source_record_id', $this->investigation->record_id)
            ->where('source_plugin', 'investigations-meta-app')->where('partition_id', $this->partition->record_id)
            ->where('created_by', $this->owner->record_id)->orderBy($order)->get($columns)
            ->map(static fn (object $row): array => (array) $row)->all();
    }

    /** @return list<array{0: string, 1: string, 2: array<string, mixed>}> */
    private function warnings(): array
    {
        return array_values(array_filter($this->logged, static fn (array $entry): bool => in_array($entry[0], ['warning', 'error'], true)));
    }

    /**
     * @param  list<array<string, string>>  $nodes
     * @param  list<array<string, string>>  $connections
     */
    private function apply(array $nodes, array $connections = []): TestResponse
    {
        return $this->authenticateAs($this->owner, $this->partition->record_id)
            ->postJson("/api/investigations/{$this->investigation->record_id}/ai/apply-mindmap", ['nodes' => $nodes, 'connections' => $connections]);
    }
}
