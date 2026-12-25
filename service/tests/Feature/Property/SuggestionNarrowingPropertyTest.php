<?php

namespace Tests\Feature\Property;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
use Tests\Feature\Property\Support\FuzzedSuggestionAI;
use Tests\TestCase;
use Tests\Unit\Property\Support\SeededRandom;

/**
 * AI suggestion narrowing (INVS-04): whatever the AI answers (FuzzedSuggestionAI: fuzzed model JSON
 * through AIResults, as the real clients hand it over; never a provider), on generated shared
 * canvases (records the viewer may read, records only the other user may read, nodes whose record is
 * gone; connections with duplicates; relationship rows between the records in both directions, of
 * several types, a record to itself), POST /{id}/ai/analyze-suggestions answers 200 and:
 *
 *  - every suggestion names only live nodes of this investigation whose record the caller may read
 *    (two masked nodes look alike to the AI: "Restricted Entity" of one type), never one node twice
 *    (a self-pair), and no pair twice in either order among the duplicates or among the connections;
 *    a connection is never suggested for a pair the canvas already connects;
 *  - confidence is a finite number in (0, 1] (the AI's own, as AIResults::confidence() keeps it, or
 *    the default: a model's 95 or "1e400" reached the suggestions as 95 or INF, a JSON failure and a
 *    500, until AIResults clamped it, ai-service AI-04), texts are never blank, and a connection's
 *    type and label fit what accept-connection takes (50 and 100 characters);
 *  - accepted as the SPA accepts them, in order: each answer is the one the canvas at that moment
 *    calls for (200; 404 for a node merged away meanwhile; 409 for a pair connected meanwhile); a
 *    connection accept adds exactly that connection; a merge removes the duplicate node and keeps,
 *    for each neighbour, the kept node's connections or else one of the removed node's (direction
 *    kept), no self-loop and no new duplicate pair;
 *  - accepts the SPA would not send: merging a node with itself is refused (it deleted the node and
 *    every connection of it), as are nodes of other investigations; nothing changes then;
 *  - at every step no live connection is a self-loop or ends at a node that is not a live node of its
 *    investigation, and other investigations' rows never change.
 */
class SuggestionNarrowingPropertyTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private IdentityUser $collaborator;

    /** @var list<Investigation> investigations no accept may touch */
    private array $others = [];

    private FuzzedSuggestionAI $ai;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['ratelimits.global.max_attempts' => 1000000, 'ratelimits.global.max_attempts_limit' => 1000000]);

        $this->partition = IdentityPartition::create(['record_id' => 'inv-sugg-p1', 'name' => 'P1', 'description' => 't']);
        $permissions = [];
        foreach (['read', 'update'] as $action) {
            $permissions[] = Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]);
        }
        foreach (['owner', 'collaborator'] as $role) {
            $this->{$role} = IdentityUser::create([
                'record_id' => "inv-sugg-{$role}", 'partition_id' => $this->partition->record_id, 'username' => "invsugg{$role}",
                'email' => "invsugg{$role}@example.com", 'password_hash' => 'password', 'is_active' => true,
            ]);
            foreach ($permissions as $permission) {
                $this->{$role}->assignPermission($permission);
            }
        }

        // an investigation of the owner's that is not shared, and one in another partition
        $foreign = IdentityPartition::create(['record_id' => 'inv-sugg-p2', 'name' => 'P2', 'description' => 't']);
        $stranger = IdentityUser::create([
            'record_id' => 'inv-sugg-stranger', 'partition_id' => $foreign->record_id, 'username' => 'invsuggstranger',
            'email' => 'invsuggstranger@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach ([[$this->partition, $this->owner, 'CASE-SUGG-OTHER'], [$foreign, $stranger, 'CASE-SUGG-FOREIGN']] as [$partition, $user, $case]) {
            $other = Investigation::create([
                'title' => $case, 'case_number' => $case, 'partition_id' => $partition->record_id, 'created_by' => $user->record_id, 'is_public' => false,
            ]);
            $nodes = [];
            for ($k = 0; $k < 3; $k++) {
                $event = Event::create([
                    'title' => "{$case} event {$k}", 'description' => 'x', 'start_date' => '2026-01-01', 'end_date' => '2026-01-01',
                    'partition_id' => $partition->record_id, 'created_by' => $user->record_id, 'is_public' => true,
                ]);
                $nodes[] = InvestigationNode::create([
                    'investigation_id' => $other->record_id, 'entity_type' => 'event', 'entity_id' => $event->record_id,
                    'x' => $k * 300, 'y' => 0, 'partition_id' => $partition->record_id,
                ]);
            }
            InvestigationConnection::create([
                'investigation_id' => $other->record_id, 'from_node_id' => $nodes[0]->record_id, 'to_node_id' => $nodes[1]->record_id,
                'partition_id' => $partition->record_id,
            ]);
            $this->others[] = $other;
        }

        $this->ai = new FuzzedSuggestionAI(SeededRandom::fromEnvironment(31));
        $this->ai->foreignIds = InvestigationNode::whereIn('investigation_id', array_map(fn (Investigation $i): string => $i->record_id, $this->others))
            ->pluck('record_id')->all();
        $this->app->instance(AIServiceInterface::class, $this->ai);
    }

    public function test_suggestions_name_only_readable_nodes_and_every_accept_keeps_the_canvas_whole(): void
    {
        $r = SeededRandom::fromEnvironment(32);
        $iterations = SeededRandom::iterations(30);
        $othersBefore = $this->othersSnapshot();
        $seen = ['suggestions' => 0, 'ai' => 0, 'accepted' => 0, 'merged' => 0, 'restricted' => 0,
            'semantic_duplicate' => 0, 'database_connection' => 0, 'ai_connection' => 0];

        // a kind of suggestion not seen yet gets more tries: the ids are random, whatever the seed, and 30
        // canvases gave 1 to 13 suggestions of the AI's (0 once, on MySQL, 2026-12-24)
        for ($i = 0; $i < $iterations || ($i < 5 * $iterations && in_array(0, $seen, true)); $i++) {
            [$investigation, $readable] = $this->canvas($r, $i);
            $viewer = $r->chance(50) ? $this->owner : $this->collaborator;
            $readableIds = $readable[$viewer->record_id];
            $seen['restricted'] += InvestigationNode::where('investigation_id', $investigation->record_id)->count() - count($readableIds);
            $context = "iteration {$i} (seed {$r->seed}), as {$viewer->username}";
            $base = "/api/investigations/{$investigation->record_id}/ai";

            $this->forgetGuards();
            $answers = $this->ai->answers;
            $response = $this->as($viewer)->postJson("{$base}/analyze-suggestions");
            $response->assertStatus(200);
            $seen['ai'] += $this->ai->answers - $answers;
            $suggestions = $response->json('result.suggestions');
            $this->assertIsArray($suggestions, $context);
            $this->assertSuggestionsNarrowed($suggestions, $response->json('result.summary'), $investigation, $readableIds, "{$context}: ".$response->getContent());
            $seen['suggestions'] += count($suggestions);
            foreach ($suggestions as $suggestion) {
                $seen[$suggestion['type']] = ($seen[$suggestion['type']] ?? 0) + 1;
            }

            // accept them as the SPA does, in order (some skipped)
            foreach ($suggestions as $s => $suggestion) {
                if ($r->chance(25)) {
                    continue;
                }
                $at = "{$context}, accepting suggestion {$s} ".SeededRandom::show($suggestion);
                $before = $this->canvasSnapshot($investigation);
                $this->forgetGuards();
                if (in_array($suggestion['type'], ['exact_duplicate', 'semantic_duplicate'], true)) {
                    [$keep, $drop] = [$suggestion['keepNode']['record_id'], $suggestion['duplicateNode']['record_id']];
                    $answer = $this->as($viewer)->postJson("{$base}/accept-duplicate", ['keepNodeId' => $keep, 'deleteNodeId' => $drop]);
                    // the neighbours of the node that goes: one the viewer may not read refuses the merge (INVS-45)
                    $ends = array_merge([], ...array_values(array_map(static fn (array $c): array => in_array($drop, [$c[0], $c[1]], true) ? [$c[0], $c[1]] : [], $before['connections'])));
                    $expected = ! isset($before['nodes'][$keep], $before['nodes'][$drop]) ? 404 : (array_diff($ends, $readableIds) === [] ? 200 : 403);
                    $this->assertSame($expected, $answer->status(), $at);
                    if ($expected === 200) {
                        $this->assertMerged($before, $this->canvasSnapshot($investigation), $keep, $drop, $answer->json('result.transferredConnections'), $at);
                        $seen['merged']++;
                    } else {
                        $this->assertSame($before, $this->canvasSnapshot($investigation), "a refused merge changes nothing: {$at}");
                    }
                } else {
                    [$from, $to] = [$suggestion['fromNode']['record_id'], $suggestion['toNode']['record_id']];
                    $answer = $this->as($viewer)->postJson("{$base}/accept-connection", [
                        'fromNodeId' => $from, 'toNodeId' => $to,
                        'relationshipType' => $suggestion['relationshipType'], 'relationshipLabel' => $suggestion['relationshipLabel'],
                    ]);
                    $expected = ! isset($before['nodes'][$from], $before['nodes'][$to]) ? 404 : ($this->connected($before, $from, $to) ? 409 : 200);
                    $answer->assertStatus($expected);
                    $after = $this->canvasSnapshot($investigation);
                    if ($expected === 200) {
                        $added = array_diff_key($after['connections'], $before['connections']);
                        $this->assertCount(1, $added, $at);
                        $this->assertSame([$from, $to], array_slice(array_values($added)[0], 0, 2), $at);
                        $this->assertSame(array_intersect_key($after['connections'], $before['connections']), $before['connections'], $at);
                    } else {
                        $this->assertSame($before, $after, "a refused accept changes nothing: {$at}");
                    }
                }
                $seen['accepted']++;
                $this->assertCanvasWhole($investigation, $at);
            }

            $this->refusedAccepts($r, $investigation, $viewer, $base, $context);
            $this->assertSame($othersBefore, $this->othersSnapshot(), "other investigations untouched: {$context}");
        }

        foreach ($seen as $what => $count) {
            $this->assertGreaterThan(0, $count, "non-vacuous: {$what} ".SeededRandom::show($seen));
        }
    }

    /**
     * Merges on dense canvases, whatever pair is merged (the AI's suggestions rarely meet the
     * connections that make a merge hard): both nodes connected to one neighbour in the same or in
     * opposite directions, a node's connections to one neighbour twice and reversed, the two nodes
     * connected to each other. Each merge keeps per neighbour the kept node's connections, or else one
     * of the removed node's with its direction, and nothing else changes.
     */
    public function test_every_merge_keeps_each_neighbours_connection_once(): void
    {
        $r = SeededRandom::fromEnvironment(33);
        $iterations = SeededRandom::iterations(40);
        $merged = 0;
        $hard = 0;
        for ($i = 0; $i < $iterations; $i++) {
            $investigation = Investigation::create([
                'title' => "Merge {$i}", 'case_number' => "CASE-MERGE-{$i}", 'partition_id' => $this->partition->record_id,
                'created_by' => $this->owner->record_id, 'is_public' => false,
            ]);
            $nodes = [];
            for ($n = $r->int(2, 7); $n > 0; $n--) {
                $nodes[] = InvestigationNode::create([
                    'investigation_id' => $investigation->record_id, 'entity_type' => 'event', 'entity_id' => $this->ownEvent($r->uuid(), $this->owner),
                    'x' => $n * 250, 'y' => 0, 'partition_id' => $this->partition->record_id,
                ])->record_id;
            }
            for ($m = $r->int(0, 3 * count($nodes)); $m > 0; $m--) {
                [$from, $to] = [$r->pick($nodes), $r->pick($nodes)];
                if ($from !== $to) {
                    InvestigationConnection::create([
                        'investigation_id' => $investigation->record_id, 'from_node_id' => $from, 'to_node_id' => $to,
                        'partition_id' => $this->partition->record_id,
                    ]);
                }
            }
            for ($k = $r->int(1, 3); $k > 0; $k--) {
                $before = $this->canvasSnapshot($investigation);
                $live = array_keys($before['nodes']);
                if (count($live) < 2) {
                    break;
                }
                $keep = $r->pick($live);
                $drop = $r->pick(array_values(array_diff($live, [$keep])));
                $context = "iteration {$i} (seed {$r->seed}), merging {$drop} into {$keep}: ".SeededRandom::show($before['connections']);
                $this->forgetGuards();
                $answer = $this->as($this->owner)->postJson("/api/investigations/{$investigation->record_id}/ai/accept-duplicate",
                    ['keepNodeId' => $keep, 'deleteNodeId' => $drop]);
                $answer->assertStatus(200);
                $this->assertMerged($before, $this->canvasSnapshot($investigation), $keep, $drop, $answer->json('result.transferredConnections'), $context);
                $this->assertCanvasWhole($investigation, $context);
                $merged++;
                foreach ($before['connections'] as [$from, $to]) {
                    $other = $from === $drop ? $to : ($to === $drop ? $from : null);
                    if ($other !== null && $other !== $keep && $this->pairCount($before, $keep, $other) > 0) {
                        $hard++; // a neighbour of both
                    }
                }
            }
        }
        $this->assertGreaterThan($iterations, $merged, 'non-vacuous: merges');
        $this->assertGreaterThan(0, $hard, 'non-vacuous: merges with a neighbour of both nodes');
    }

    /**
     * @param  list<array<string, mixed>>  $suggestions
     * @param  array<string, mixed>  $summary
     * @param  list<string>  $readableIds
     */
    private function assertSuggestionsNarrowed(array $suggestions, array $summary, Investigation $investigation, array $readableIds, string $context): void
    {
        $nodes = InvestigationNode::where('investigation_id', $investigation->record_id)->get()->keyBy('record_id');
        $canvasPairs = [];
        foreach (InvestigationConnection::where('investigation_id', $investigation->record_id)->get() as $connection) {
            $canvasPairs[self::pair($connection->from_node_id, $connection->to_node_id)] = true;
        }
        $pairs = ['duplicate' => [], 'connection' => []];
        $counts = ['exact_duplicate' => 0, 'semantic_duplicate' => 0, 'database_connection' => 0, 'ai_connection' => 0];
        $previous = INF;
        foreach ($suggestions as $suggestion) {
            $this->assertArrayHasKey($suggestion['type'], $counts, $context);
            $counts[$suggestion['type']]++;
            $this->assertTrue(Str::isUuid($suggestion['id']), $context);
            $duplicate = str_ends_with($suggestion['type'], 'duplicate');
            [$a, $b] = $duplicate ? [$suggestion['keepNode'], $suggestion['duplicateNode']] : [$suggestion['fromNode'], $suggestion['toNode']];
            foreach ([$a, $b] as $ref) {
                $this->assertContains($ref['record_id'], $readableIds, "a node the caller may not read, or not of this canvas: {$context}");
                $node = $nodes[$ref['record_id']];
                $this->assertSame([$node->entity_type, $node->entity_id], [$ref['entity_type'], $ref['entity_id']], $context);
            }
            $this->assertNotSame($a['record_id'], $b['record_id'], "a self-pair: {$context}");
            $key = self::pair($a['record_id'], $b['record_id']);
            $kind = $duplicate ? 'duplicate' : 'connection';
            $this->assertArrayNotHasKey($key, $pairs[$kind], "a pair twice: {$context}");
            $pairs[$kind][$key] = true;
            if (! $duplicate) {
                $this->assertArrayNotHasKey($key, $canvasPairs, "a connection the canvas has: {$context}");
                foreach (['relationshipType' => 50, 'relationshipLabel' => 100] as $field => $max) {
                    $this->assertIsString($suggestion[$field], $context);
                    $this->assertNotSame('', trim($suggestion[$field]), "{$field} empty: {$context}");
                    $this->assertLessThanOrEqual($max, mb_strlen($suggestion[$field]), "{$field} longer than accept-connection takes: {$context}");
                }
            }
            $this->assertIsString($suggestion['reason'], $context);
            $this->assertNotSame('', trim($suggestion['reason']), "reason blank: {$context}");
            $confidence = $suggestion['confidence'];
            $this->assertTrue((is_float($confidence) || is_int($confidence)) && $confidence > 0 && $confidence <= 1, 'confidence '.SeededRandom::show($confidence).": {$context}");
            $this->assertLessThanOrEqual($previous, $confidence, "sorted by confidence: {$context}");
            $previous = $confidence;
        }
        $this->assertSame($counts + ['total' => count($suggestions)], [
            'exact_duplicate' => $summary['exactDuplicates'], 'semantic_duplicate' => $summary['semanticDuplicates'],
            'database_connection' => $summary['databaseConnections'], 'ai_connection' => $summary['aiConnections'], 'total' => $summary['total'],
        ], $context);
    }

    /**
     * The merge of $drop into $keep, against the canvas before it.
     *
     * @param  array{nodes: array<string, true>, connections: array<string, array{string, string}>}  $before
     * @param  array{nodes: array<string, true>, connections: array<string, array{string, string}>}  $after
     */
    private function assertMerged(array $before, array $after, string $keep, string $drop, mixed $transferred, string $context): void
    {
        $this->assertSame(array_diff_key($before['nodes'], [$drop => true]), $after['nodes'], "only the duplicate node removed: {$context}");
        $moved = 0;
        $neighbours = [];
        foreach ($before['connections'] as $id => [$from, $to]) {
            if ($from !== $drop && $to !== $drop) {
                $this->assertSame([$from, $to], $after['connections'][$id] ?? null, "a connection of neither node changed: {$context}");

                continue;
            }
            $other = $from === $drop ? $to : $from;
            if ($other !== $keep) {
                $neighbours[$other] = true;
            }
            if (isset($after['connections'][$id])) {
                $this->assertSame([$from === $drop ? $keep : $from, $to === $drop ? $keep : $to], $after['connections'][$id],
                    "a transferred connection keeps its direction: {$context}");
                $moved++;
            }
        }
        $this->assertSame($moved, $transferred, "transferredConnections: {$context}");
        foreach ($after['connections'] as [$from, $to]) {
            $this->assertNotContains($drop, [$from, $to], "a connection still at the removed node: {$context}");
        }
        foreach (array_keys($neighbours) as $y) {
            $had = $this->pairCount($before, $keep, $y);
            $this->assertSame($had > 0 ? $had : 1, $this->pairCount($after, $keep, $y), "the kept node's connections to {$y}: {$context}");
        }
    }

    private function assertCanvasWhole(Investigation $investigation, string $context): void
    {
        $live = InvestigationNode::where('investigation_id', $investigation->record_id)->pluck('record_id')->all();
        foreach (InvestigationConnection::where('investigation_id', $investigation->record_id)->get() as $connection) {
            $this->assertNotSame($connection->from_node_id, $connection->to_node_id, "a self-loop: {$context}");
            $this->assertContains($connection->from_node_id, $live, "a connection from a node not on the canvas: {$context}");
            $this->assertContains($connection->to_node_id, $live, "a connection to a node not on the canvas: {$context}");
        }
    }

    /** Accepts the SPA would not send: refused, nothing changed. */
    private function refusedAccepts(SeededRandom $r, Investigation $investigation, IdentityUser $viewer, string $base, string $context): void
    {
        $live = InvestigationNode::where('investigation_id', $investigation->record_id)->pluck('record_id')->all();
        if ($live === []) {
            return;
        }
        $foreign = $r->pick($this->ai->foreignIds);
        $node = $r->pick($live);
        $cases = [
            ['accept-duplicate', ['keepNodeId' => $node, 'deleteNodeId' => $node], 422],
            ['accept-duplicate', ['keepNodeId' => $node, 'deleteNodeId' => $foreign], 404],
            ['accept-duplicate', ['keepNodeId' => $foreign, 'deleteNodeId' => $node], 404],
            ['accept-connection', ['fromNodeId' => $node, 'toNodeId' => $node], 422],
            ['accept-connection', ['fromNodeId' => $node, 'toNodeId' => $foreign], 404],
            ['accept-connection', ['fromNodeId' => $foreign, 'toNodeId' => $node], 404],
            ['accept-duplicate', ['keepNodeId' => $node, 'deleteNodeId' => (string) Str::uuid()], 404],
        ];
        foreach ($r->shuffle($cases) as [$route, $body, $status]) {
            $before = $this->canvasSnapshot($investigation);
            $this->forgetGuards();
            $this->as($viewer)->postJson("{$base}/{$route}", $body)->assertStatus($status);
            $this->assertSame($before, $this->canvasSnapshot($investigation), "{$route} ".SeededRandom::show($body)." changed the canvas: {$context}");
        }
    }

    /**
     * A shared canvas: event records of the owner (private), the collaborator (private) and public
     * ones, nodes whose record is gone; connections (no self-loops, as the API makes them; some
     * pairs twice); relationship rows between the records.
     *
     * @return array{Investigation, array<string, list<string>>} the investigation, and the node ids each user may read
     */
    private function canvas(SeededRandom $r, int $iteration): array
    {
        $investigation = Investigation::create([
            'title' => "Case {$iteration}", 'case_number' => "CASE-SUGG-{$iteration}", 'partition_id' => $this->partition->record_id,
            'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        $investigation->shareWith($this->collaborator, $this->owner, 'write');
        $readable = [$this->owner->record_id => [], $this->collaborator->record_id => []];
        $nodes = [];
        $records = [];
        for ($n = $r->int(2, min(9, 3 + intdiv($iteration, 3))); $n > 0; $n--) {
            $kind = $r->pick(['owner', 'owner', 'collaborator', 'public', 'public', 'gone']);
            $entityId = $r->uuid();
            if ($kind !== 'gone') {
                $entityId = Event::create([
                    'title' => $r->pick(['John Smith', 'J. Smith', 'Acme Corp', 'Harbour meeting']).' '.$n, 'description' => 'x',
                    'start_date' => '2026-02-01', 'end_date' => '2026-02-01', 'partition_id' => $this->partition->record_id,
                    'created_by' => $kind === 'collaborator' ? $this->collaborator->record_id : $this->owner->record_id,
                    'is_public' => $kind === 'public',
                ])->record_id;
                $records[] = $entityId;
            }
            $node = InvestigationNode::create([
                'investigation_id' => $investigation->record_id, 'entity_type' => 'event', 'entity_id' => $entityId,
                'x' => $n * 250, 'y' => 0, 'partition_id' => $this->partition->record_id,
                'label_override' => $r->chance(30) ? 'Restricted Entity' : null,
            ]);
            $nodes[] = $node->record_id;
            foreach (['owner' => [$this->owner], 'collaborator' => [$this->collaborator], 'public' => [$this->owner, $this->collaborator], 'gone' => []][$kind] as $user) {
                $readable[$user->record_id][] = $node->record_id;
            }
        }
        for ($m = $r->int(0, count($nodes)); $m > 0; $m--) {
            [$from, $to] = [$r->pick($nodes), $r->pick($nodes)];
            if ($from !== $to) {
                InvestigationConnection::create([
                    'investigation_id' => $investigation->record_id, 'from_node_id' => $from, 'to_node_id' => $to,
                    'partition_id' => $this->partition->record_id, 'relationship_type' => 'related',
                ]);
            }
        }
        $types = ['knows', 'works_with', 'related_to', 'a_relationship_type_of_sixty_characters_long_xxxxxxxxxxxxxxxx'];
        $rows = [];
        for ($m = $records === [] ? 0 : $r->int(0, 2 * count($records)); $m > 0; $m--) {
            $row = [$r->pick($records), $r->chance(10) ? null : $r->pick($records), $r->pick($types)];
            $row[1] ??= $row[0]; // a record related to itself
            $rows[implode('|', $row)] = $row;
        }
        foreach ($rows as [$source, $target, $type]) {
            DB::table('entity_relationships')->insert([
                'record_id' => (string) Str::uuid(), 'source_type' => 'event', 'source_id' => $source, 'target_type' => 'event',
                'target_id' => $target, 'relationship_type' => $type, 'partition_id' => $this->partition->record_id,
                'created_by' => $this->owner->record_id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return [$investigation, $readable];
    }

    /** @return array{nodes: array<string, true>, connections: array<string, array{string, string}>} */
    private function canvasSnapshot(Investigation $investigation): array
    {
        $nodes = InvestigationNode::where('investigation_id', $investigation->record_id)->orderBy('record_id')->pluck('record_id')->all();
        $connections = [];
        foreach (InvestigationConnection::where('investigation_id', $investigation->record_id)->orderBy('record_id')->get() as $connection) {
            $connections[$connection->record_id] = [$connection->from_node_id, $connection->to_node_id];
        }

        return ['nodes' => array_fill_keys($nodes, true), 'connections' => $connections];
    }

    /** @return list<array<string, mixed>> every row (deleted ones too) of the other investigations */
    private function othersSnapshot(): array
    {
        $ids = array_map(fn (Investigation $i): string => $i->record_id, $this->others);
        $rows = [];
        foreach (['investigations' => 'record_id', 'investigation_nodes' => 'investigation_id', 'investigation_connections' => 'investigation_id'] as $table => $column) {
            foreach (DB::table($table)->whereIn($column, $ids)->orderBy('record_id')->get() as $row) {
                $rows[] = (array) $row;
            }
        }

        return $rows;
    }

    /** @param array{nodes: array<string, true>, connections: array<string, array{string, string}>} $canvas */
    private function connected(array $canvas, string $a, string $b): bool
    {
        return $this->pairCount($canvas, $a, $b) > 0;
    }

    /** @param array{nodes: array<string, true>, connections: array<string, array{string, string}>} $canvas */
    private function pairCount(array $canvas, string $a, string $b): int
    {
        return count(array_filter($canvas['connections'], fn (array $c): bool => self::pair($c[0], $c[1]) === self::pair($a, $b)));
    }

    private static function pair(string $a, string $b): string
    {
        return strcmp($a, $b) < 0 ? "{$a}|{$b}" : "{$b}|{$a}";
    }

    private function as(IdentityUser $user)
    {
        return $this->authenticateAs($user, $this->partition->record_id);
    }
}
