<?php

namespace Tests\Feature\Property;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\InvestigationsPlugin;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationNode;
use Tests\TestCase;
use Tests\Unit\Property\Support\SeededRandom;

/**
 * POST /{id}/ai/apply-mindmap with generated mind maps (INVS-04: the map is the AI's answer to
 * generate, sent back by the SPA; here fuzzed, never from a provider) on shared canvases with
 * records the caller may read and records only the other user may read, nodes with label overrides:
 *
 *  - never a 500 (a label of 65-100 characters went into relationship_type, a varchar(64): a
 *    database error on MySQL), and a refused map (422) changes nothing;
 *  - a node is reused only when it is one whose record the caller may read, or one this map created
 *    (a title equal to a restricted node's label_override reused it: the caller learnt the masked
 *    label);
 *  - every connection the map creates joins two different live nodes of this investigation, and no
 *    pair gets a second connection in either order (a map connection from a node to itself, or
 *    between two map nodes reusing one canvas node, was created as a self-loop; the reverse of an
 *    existing connection as a second one);
 *  - nodesCreated / connectionsCreated count exactly the new rows, each new node links a new record
 *    of the caller's, in the caller's partition; other investigations never change.
 */
class MindMapApplyPropertyTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private IdentityUser $collaborator;

    private Investigation $other;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['ratelimits.global.max_attempts' => 1000000, 'ratelimits.global.max_attempts_limit' => 1000000]);

        $this->partition = IdentityPartition::create(['record_id' => 'inv-map-p1', 'name' => 'P1', 'description' => 't']);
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
                'record_id' => "inv-map-{$role}", 'partition_id' => $this->partition->record_id, 'username' => "invmap{$role}",
                'email' => "invmap{$role}@example.com", 'password_hash' => 'password', 'is_active' => true,
            ]);
            foreach ($permissions as $permission) {
                $this->{$role}->assignPermission($permission);
            }
            $this->mayCreateRecords($this->{$role});
        }
        $this->other = Investigation::create([
            'title' => 'Other', 'case_number' => 'CASE-MAP-OTHER', 'partition_id' => $this->partition->record_id,
            'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        InvestigationNode::create([
            'investigation_id' => $this->other->record_id, 'entity_type' => 'event', 'entity_id' => $this->event('Other case event', $this->owner, true),
            'x' => 0, 'y' => 0, 'partition_id' => $this->partition->record_id, 'label_override' => 'Shared label',
        ]);
    }

    public function test_a_mind_map_reuses_only_readable_nodes_and_never_connects_a_pair_twice_or_a_node_to_itself(): void
    {
        $r = SeededRandom::fromEnvironment(41);
        $iterations = SeededRandom::iterations(30);
        $otherBefore = $this->otherSnapshot();
        $seen = ['applied' => 0, 'refused' => 0, 'created' => 0, 'reused' => 0, 'connections' => 0, 'skipped' => 0];

        for ($i = 0; $i < $iterations; $i++) {
            [$investigation, $readable, $titles] = $this->canvas($r, $i);
            $viewer = $r->chance(50) ? $this->owner : $this->collaborator;
            $map = $this->map($r, $titles);
            $context = "iteration {$i} (seed {$r->seed}), as {$viewer->username}: ".SeededRandom::show($map);

            $before = $this->snapshot($investigation);
            $this->forgetGuards();
            $response = $this->authenticateAs($viewer, $this->partition->record_id)
                ->postJson("/api/investigations/{$investigation->record_id}/ai/apply-mindmap", $map);
            $this->assertContains($response->status(), [200, 422], "{$context}: ".$response->getContent());
            $after = $this->snapshot($investigation);
            if ($response->status() === 422) {
                $this->assertSame($before, $after, "a refused map changes nothing: {$context}");
                $seen['refused']++;

                continue;
            }
            $seen['applied']++;
            $result = $response->json('result');

            $newNodes = array_diff_key($after['nodes'], $before['nodes']);
            $this->assertSame(array_intersect_key($after['nodes'], $before['nodes']), $before['nodes'], "existing nodes unchanged: {$context}");
            $this->assertSame($result['nodesCreated'], count($newNodes), $context);
            $this->assertEqualsCanonicalizing(array_keys($newNodes), array_column($result['nodes'], 'id'), $context);
            foreach ($result['nodes'] as $created) {
                $record = (new InvestigationsPlugin())->resolveEntity($created['entity_type'], $created['entity_id']);
                $this->assertNotNull($record, "the new node's record exists: {$context}");
                $this->assertSame([$viewer->record_id, $this->partition->record_id], [$record->getAttribute('created_by'), $record->getAttribute('partition_id')], $context);
                $this->assertSame([$created['entity_type'], $created['entity_id']], $newNodes[$created['id']], $context);
            }
            $readableIds = $readable[$viewer->record_id];
            foreach ($result['reusedNodes'] as $reused) {
                $this->assertTrue(in_array($reused['id'], $readableIds, true) || isset($newNodes[$reused['id']]),
                    "reused a node the caller may not read: {$reused['id']} ({$context})");
            }
            $seen['created'] += count($newNodes);
            $seen['reused'] += count($result['reusedNodes']);

            $newConnections = array_diff_key($after['connections'], $before['connections']);
            $this->assertSame($before['connections'], array_intersect_key($after['connections'], $before['connections']), $context);
            $this->assertSame($result['connectionsCreated'], count($newConnections), $context);
            $pairs = [];
            foreach ($before['connections'] as [$from, $to]) {
                $pairs[self::pair($from, $to)] = true;
            }
            foreach ($newConnections as [$from, $to, $type]) {
                $this->assertNotSame($from, $to, "a self-loop: {$context}");
                $this->assertArrayHasKey($from, $after['nodes'], $context);
                $this->assertArrayHasKey($to, $after['nodes'], $context);
                $this->assertArrayNotHasKey(self::pair($from, $to), $pairs, "a pair connected twice (either order): {$context}");
                $pairs[self::pair($from, $to)] = true;
                $this->assertLessThanOrEqual(64, mb_strlen($type), $context);
            }
            $seen['connections'] += count($newConnections);
            $seen['skipped'] += $result['connectionsSkipped'];
            $this->assertSame($otherBefore, $this->otherSnapshot(), "the other investigation untouched: {$context}");
        }
        foreach ($seen as $what => $count) {
            $this->assertGreaterThan(0, $count, "non-vacuous: {$what} ".SeededRandom::show($seen));
        }
    }

    /**
     * A shared canvas: events of the owner (private), the collaborator (private) and public ones,
     * some nodes with a label_override, some connections.
     *
     * @return array{Investigation, array<string, list<string>>, list<string>} the investigation, the
     *         node ids each user may read, and the titles and labels on it (what a map may repeat)
     */
    private function canvas(SeededRandom $r, int $iteration): array
    {
        $investigation = Investigation::create([
            'title' => "Map case {$iteration}", 'case_number' => "CASE-MAP-{$iteration}", 'partition_id' => $this->partition->record_id,
            'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        $investigation->shareWith($this->collaborator, $this->owner, 'write');
        $readable = [$this->owner->record_id => [], $this->collaborator->record_id => []];
        $titles = [];
        $nodes = [];
        for ($n = $r->int(0, 6); $n > 0; $n--) {
            $kind = $r->pick(['owner', 'collaborator', 'public']);
            $title = $r->pick(['Harbour meeting', 'John Smith', 'Acme Corp', 'The informant']).' '.$r->int(1, 3);
            $label = $r->chance(40) ? $r->pick(['Codename Kestrel', 'Old mill', 'Shared label']).' '.$r->int(1, 2) : null;
            $titles[] = $title;
            if ($label !== null) {
                $titles[] = $label;
            }
            $node = InvestigationNode::create([
                'investigation_id' => $investigation->record_id, 'entity_type' => 'event',
                'entity_id' => $this->event($title, $kind === 'collaborator' ? $this->collaborator : $this->owner, $kind === 'public'),
                'x' => $n * 250, 'y' => $r->int(0, 2000), 'partition_id' => $this->partition->record_id, 'label_override' => $label,
            ]);
            $nodes[] = $node->record_id;
            foreach (['owner' => [$this->owner], 'collaborator' => [$this->collaborator], 'public' => [$this->owner, $this->collaborator]][$kind] as $user) {
                $readable[$user->record_id][] = $node->record_id;
            }
        }
        for ($m = $nodes === [] ? 0 : $r->int(0, count($nodes)); $m > 0; $m--) {
            [$from, $to] = [$r->pick($nodes), $r->pick($nodes)];
            if ($from !== $to) {
                InvestigationConnection::create([
                    'investigation_id' => $investigation->record_id, 'from_node_id' => $from, 'to_node_id' => $to,
                    'partition_id' => $this->partition->record_id,
                ]);
            }
        }

        return [$investigation, $readable, $titles];
    }

    /**
     * A mind map as the SPA sends generate's answer back: node ids that repeat, titles of the
     * canvas (in other case and spacing), types of every kind, connections between map nodes, to
     * themselves, twice, reversed, to ids the map does not have; labels up to 100 characters.
     * Sometimes a map the validation refuses.
     *
     * @param  list<string>  $titles
     * @return array<string, mixed>
     */
    private function map(SeededRandom $r, array $titles): array
    {
        $ids = [];
        $nodes = [];
        for ($n = $r->int(0, 7); $n > 0; $n--) {
            $id = $r->chance(15) && $ids !== [] ? $r->pick($ids) : 'm'.$r->int(1, 9);
            $ids[] = $id;
            $content = match (true) {
                $titles !== [] && $r->chance(45) => $this->variant($r, $r->pick($titles)),
                $r->chance(10) => str_repeat('x', $r->int(256, 500)),
                default => $r->pick(['Witness A', 'Blue car', 'Night of 14 March', 'Ünïcødé place', 'Motive: money']),
            };
            $node = ['id' => $id, 'content' => $content, 'type' => $r->pick(['person', 'place', 'organization', 'event', 'hypothesis', 'idea', 'motive', 'object', 'inventory_object', 'concept', 'note', 'weapon', 'PERSON'])];
            if ($r->chance(40)) {
                $node['description'] = $r->pick(['', 'seen near the harbour', str_repeat('d', 2000)]);
            }
            if ($r->chance(20)) {
                $node['startDate'] = $r->pick(['2026-03-14', '2024-02-29', '1999-12-31']);
                if ($r->chance(50)) {
                    $node['endDate'] = $r->pick(['2026-03-15', '2024-02-28', '2026-03-14']);
                }
            }
            if ($r->chance(20)) {
                $node['tags'] = $r->pick([['a', 'b'], [], ['nested' => ['x']]]);
            }
            $nodes[] = $node;
        }
        $connections = [];
        $known = $ids === [] ? ['m1'] : $ids;
        for ($c = $r->int(0, 8); $c > 0; $c--) {
            $from = $r->pick($known);
            $to = $r->chance(15) ? $from : ($r->chance(10) ? 'unknown-'.$r->int(1, 3) : $r->pick($known));
            $connection = ['fromId' => $from, 'toId' => $to];
            if ($r->chance(70)) {
                $connection['label'] = $r->pick([null, '', 'knows', 'works at', str_repeat('l', $r->int(60, 100)), str_repeat('ł', $r->int(60, 100))]);
            }
            if ($r->chance(50)) {
                $connection['relationshipType'] = $r->pick(['positive', 'negative', 'neutral']);
            }
            $connections[] = $connection;
            if ($r->chance(20)) {
                $connections[] = $r->chance(50) ? $connection : ['fromId' => $to, 'toId' => $from] + $connection;
            }
        }
        $map = ['nodes' => $nodes, 'connections' => $connections];
        // sometimes what the validation refuses: no nodes key, a label of 101, a bad date, a node without content
        return match ($r->int(0, 19)) {
            0 => ['connections' => $connections],
            1 => ['nodes' => $nodes, 'connections' => [['fromId' => 'm1', 'toId' => 'm2', 'label' => str_repeat('l', 101)]]],
            2 => ['nodes' => [['id' => 'm1', 'content' => 'x', 'type' => 'event', 'startDate' => '2026-02-30']]],
            3 => ['nodes' => [['id' => 'm1', 'type' => 'note']]],
            default => $map,
        };
    }

    /** A title as a model may repeat it: other case, padded. */
    private function variant(SeededRandom $r, string $title): string
    {
        return match ($r->int(0, 3)) {
            0 => strtoupper($title),
            1 => '  '.strtolower($title).' ',
            default => $title,
        };
    }

    private function event(string $title, IdentityUser $by, bool $public): string
    {
        return Event::create([
            'title' => $title, 'description' => 'x', 'start_date' => '2026-02-01', 'end_date' => '2026-02-01',
            'partition_id' => $this->partition->record_id, 'created_by' => $by->record_id, 'is_public' => $public,
        ])->record_id;
    }

    /** @return array{nodes: array<string, array{string, string}>, connections: array<string, array{string, string, string}>} */
    private function snapshot(Investigation $investigation): array
    {
        $nodes = [];
        foreach (InvestigationNode::where('investigation_id', $investigation->record_id)->orderBy('record_id')->get() as $node) {
            $nodes[$node->record_id] = [$node->entity_type, $node->entity_id];
        }
        $connections = [];
        foreach (InvestigationConnection::where('investigation_id', $investigation->record_id)->orderBy('record_id')->get() as $connection) {
            $connections[$connection->record_id] = [$connection->from_node_id, $connection->to_node_id, (string) $connection->relationship_type];
        }

        return ['nodes' => $nodes, 'connections' => $connections];
    }

    /** @return list<array<string, mixed>> */
    private function otherSnapshot(): array
    {
        $rows = [];
        foreach (['investigation_nodes', 'investigation_connections'] as $table) {
            foreach (DB::table($table)->where('investigation_id', $this->other->record_id)->orderBy('record_id')->get() as $row) {
                $rows[] = (array) $row;
            }
        }

        return $rows;
    }

    private static function pair(string $a, string $b): string
    {
        return strcmp($a, $b) < 0 ? "{$a}|{$b}" : "{$b}|{$a}";
    }
}
