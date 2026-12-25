<?php

namespace Tests\Feature\API;

use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use NewSolari\AIService\Contracts\AIServiceInterface;
use NewSolari\Events\Models\Event as Recorded;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationConnection;
use NewSolari\Investigations\Models\InvestigationDrawing;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;

/**
 * Whoever may open or edit a case learns nothing from it about a record on it that they may not read:
 * not the record, and not what is written about it on its node (label, notes, tags) or on the connections
 * it is an end of (type, label, sentiment, weight, notes). A change to a node or connection answered with
 * all of it, accepting a duplicate moved such connections to a node the caller may read, the AI was sent
 * their types, and whoever could edit the case could write over text they were not shown (LEAK-MAP,
 * 2026-12-24). See CanvasMask.
 *
 * The first test asks EVERY route of the module, from the route list: a route that is added needs a line in
 * calls() and is then held to the same rule, in its answer, its live messages and what it sends the AI.
 */
class InvestigationMaskedOnEveryRouteTest extends TestCase
{
    use RefreshDatabase;

    private const P = 'inv-mask-partition';

    /** In every text the collaborator may not see. */
    private const MARK = 'Zanzibar';

    private const SENTIMENT = 'negative';

    private const HIDDEN_CONNECTIONS = ['c-both', 'c-from', 'c-to'];

    private IdentityUser $owner;

    private IdentityUser $collaborator;

    private IdentityUser $admin;

    private IdentityUser $system;

    private const NODES = 'investigation_nodes';

    private const CONNECTIONS = 'investigation_connections';

    /** What is written on a node and on a connection (ID: its id), and what a caller writes there. */
    private const NODE_TEXT = ['label_override' => 'Mk.ID.', 'notes' => 'Mk.ID.', 'tags' => '["Mk.ID."]'];

    private const CONNECTION_TEXT = ['relationship_type' => 'Mk.ID.', 'relationship_label' => 'Mk.ID.', 'sentiment' => 'negative', 'weight' => '7', 'notes' => 'Mk.ID.'];

    private const NODE_WRITES = ['label_override' => 'Mine', 'notes' => 'Mine', 'tags' => ['mine']];

    private const CONNECTION_WRITES = ['relationship_type' => 'mine', 'relationship_label' => 'Mine', 'sentiment' => 'positive', 'weight' => 2, 'notes' => 'Mine'];

    private const RECORDS = [
        'e-private' => ['table' => 'events', 'type' => 'event', 'title' => 'title'],
        'e-twin' => ['table' => 'events', 'type' => 'event', 'title' => 'title'],
        'e-gone' => ['table' => 'events', 'type' => 'event', 'title' => 'title'],
        'e-public' => ['table' => 'events', 'type' => 'event', 'title' => 'title'],
        'e-third' => ['table' => 'events', 'type' => 'event', 'title' => 'title'],
        'e-other' => ['table' => 'events', 'type' => 'event', 'title' => 'title'],
        'e-new' => ['table' => 'events', 'type' => 'event', 'title' => 'title'],
        'e-newer' => ['table' => 'events', 'type' => 'event', 'title' => 'title'],
    ];

    /** Deleting the case is not a collaborator's: a 403, which is looked at like any answer. */
    private const OWNERS = 'DELETE api/investigations/{id}';

    /** Routes that may answer either way in the generated test: a bulk add of which nothing could be added. */
    private const EITHER = ['POST api/investigations/{id}/nodes/bulk'];

    /** @var list<string> what the AI was sent, as JSON */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.service_token' => 'svc-token']);

        IdentityPartition::create(['record_id' => self::P, 'name' => 'Mask', 'is_active' => true]);
        $rights = ['investigations.read', 'investigations.create', 'investigations.update', 'investigations.delete', 'investigations.export', 'events.create'];
        $this->owner = $this->user('owner', $rights);
        $this->collaborator = $this->user('collaborator', $rights);

        $this->admin = $this->user('admin', [...$rights, 'partitions.admin']);
        $admins = Group::create(['record_id' => 'mask-admins', 'name' => 'Administrators', 'partition_id' => self::P, 'is_active' => true]);
        $admins->assignPermission(Permission::where('name', 'partitions.admin')->valueOrFail('record_id'));
        $admins->addUser($this->admin->record_id);
        $this->system = $this->user('system', []);
        $this->system->setSystemUser(true);

        // the owner's records: two private ones, a private one that is deleted, and those everybody may read
        foreach ([['e-private', self::MARK, 0, 0], ['e-twin', self::MARK, 0, 0], ['e-gone', self::MARK, 0, 1], ['e-public', 'Harbour', 1, 0], ['e-other', 'Harbour', 1, 0], ['e-third', 'Lighthouse', 1, 0], ['e-new', 'New one', 1, 0], ['e-newer', 'Newer one', 1, 0]] as [$id, $title, $public, $deleted]) {
            DB::table('events')->insert([
                'record_id' => $id, 'partition_id' => self::P, 'title' => $title, 'description' => "{$title} described", 'start_date' => '2030-06-10',
                'end_date' => '2030-06-10', 'is_public' => $public, 'created_by' => $this->owner->record_id, 'deleted' => $deleted,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $case = Investigation::create([
            'record_id' => 'case', 'title' => 'Case', 'case_number' => 'CASE-MASK-1', 'partition_id' => self::P,
            'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        $case->shareWith($this->collaborator, $this->owner, 'write');

        $marked = ['label_override' => self::MARK.' label', 'notes' => self::MARK.' notes', 'tags' => [self::MARK]];
        foreach ([['n-private', 'e-private', $marked], ['n-twin', 'e-twin', []], ['n-gone', 'e-gone', $marked], ['n-third', 'e-third', []],
            ['n-public', 'e-public', ['label_override' => 'Harbour', 'notes' => 'At night', 'tags' => ['port']]], ['n-other', 'e-other', []]] as $i => [$id, $record, $text]) {
            InvestigationNode::create($text + [
                'record_id' => $id, 'investigation_id' => 'case', 'entity_type' => 'event', 'entity_id' => $record, 'x' => 300 * $i, 'y' => 0, 'partition_id' => self::P,
            ]);
        }
        $marked = ['relationship_type' => self::MARK, 'relationship_label' => self::MARK.' label', 'sentiment' => self::SENTIMENT, 'weight' => 7, 'notes' => self::MARK.' notes'];
        foreach ([['c-from', 'n-private', 'n-public', $marked], ['c-to', 'n-public', 'n-gone', $marked], ['c-both', 'n-private', 'n-twin', $marked],
            ['c-open', 'n-public', 'n-other', ['relationship_type' => 'near', 'relationship_label' => 'Next door', 'sentiment' => 'positive', 'weight' => 3, 'notes' => 'Same pier']]] as [$id, $from, $to, $text]) {
            InvestigationConnection::create($text + [
                'record_id' => $id, 'investigation_id' => 'case', 'from_node_id' => $from, 'to_node_id' => $to, 'partition_id' => self::P,
            ]);
        }
        InvestigationDrawing::create([
            'record_id' => 'drawing', 'investigation_id' => 'case', 'tool' => 'line', 'points' => [['x' => 0, 'y' => 0], ['x' => 1, 'y' => 1]], 'color' => '#000000',
            'size' => 2, 'partition_id' => self::P,
        ]);

        $ai = \Mockery::mock(AIServiceInterface::class);
        foreach ([
            'summarizeText' => ['summary' => 's', 'keyPoints' => []], 'summarizeFile' => ['summary' => 's', 'keyPoints' => []],
            'summarizeInvestigation' => ['overview' => 'o'], 'analyzeCorrelations' => ['patterns' => []], 'generateMindMap' => ['nodes' => [], 'connections' => []],
            'detectSemanticDuplicates' => ['duplicates' => []], 'suggestMissingConnections' => ['suggestions' => []],
        ] as $method => $answer) {
            $ai->shouldReceive($method)->andReturnUsing(function (mixed ...$sent) use ($method, $answer): array {
                $this->sent[] = $method.json_encode($sent, JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR);

                return $answer;
            });
        }
        $this->app->instance(AIServiceInterface::class, $ai);
    }

    /** @param list<string> $permissions */
    private function user(string $name, array $permissions): IdentityUser
    {
        $user = IdentityUser::create([
            'record_id' => "inv-mask-{$name}", 'partition_id' => self::P, 'username' => "invmask{$name}", 'email' => "invmask{$name}@example.com",
            'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach ($permissions as $permission) {
            $user->assignPermission(Permission::where('name', $permission)->first() ?? Permission::create([
                'record_id' => "perm-{$permission}", 'name' => $permission, 'permission_type' => 'action',
                'entity_type' => explode('.', $permission)[0], 'partition_id' => $permission === 'partitions.admin' ? null : self::P,
            ]));
        }

        return $user;
    }

    /**
     * Every route of the module: METHOD uri => the calls to make, each [path parameters other than the
     * usual ones (path()), body or query]. The bodies change what they may; none sends a mark.
     *
     * @return array<string, list<array{array<string, string>, array<string, mixed>}>>
     */
    private static function calls(): array
    {
        $one = static fn (array $body = [], array $path = []): array => [[$path, $body]];
        // sent back as they are shown, with a move: the empty text wipes nothing
        $node = ['x' => 5, 'label_override' => null, 'notes' => '', 'tags' => []];
        $connection = ['color' => '#123456', 'relationship_type' => null, 'relationship_label' => '', 'sentiment' => null, 'weight' => null, 'notes' => null];
        $file = static fn (): array => [[[], ['file' => UploadedFile::fake()->createWithContent('about.txt', 'About the harbour')]]];

        return [
            'POST api/investigations/channel-auth' => $one(['user_id' => 'inv-mask-collaborator', 'partition_id' => self::P, 'resource_id' => 'case']),
            'GET api/investigations' => $one(),
            'GET api/investigations/search' => $one(['q' => 'Case']),
            'GET api/investigations/stats' => $one(),
            'GET api/investigations/export' => $one(),
            'GET api/investigations/{id}' => $one(),
            'GET api/investigations/{id}/timeline' => $one(),
            'GET api/investigations/{id}/graph' => $one(),
            'GET api/investigations/{id}/relationships/existing' => $one(['entity_type' => 'event', 'entity_id' => 'e-public']),
            'POST api/investigations' => $one(['title' => 'Another', 'case_number' => 'CASE-MASK-2']),
            'PUT api/investigations/{id}' => $one(['title' => 'Renamed']),
            'PUT api/investigations/{id}/canvas' => $one(['zoom' => 1.5, 'panX' => 10, 'panY' => -20]),
            'POST api/investigations/{id}/layout' => $one(['layout_type' => 'grid']),
            'POST api/investigations/{id}/nodes/bulk' => $one(['entities' => [['entity_type' => 'event', 'entity_id' => 'e-new'], ['entity_type' => 'event', 'entity_id' => 'e-private']]]),
            'PUT api/investigations/{id}/nodes/positions' => $one(['positions' => [['node_id' => 'n-private', 'x' => 7, 'y' => 7], ['node_id' => 'n-public', 'x' => 8, 'y' => 8]]]),
            'POST api/investigations/{id}/nodes' => $one(['entity_type' => 'event', 'entity_id' => 'e-new', 'x' => 1, 'y' => 1, 'label_override' => 'New']),
            'PUT api/investigations/{id}/nodes/{nodeId}' => [
                [['{nodeId}' => 'n-private'], $node], [['{nodeId}' => 'n-gone'], $node], [['{nodeId}' => 'n-private'], ['x' => 5]], [['{nodeId}' => 'n-public'], ['x' => 5]],
            ],
            'DELETE api/investigations/{id}/nodes/{nodeId}' => $one([], ['{nodeId}' => 'n-other']),
            'POST api/investigations/{id}/connections' => $one(['from_node_id' => 'n-private', 'to_node_id' => 'n-other', 'color' => '#123456']),
            'PUT api/investigations/{id}/connections/{connectionId}' => [
                [['{connectionId}' => 'c-from'], $connection], [['{connectionId}' => 'c-to'], $connection], [['{connectionId}' => 'c-both'], $connection], [['{connectionId}' => 'c-both'], ['color' => '#123456']],
                [['{connectionId}' => 'c-open'], ['notes' => 'Changed']],
            ],
            'DELETE api/investigations/{id}/connections/{connectionId}' => $one([], ['{connectionId}' => 'c-open']),
            'PUT api/investigations/{id}/drawings/batch' => $one(['drawings' => [['tool' => 'line', 'points' => [['x' => 0, 'y' => 0], ['x' => 2, 'y' => 2]]]]]),
            'POST api/investigations/{id}/drawings' => $one(['tool' => 'line', 'points' => [['x' => 0, 'y' => 0], ['x' => 2, 'y' => 2]]]),
            'PUT api/investigations/{id}/drawings/{drawingId}' => $one(['color' => '#123456']),
            'DELETE api/investigations/{id}/drawings/{drawingId}' => $one(),
            'POST api/investigations/{id}/ai/summarize-node' => $one(['node_id' => 'n-public']),
            'POST api/investigations/{id}/ai/summarize-file' => $file(),
            'POST api/investigations/{id}/ai/summarize' => $one(),
            'POST api/investigations/{id}/ai/correlations' => $one(),
            'POST api/investigations/{id}/ai/generate' => $file(),
            'POST api/investigations/{id}/ai/apply-mindmap' => $one([
                'nodes' => [['id' => 'a', 'content' => 'A new event', 'type' => 'event'], ['id' => 'b', 'content' => 'Harbour', 'type' => 'event']],
                'connections' => [['fromId' => 'a', 'toId' => 'b', 'label' => 'before']],
            ]),
            'POST api/investigations/{id}/ai/analyze-suggestions' => $one(),
            'POST api/investigations/{id}/ai/accept-duplicate' => $one(['keepNodeId' => 'n-public', 'deleteNodeId' => 'n-other']),
            'POST api/investigations/{id}/ai/accept-connection' => $one(['fromNodeId' => 'n-public', 'toNodeId' => 'n-third', 'relationshipType' => 'beside']),
            'DELETE api/investigations/{id}' => $one(),
        ];
    }

    /** @param array<string, string> $path */
    private static function path(string $uri, array $path): string
    {
        return '/'.strtr($uri, $path + ['{id}' => 'case', '{drawingId}' => 'drawing']);
    }

    /** @param array<string, mixed> $data */
    private function send(IdentityUser $user, string $method, string $path, array $data = []): TestResponse
    {
        $this->authenticateAs($user, self::P)->withToken('svc-token');

        return match (true) {
            $method === 'GET' => $this->getJson($path.'?'.http_build_query($data)),
            isset($data['file']) => $this->post($path, $data, ['Accept' => 'application/json']),
            default => $this->json($method, $path, $data),
        };
    }

    /** What is written about the records only the owner may read, as stored. */
    private static function hiddenText(): string
    {
        return json_encode([
            DB::table('investigation_nodes')->whereIn('record_id', ['n-gone', 'n-private'])->orderBy('record_id')->get(['record_id', 'label_override', 'notes', 'tags']),
            DB::table('investigation_connections')->whereIn('record_id', self::HIDDEN_CONNECTIONS)->orderBy('record_id')
                ->get(['record_id', 'relationship_type', 'relationship_label', 'sentiment', 'weight', 'notes']),
        ], JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function test_no_route_of_the_module_tells_or_changes_what_is_written_about_an_unreadable_record(): void
    {
        $routes = array_filter(
            array_map(static fn (RoutingRoute $route): string => $route->methods()[0].' '.$route->uri(), Route::getRoutes()->getRoutes()),
            static fn (string $route): bool => (bool) preg_match('#^\S+ api/investigations(/|$)#', $route),
        );
        $calls = self::calls();
        $this->assertEqualsCanonicalizing(array_values($routes), array_keys($calls), 'every route of the module has its line in calls(), and no other');

        $live = $announced = [];
        Event::listen('*', static function (string $name, array $payload) use (&$live, &$announced): void {
            if (($payload[0] ?? null) instanceof ShouldBroadcast) {
                $live[] = method_exists($payload[0], 'broadcastWith') ? $payload[0]->broadcastWith() : get_object_vars($payload[0]);
                $announced[$name] = true;
            }
        });
        $hidden = self::hiddenText();
        $this->assertSame(2 * 3 + 3 * 3, substr_count($hidden, self::MARK));

        $found = [];
        foreach ($calls as $route => $list) {
            [$method, $uri] = explode(' ', $route);
            foreach ($list as [$path, $data]) {
                DB::beginTransaction(); // each call on the case as setUp() made it
                $live = $this->sent = [];
                $response = $this->send($this->collaborator, $method, self::path($uri, $path), $data);
                $what = "{$route} ".json_encode($path);
                if ($response->isSuccessful() === ($route === self::OWNERS)) {
                    $found[] = "{$what}: {$response->status()} {$response->getContent()}";
                }
                foreach ([
                    'the answer' => $response->getContent(), 'a live message' => json_encode($live, JSON_THROW_ON_ERROR), 'the AI was sent it' => implode("\n", $this->sent),
                ] as $where => $text) {
                    if (str_contains($text, self::MARK) || str_contains($text, '"'.self::SENTIMENT.'"')) {
                        $found[] = "{$what}: {$where}";
                    }
                }
                if ($method !== 'GET' && self::hiddenText() !== $hidden) {
                    $found[] = "{$what}: the text was changed";
                }
                // and nothing of it is on the canvas afterwards
                if ($method !== 'GET' && $uri !== 'api/investigations/{id}' && str_contains($this->send($this->collaborator, 'GET', '/api/investigations/case/graph')->assertOk()->getContent(), self::MARK)) {
                    $found[] = "{$what}: the graph afterwards";
                }
                DB::rollBack();
            }
        }
        $this->assertSame([], $found);
        $this->assertGreaterThan(5, count($announced), 'the live messages were looked at');
    }

    #[Test]
    public function test_the_owner_is_told_all_of_it(): void
    {
        $graph = $this->send($this->owner, 'GET', '/api/investigations/case/graph')->assertOk();
        $nodes = array_column($graph->json('result.nodes'), null, 'record_id');
        $this->assertSame([self::MARK.' label', self::MARK.' notes', [self::MARK]], [$nodes['n-private']['label_override'], $nodes['n-private']['notes'], $nodes['n-private']['tags']]);
        $connections = array_column($graph->json('result.connections'), null, 'record_id');
        $this->assertSame([self::MARK, self::MARK.' label', self::SENTIMENT, 7, self::MARK.' notes'], self::text($connections['c-both']));

        $this->send($this->owner, 'PUT', '/api/investigations/case/nodes/n-private', ['x' => 5])->assertOk()
            ->assertJsonPath('result.node.label_override', self::MARK.' label')->assertJsonPath('result.node.can_access', true);
        $this->assertSame([self::MARK, self::MARK.' label', self::SENTIMENT, 7, self::MARK.' notes'],
            self::text($this->send($this->owner, 'PUT', '/api/investigations/case/connections/c-both', ['color' => '#123456'])->assertOk()->json('result.connection')));
        $this->send($this->owner, 'POST', '/api/investigations/case/ai/summarize')->assertOk();
        $this->assertStringContainsString('"relationshipType":"'.self::MARK, implode('', $this->sent));
    }

    /**
     * @param array<string, mixed> $connection
     * @return list<mixed>
     */
    private static function text(array $connection): array
    {
        return array_map(static fn (string $name): mixed => $connection[$name], ['relationship_type', 'relationship_label', 'sentiment', 'weight', 'notes']);
    }

    /** The answer to a change draws the node or connection just as the graph does: a move neither blanks nor uncovers it. */
    #[Test]
    public function test_a_change_answers_with_the_node_and_connection_the_graph_shows(): void
    {
        $graph = function (): array {
            $graph = $this->send($this->collaborator, 'GET', '/api/investigations/case/graph')->assertOk();

            return array_column([...$graph->json('result.nodes'), ...$graph->json('result.connections')], null, 'record_id');
        };
        foreach (['nodes/n-private' => ['x' => 5], 'nodes/n-gone' => ['x' => 5], 'nodes/n-public' => ['x' => 5],
            'connections/c-from' => ['color' => '#123456'], 'connections/c-both' => ['color' => '#123456'], 'connections/c-open' => ['color' => '#123456']] as $row => $change) {
            $id = explode('/', $row)[1];
            $answer = $this->send($this->collaborator, 'PUT', "/api/investigations/case/{$row}", $change)->assertOk()->json(str_starts_with($row, 'nodes') ? 'result.node' : 'result.connection');
            $shown = $graph()[$id];
            $this->assertSame($id, $answer['record_id']);
            $this->assertEquals(array_intersect_key($shown, $answer), array_intersect_key($answer, $shown), $row);
            $this->assertSame([], array_diff_key(['x' => 1, 'y' => 1, 'entity_type' => 1, 'display_label' => 1, 'can_access' => 1], str_starts_with($row, 'nodes') ? $answer : ['x' => 1, 'y' => 1, 'entity_type' => 1, 'display_label' => 1, 'can_access' => 1]));
        }
        $this->assertSame('Restricted Entity', $graph()['n-private']['display_label']);
        $this->assertSame([null, null, null, null, null], self::text($graph()['c-from']));
        $this->assertSame(['near', 'Next door', 'positive', 3, 'Same pier'], self::text($graph()['c-open']));
    }

    #[Test]
    public function test_nobody_writes_over_text_they_are_not_shown(): void
    {
        $hidden = self::hiddenText();
        $case = '/api/investigations/case';
        foreach (['label_override' => 'Mine', 'notes' => 'Mine', 'tags' => ['mine']] as $field => $text) {
            $this->send($this->collaborator, 'PUT', "{$case}/nodes/n-private", ['x' => 5, $field => $text])->assertForbidden();
            $this->send($this->collaborator, 'PUT', "{$case}/nodes/n-public", [$field => $text])->assertOk()->assertJsonPath("result.node.{$field}", $text);
        }
        foreach (['relationship_type' => 'mine', 'relationship_label' => 'Mine', 'sentiment' => 'positive', 'weight' => 2, 'notes' => 'Mine'] as $field => $text) {
            foreach (['c-from', 'c-to', 'c-both'] as $id) {
                $this->send($this->collaborator, 'PUT', "{$case}/connections/{$id}", ['color' => '#000000', $field => $text])->assertForbidden();
            }
            $this->send($this->collaborator, 'PUT', "{$case}/connections/c-open", [$field => $text])->assertOk()->assertJsonPath("result.connection.{$field}", $text);
            // nor writes it on a new connection of such a node
            $this->send($this->collaborator, 'POST', "{$case}/connections", ['from_node_id' => 'n-other', 'to_node_id' => 'n-private', $field => $text])->assertForbidden();
        }
        $this->assertSame($hidden, self::hiddenText());
        $this->assertSame(0, DB::table('investigation_nodes')->where('x', 5)->count(), 'a refused change changes nothing');
        $this->assertSame(4, DB::table('investigation_connections')->count());

        $this->send($this->owner, 'PUT', "{$case}/nodes/n-private", ['label_override' => 'Mine'])->assertOk()->assertJsonPath('result.node.label_override', 'Mine');
        $this->send($this->owner, 'PUT', "{$case}/connections/c-both", ['notes' => null])->assertOk();
        $this->assertNull(DB::table('investigation_connections')->where('record_id', 'c-both')->value('notes'));
    }

    /** The canvas the AI is asked about has every connection, by its ends alone where the caller is not shown its type. */
    #[Test]
    public function test_the_ai_is_sent_the_type_of_the_connections_the_caller_may_read_only(): void
    {
        $sent = function (IdentityUser $user): array {
            $this->sent = [];
            $this->send($user, 'POST', '/api/investigations/case/ai/analyze-suggestions')->assertOk();
            $asked = array_values(array_filter($this->sent, static fn (string $s): bool => str_starts_with($s, 'suggestMissingConnections')));
            $this->assertCount(1, $asked);

            return json_decode(substr($asked[0], strlen('suggestMissingConnections')), true, 512, JSON_THROW_ON_ERROR)[1];
        };
        $canvas = static fn (string $hidden): array => [
            ['from' => 'n-private', 'to' => 'n-public', 'type' => $hidden], ['from' => 'n-public', 'to' => 'n-gone', 'type' => 'related'],
            ['from' => 'n-private', 'to' => 'n-twin', 'type' => $hidden], ['from' => 'n-public', 'to' => 'n-other', 'type' => 'near'],
        ];

        $this->assertEqualsCanonicalizing($canvas('related'), $sent($this->collaborator));
        $this->assertEqualsCanonicalizing($canvas(self::MARK), $sent($this->owner));
    }

    /**
     * Merging moves the connections of the node that goes to the one that stays, and a connection of the
     * private node was then between two nodes the caller may read, with its text.
     */
    #[Test]
    public function test_a_suggestion_is_accepted_only_between_records_the_caller_may_read(): void
    {
        $hidden = self::hiddenText();
        foreach ([['n-public', 'n-private'], ['n-private', 'n-public'], ['n-private', 'n-twin']] as [$one, $other]) {
            $this->send($this->collaborator, 'POST', '/api/investigations/case/ai/accept-duplicate', ['keepNodeId' => $one, 'deleteNodeId' => $other])->assertForbidden();
            $this->send($this->collaborator, 'POST', '/api/investigations/case/ai/accept-connection',
                ['fromNodeId' => $one, 'toNodeId' => $other, 'relationshipType' => 'knows'])->assertForbidden();
        }
        $this->assertSame($hidden, self::hiddenText());
        $this->assertSame([6, 4], [
            DB::table('investigation_nodes')->where('deleted', 0)->count(), DB::table('investigation_connections')->where('deleted', 0)->count(),
        ], 'nothing was merged or added');

        $this->send($this->owner, 'POST', '/api/investigations/case/ai/accept-duplicate', ['keepNodeId' => 'n-private', 'deleteNodeId' => 'n-twin'])->assertOk();
        $this->assertSame(1, DB::table('investigation_nodes')->where('record_id', 'n-twin')->where('deleted', 1)->count());
    }

    /** A person who may read some of the records, on the case with a share. */
    private function guest(string ...$records): IdentityUser
    {
        $guest = $this->user('guest', ['investigations.read', 'investigations.update']);
        Investigation::findOrFail('case')->shareWith($guest, $this->owner, 'write');
        foreach ($records as $record) {
            Recorded::findOrFail($record)->shareWith($guest, $this->owner, 'read');
        }

        return $guest;
    }

    /**
     * The two nodes of a merge were asked for, the far ends of what moves with them were not (review of
     * LEAK-MAP, 2026-12-25): the connection between a private record and a duplicate moved to the node that
     * stays, and whoever could read that one and the private record was shown a text that had been hidden from
     * them; where the two were connected already, it was thrown away unseen.
     */
    #[Test]
    public function test_a_merge_moves_and_drops_only_connections_whose_both_ends_the_merger_may_read(): void
    {
        $merge = '/api/investigations/case/ai/accept-duplicate';
        $before = DB::table('investigation_connections')->orderBy('record_id')->get()->toArray();
        // may read the twin and the harbour, not the private record; and one who may read the private record, not the twin
        $merger = $this->guest('e-twin');
        Recorded::findOrFail('e-private')->shareWith($this->collaborator, $this->owner, 'read');
        $shown = fn (): mixed => array_column($this->send($this->collaborator, 'GET', '/api/investigations/case/graph')->assertOk()->json('result.connections'), 'notes', 'record_id')['c-both'];
        $this->assertNull($shown());

        // c-both (private - twin) would move to private - other: nothing connects those two
        $this->send($merger, 'POST', $merge, ['keepNodeId' => 'n-other', 'deleteNodeId' => 'n-twin'])->assertForbidden();
        // and to private - public, where c-from is already: it would be dropped
        $this->send($merger, 'POST', $merge, ['keepNodeId' => 'n-public', 'deleteNodeId' => 'n-twin'])->assertForbidden();
        $this->assertNull($shown());
        $this->assertEquals($before, DB::table('investigation_connections')->orderBy('record_id')->get()->toArray());
        $this->assertSame(0, DB::table('investigation_nodes')->where('deleted', 1)->count());

        // whoever may read all of it merges, and the text it is then shown to whom was theirs to show
        $this->send($this->owner, 'POST', $merge, ['keepNodeId' => 'n-other', 'deleteNodeId' => 'n-twin'])->assertOk()->assertJsonPath('result.transferredConnections', 1);
        $this->assertSame(self::MARK.' notes', $shown());
        $this->send($this->owner, 'POST', $merge, ['keepNodeId' => 'n-public', 'deleteNodeId' => 'n-other'])->assertOk()->assertJsonPath('result.transferredConnections', 0);
        $this->assertSame(['c-both' => 1, 'c-from' => 0, 'c-open' => 1, 'c-to' => 0], DB::table('investigation_connections')->orderBy('record_id')->pluck('deleted', 'record_id')->map(static fn (mixed $d): int => (int) $d)->all());
    }

    /** What is written on a connection moves with it, all of it. */
    #[Test]
    public function test_a_merge_keeps_what_is_written_on_the_connections_it_moves(): void
    {
        $row = static fn (string $id): array => (array) DB::table('investigation_connections')->where('record_id', $id)
            ->first(['from_node_id', 'to_node_id', 'relationship_type', 'relationship_label', 'sentiment', 'weight', 'notes', 'style', 'path_type', 'color', 'arrow_type', 'deleted']);
        $was = $row('c-open');
        $this->assertSame(['near', 'Next door', 'positive', 3, 'Same pier'], array_slice(array_values($was), 2, 5));

        $this->send($this->collaborator, 'POST', '/api/investigations/case/ai/accept-duplicate', ['keepNodeId' => 'n-third', 'deleteNodeId' => 'n-other'])->assertOk();

        $this->assertEquals(['to_node_id' => 'n-third'] + $was, $row('c-open'));
    }

    /** Removing a node or connection throws away what is written on it: not for a writer who is not shown it. */
    #[Test]
    public function test_a_node_or_connection_whose_text_the_caller_is_not_shown_is_removed_by_the_owner_only(): void
    {
        $case = '/api/investigations/case';
        $hidden = self::hiddenText();
        // the same answer for a private and for a deleted record; n-public is readable and its connections are not
        $answers = [];
        foreach (['nodes/n-private', 'nodes/n-gone', 'nodes/n-public', 'connections/c-from', 'connections/c-to', 'connections/c-both'] as $row) {
            $answers[] = $this->send($this->collaborator, 'DELETE', "{$case}/{$row}")->assertForbidden()->getContent();
        }
        $this->assertCount(1, array_unique($answers));
        $this->assertSame([0, 0], [DB::table('investigation_nodes')->where('deleted', 1)->count(), DB::table('investigation_connections')->where('deleted', 1)->count()]);
        $this->assertSame($hidden, self::hiddenText());

        // they move and resize them as before, and remove what they may read
        $this->send($this->collaborator, 'PUT', "{$case}/nodes/n-gone", ['x' => 5, 'width' => 300])->assertOk();
        $this->send($this->collaborator, 'DELETE', "{$case}/connections/c-open")->assertOk();
        $this->send($this->collaborator, 'DELETE', "{$case}/nodes/n-other")->assertOk();

        // the owner and the administrators remove any, the node of a deleted record too
        $this->send($this->owner, 'DELETE', "{$case}/nodes/n-gone")->assertOk();
        $this->send($this->admin, 'DELETE', "{$case}/connections/c-both")->assertOk();
        $this->send($this->system, 'DELETE', "{$case}/nodes/n-private")->assertOk();
        $this->assertEqualsCanonicalizing(['n-gone', 'n-other', 'n-private'], DB::table('investigation_nodes')->where('deleted', 1)->pluck('record_id')->all());
        $this->assertSame(0, DB::table('investigation_connections')->where('deleted', 0)->count());

        // one that another request took off between the find and the row lock is not found, and stays as it was left
        DB::table('investigation_connections')->where('record_id', 'c-open')->update(['deleted' => 0]);
        $raced = false;
        InvestigationConnection::retrieved(static function (InvestigationConnection $c) use (&$raced): void {
            if (! $raced && $c->record_id === 'c-open') {
                $raced = true;
                DB::table('investigation_connections')->where('record_id', 'c-open')->update(['deleted' => 1, 'notes' => 'Taken off by another']);
            }
        });
        $this->send($this->owner, 'DELETE', '/api/investigations/case/connections/c-open')->assertNotFound()->assertJsonPath('result', 'Connection not found');
        $this->assertTrue($raced);
        $this->assertSame('Taken off by another', DB::table('investigation_connections')->where('record_id', 'c-open')->value('notes'));
    }

    /**
     * A record the caller may not read, one that is deleted and an id of nothing are answered alike wherever a
     * record or its node is named: a 403 for the first told the caller that there is such a record.
     */
    #[Test]
    public function test_a_hidden_a_deleted_and_an_unknown_record_are_answered_alike(): void
    {
        $case = '/api/investigations/case';
        // also on no canvas: the bulk add said which records are on this one
        DB::table('events')->whereIn('record_id', ['e-new', 'e-newer'])->update(['is_public' => 0]);
        DB::table('events')->where('record_id', 'e-newer')->update(['deleted' => 1]);
        $answer = function (string $method, string $url, array $data): string {
            $response = $this->send($this->collaborator, $method, $url, $data);

            return $response->status().' '.$response->getContent();
        };
        foreach ([
            'add' => ['POST', "{$case}/nodes", static fn (string $id): array => ['entity_type' => 'event', 'entity_id' => $id], 404],
            'relationships' => ['GET', "{$case}/relationships/existing", static fn (string $id): array => ['entity_type' => 'event', 'entity_id' => $id], 404],
            'bulk add' => ['POST', "{$case}/nodes/bulk", static fn (string $id): array => ['entities' => [['entity_type' => 'event', 'entity_id' => $id]]], 201],
        ] as $what => [$method, $url, $data, $status]) {
            $unknown = $answer($method, $url, $data('no-such-record'));
            $this->assertStringStartsWith((string) $status, $unknown);
            $this->assertStringContainsString('Entity not found', $unknown);
            foreach (['e-private', 'e-gone', 'e-new', 'e-newer'] as $id) {
                $this->assertSame($unknown, $answer($method, $url, $data($id)), "{$what} {$id}");
            }
        }
        $this->assertSame(6, DB::table('investigation_nodes')->count());

        $gone = $answer('POST', "{$case}/ai/summarize-node", ['node_id' => 'n-gone']);
        $this->assertStringStartsWith('404', $gone);
        $this->assertSame($gone, $answer('POST', "{$case}/ai/summarize-node", ['node_id' => 'n-private']));
        $this->assertSame([], $this->sent);
        // a record they may read, on the canvas already, is named as such
        $this->assertStringContainsString('Entity already on canvas', $answer('POST', "{$case}/nodes/bulk", ['entities' => [['entity_type' => 'event', 'entity_id' => 'e-public']]]));
    }

    /**
     * Every merge of two nodes and every removal, for records that lie in any state and four kinds of caller:
     * done when the caller may read all that moves or goes (a removal also when the case or its partition is
     * theirs), else a 403 and nothing is changed. The reference is this rule and mayRead(); the moved
     * connections keep their text.
     */
    #[Test]
    public function test_every_merge_and_removal_agrees_with_the_rule_for_records_in_any_state(): void
    {
        IdentityPartition::create(['record_id' => self::P.'-2', 'name' => 'Elsewhere', 'is_active' => true]);
        $seed = (int) (getenv('PBT_SEED') ?: 20261225);
        $r = new Randomizer(new Mt19937($seed));
        $rows = static fn (string $table): array => array_map(static fn (object $row): array => (array) $row, DB::table($table)->orderBy('record_id')->get()->keyBy('record_id')->all());
        $seen = ['merged' => 0, 'merge refused' => 0, 'refused for a far end' => 0, 'moved' => 0, 'dropped' => 0, 'removed' => 0, 'removed unread' => 0, 'removal refused' => 0];
        for ($i = 0, $n = max(8, (int) ((int) (getenv('PBT_ITERATIONS') ?: 100) / 4)); $i < $n; $i++) {
            DB::beginTransaction();
            $viewer = [$this->collaborator, $this->collaborator, $this->collaborator, $this->admin, $this->system][$r->getInt(0, 4)];
            $states = $this->draw($r, $viewer, self::RECORDS);
            foreach ($states as $id => $state) { // most of them readable: a merge needs up to four that are
                if ($r->getInt(0, 9) < 6) {
                    DB::table('events')->where('record_id', $id)->update(['is_public' => true, 'deleted' => false, 'partition_id' => self::P]);
                    $states[$id] = ['public' => true, 'deleted' => false, 'elsewhere' => false] + $state;
                }
            }
            if ($viewer === $this->collaborator && $r->getInt(0, 3) === 0) { // the case is the caller's own
                DB::table('investigations')->where('record_id', 'case')->update(['created_by' => $viewer->record_id]);
                $owns = true;
            } else {
                $owns = $viewer !== $this->collaborator;
            }
            $nodes = $rows(self::NODES);
            $connections = $rows(self::CONNECTIONS);
            $may = fn (string $node): bool => $this->mayRead($viewer, $states[$nodes[$node]['entity_id']]);
            $context = "seed {$seed}, iteration {$i}, {$viewer->username}, owns ".json_encode($owns).': '.json_encode($states);
            for ($j = 0; $j < 6; $j++) {
                DB::beginTransaction();
                $goes = array_keys($nodes)[$r->getInt(0, count($nodes) - 1)];
                $keeps = array_values(array_diff(array_keys($nodes), [$goes]))[$r->getInt(0, count($nodes) - 2)];
                $its = array_filter($connections, static fn (array $c): bool => in_array($goes, [$c['from_node_id'], $c['to_node_id']], true));
                $read = array_filter($its, static fn (array $c): bool => $may($c['from_node_id']) && $may($c['to_node_id']));
                $act = ['merge', 'merge', 'node', 'connection'][$r->getInt(0, 3)];
                [$wantNodes, $wantConnections] = [$nodes, $connections];
                if ($act === 'merge') {
                    $done = $may($goes) && $may($keeps) && count($read) === count($its);
                    $pairs = array_map(static fn (array $c): array => self::pair($c['from_node_id'], $c['to_node_id']), $connections);
                    foreach (array_keys($its) as $id) {
                        $ends = array_map(static fn (string $end): string => $end === $goes ? $keeps : $end, [$connections[$id]['from_node_id'], $connections[$id]['to_node_id']]);
                        if ($ends[0] === $ends[1] || in_array(self::pair(...$ends), $pairs, true)) {
                            $wantConnections[$id]['deleted'] = 1;
                            $seen['dropped'] += (int) $done;
                        } else {
                            [$wantConnections[$id]['from_node_id'], $wantConnections[$id]['to_node_id']] = $ends;
                            $pairs[$id] = self::pair(...$ends);
                            $seen['moved'] += (int) $done;
                        }
                    }
                    $seen[$done ? 'merged' : 'merge refused']++;
                    $seen['refused for a far end'] += (int) (! $done && $may($goes) && $may($keeps));
                    $response = $this->send($viewer, 'POST', '/api/investigations/case/ai/accept-duplicate', ['keepNodeId' => $keeps, 'deleteNodeId' => $goes]);
                } else {
                    if ($act === 'connection') {
                        $goes = array_keys($connections)[$r->getInt(0, count($connections) - 1)];
                        $its = [$goes => $connections[$goes]];
                        $readable = $may($connections[$goes]['from_node_id']) && $may($connections[$goes]['to_node_id']);
                    } else {
                        $readable = $may($goes) && count($read) === count($its);
                    }
                    $done = $owns || $readable;
                    foreach (array_keys($its) as $id) {
                        $wantConnections[$id]['deleted'] = 1;
                    }
                    $seen[$done ? 'removed' : 'removal refused']++;
                    $seen['removed unread'] += (int) ($done && ! $readable);
                    $response = $this->send($viewer, 'DELETE', "/api/investigations/case/{$act}s/{$goes}");
                }
                if ($act !== 'connection') {
                    $wantNodes[$goes]['deleted'] = 1;
                }
                $what = "{$act} {$goes} ({$keeps}): {$response->status()} {$response->getContent()}, {$context}";
                $this->assertSame($done ? 200 : 403, $response->status(), $what);
                $plain = static fn (array $table): array => array_map(static fn (array $row): array => array_diff_key($row, ['updated_at' => 1, 'deleted_by' => 1]), $table);
                $this->assertEquals($plain($done ? $wantNodes : $nodes), $plain($rows(self::NODES)), $what);
                $this->assertEquals($plain($done ? $wantConnections : $connections), $plain($rows(self::CONNECTIONS)), $what);
                DB::rollBack();
            }
            DB::rollBack();
        }
        foreach ($seen as $what => $count) {
            $this->assertGreaterThan(0, $count, "non-vacuous: {$what}");
        }
    }

    /** @return array{string, string} the two ends, whichever way round */
    private static function pair(string $one, string $other): array
    {
        return [min($one, $other), max($one, $other)];
    }

    /**
     * The routes that name a record: refused for one the caller may not read.
     *
     * @param  \Closure(string): bool  $may
     * @return array<string, bool> route => refused
     */
    private function refusals(IdentityUser $viewer, \Closure $may): array
    {
        return [
            self::OWNERS => $viewer === $this->collaborator,
            'PUT api/investigations/{id}/connections/{connectionId} c-open' => ! $may('e-public') || ! $may('e-other'), // sends a text
            // a writer removes what they may read; an administrator any
            'DELETE api/investigations/{id}/nodes/{nodeId}' => $viewer === $this->collaborator && (! $may('e-public') || ! $may('e-other')),
            'DELETE api/investigations/{id}/connections/{connectionId}' => $viewer === $this->collaborator && (! $may('e-public') || ! $may('e-other')),
            'POST api/investigations/{id}/nodes' => ! $may('e-new'),
            'GET api/investigations/{id}/relationships/existing' => ! $may('e-public'),
            'POST api/investigations/{id}/ai/summarize-node' => ! $may('e-public'),
            'POST api/investigations/{id}/ai/accept-duplicate' => ! $may('e-public') || ! $may('e-other'),
            'POST api/investigations/{id}/ai/accept-connection' => ! $may('e-public') || ! $may('e-third'),
        ];
    }

    /** How a record may lie in the database: whose, public or not, shared with the viewer or not (any more), deleted, elsewhere. */
    private const STATES = ['mine' => [false, true], 'public' => [false, true], 'share' => ['none', 'live', 'expired', 'withdrawn', 'other'], 'deleted' => [false, false, false, true], 'elsewhere' => [false, false, false, true]];

    /**
     * Lays the records in the states drawn and marks every text with the id of what it is written on.
     *
     * @param  array<string, array{table: string, type: string, title: string}> $records
     * @return array<string, array<string, bool|string>> record id => its state
     */
    private function draw(Randomizer $r, IdentityUser $viewer, array $records): array
    {
        $states = [];
        foreach ($records as $id => ['table' => $table, 'type' => $type, 'title' => $title]) {
            $states[$id] = $s = array_map(static fn (array $of): mixed => $of[$r->getInt(0, count($of) - 1)], self::STATES);
            DB::table($table)->where('record_id', $id)->update([
                $title => "Mk.{$id}.", 'created_by' => ($s['mine'] ? $viewer : $this->owner)->record_id, 'is_public' => $s['public'],
                'deleted' => $s['deleted'], 'partition_id' => $s['elsewhere'] ? self::P.'-2' : self::P,
            ]);
            if ($s['share'] !== 'none') {
                DB::table('record_shares')->insert([
                    'record_id' => "share-{$id}", 'shareable_type' => $type, 'shareable_id' => $id, 'permission' => 'read', 'partition_id' => self::P,
                    'shared_with_user_id' => ($s['share'] === 'other' ? $this->owner : $viewer)->record_id, 'shared_by' => $this->owner->record_id,
                    'created_by' => $this->owner->record_id, 'deleted' => $s['share'] === 'withdrawn', 'expires_at' => $s['share'] === 'expired' ? now()->subMinute() : null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        foreach ([[self::NODES, self::NODE_TEXT], [self::CONNECTIONS, self::CONNECTION_TEXT]] as [$table, $fields]) {
            foreach (DB::table($table)->pluck('record_id') as $id) {
                DB::table($table)->where('record_id', $id)->update(array_map(static fn (string $text): string => str_replace('ID', $id, $text), $fields));
            }
        }

        return $states;
    }

    /**
     * The reference, written from the rule and not from the code: a record is read by a system user, the
     * partition's administrators, its creator, everybody when it is public and whoever it is shared with, and
     * by nobody once it is deleted, nor from another partition.
     *
     * @param array<string, bool|string> $state
     */
    private function mayRead(IdentityUser $viewer, array $state): bool
    {
        return ! $state['deleted'] && ! $state['elsewhere']
            && ($viewer !== $this->collaborator || $state['mine'] || $state['public'] || $state['share'] === 'live');
    }

    /**
     * Every route of the module, for records that lie in any state, and three kinds of viewer: what is written
     * about a record is in an answer, a live message or what the AI is sent only for whoever may read it (the reference above;
     * for a connection: both records); the graph and the case itself show them all of it; and it is
     * written only by them.
     */
    #[Test]
    public function test_every_route_agrees_with_the_rule_for_records_in_any_state(): void
    {
        IdentityPartition::create(['record_id' => self::P.'-2', 'name' => 'Elsewhere', 'is_active' => true]);
        $seed = (int) (getenv('PBT_SEED') ?: 20261224);
        $r = new Randomizer(new Mt19937($seed));
        $live = [];
        Event::listen('*', static function (string $name, array $payload) use (&$live): void {
            if (($payload[0] ?? null) instanceof ShouldBroadcast) {
                $live[] = $payload[0]->broadcastWith();
            }
        });
        $seen = ['shown' => 0, 'hidden' => 0, 'refused' => 0, 'written' => 0];
        for ($i = 0, $n = max(3, (int) ((int) (getenv('PBT_ITERATIONS') ?: 100) / 10)); $i < $n; $i++) {
            DB::beginTransaction();
            $viewer = [$this->collaborator, $this->collaborator, $this->admin, $this->system][$r->getInt(0, 3)];
            $states = $this->draw($r, $viewer, self::RECORDS);
            $context = "seed {$seed}, iteration {$i}, {$viewer->username}: ".json_encode($states);
            $nodes = $connections = [];
            foreach (DB::table(self::NODES)->get(['record_id', 'entity_id']) as $node) {
                $nodes[$node->record_id] = $this->mayRead($viewer, $states[$node->entity_id]);
            }
            foreach (DB::table(self::CONNECTIONS)->get(['record_id', 'from_node_id', 'to_node_id']) as $connection) {
                $connections[$connection->record_id] = $nodes[$connection->from_node_id] && $nodes[$connection->to_node_id];
            }
            $told = $nodes + $connections + array_map(fn (array $state): bool => $this->mayRead($viewer, $state), $states);
            $refused = $this->refusals($viewer, fn (string $record): bool => $this->mayRead($viewer, $states[$record]));
            $hidden = fn (): string => json_encode([
                DB::table(self::NODES)->whereIn('record_id', array_keys($nodes, false, true))->orderBy('record_id')->get(['record_id', ...array_keys(self::NODE_TEXT)]),
                DB::table(self::CONNECTIONS)->whereIn('record_id', array_keys($connections, false, true))->orderBy('record_id')->get(['record_id', ...array_keys(self::CONNECTION_TEXT)]),
            ], JSON_THROW_ON_ERROR);
            $before = $hidden();

            foreach (self::calls() as $route => $list) {
                [$method, $uri] = explode(' ', $route);
                foreach ($list as [$path, $data]) {
                    DB::beginTransaction();
                    $live = [];
                    $this->sent = [];
                    $response = $this->send($viewer, $method, self::path($uri, $path), $data);
                    $what = "{$route} ".json_encode($path)." ({$context})";
                    $refusal = $refused["{$route} ".implode('', $path)] ?? $refused[$route] ?? null;
                    if ($refusal !== null) {
                        $this->assertSame($refusal, ! $response->isSuccessful(), "{$what}: {$response->status()} {$response->getContent()}");
                        $seen['refused'] += (int) $refusal;
                    } elseif (! in_array($route, self::EITHER, true)) {
                        $this->assertTrue($response->isSuccessful(), "{$what}: {$response->status()} {$response->getContent()}");
                    }
                    preg_match_all('/Mk\.([\w-]+)\./', $response->getContent().json_encode($live, JSON_THROW_ON_ERROR).implode('', $this->sent), $marks);
                    foreach (array_unique($marks[1]) as $id) {
                        $this->assertTrue($told[$id], "{$id} is told: {$what}");
                        $seen['shown']++;
                    }
                    if (! in_array($method, ['GET', 'DELETE'], true)) {
                        $this->assertSame($before, $hidden(), "text the caller is not shown was changed: {$what}");
                    }
                    DB::rollBack();
                }
            }

            // nothing readable is hidden, and everything else is, on the graph and on the case
            foreach ([['/graph', 'result'], ['', 'result.investigation']] as [$url, $at]) {
                $shown = $this->send($viewer, 'GET', self::path('api/investigations/{id}', []).$url)->assertOk()->json($at);
                foreach ([['nodes', $nodes, self::NODE_TEXT], ['connections', $connections, self::CONNECTION_TEXT]] as [$key, $readable, $fields]) {
                    $this->assertCount(count($readable), $shown[$key], $context);
                    foreach ($shown[$key] as $row) {
                        foreach ($fields as $field => $text) {
                            $stored = str_replace('ID', $row['record_id'], $text);
                            $this->assertEquals($readable[$row['record_id']] ? (json_decode($stored, true) ?? $stored) : ($field === 'tags' ? [] : null), $row[$field], "{$key} {$row['record_id']} {$field}: {$context}");
                        }
                        $seen['hidden'] += (int) ! $readable[$row['record_id']];
                    }
                }
            }
            // and it is written by whoever is shown it
            foreach ([['nodes', $nodes, self::NODE_WRITES], ['connections', $connections, self::CONNECTION_WRITES]] as [$key, $readable, $writes]) {
                foreach ($readable as $id => $may) {
                    $field = array_keys($writes)[$r->getInt(0, count($writes) - 1)];
                    $response = $this->send($viewer, 'PUT', self::path('api/investigations/{id}', [])."/{$key}/{$id}", [$field => $writes[$field]]);
                    $this->assertSame($may ? 200 : 403, $response->status(), "{$key} {$id} {$field}: {$context}");
                    $seen['written'] += (int) $may;
                }
            }
            $this->assertSame($before, $hidden(), $context);
            DB::rollBack();
        }
        foreach ($seen as $what => $count) {
            $this->assertGreaterThan(0, $count, "non-vacuous: {$what}");
        }
    }
}
