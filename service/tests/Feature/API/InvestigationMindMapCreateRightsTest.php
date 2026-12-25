<?php

namespace Tests\Feature\API;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use NewSolari\Core\Http\PartitionContext;
use NewSolari\Core\Module\ModuleRegistry;
use NewSolari\Core\Security\AtomicThrottleRequests;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\PartitionApp;
use NewSolari\Identity\Services\PartitionAppService;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Support\CreateRoute;
use NewSolari\Investigations\Support\MindMapRecord;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Applying a mind map creates records of other apps, so it asks what each app's own create route asks:
 * the module on, the app on in the partition (and not for its administrators only), the app's create
 * permission. It asked for investigations.update alone (LEAK-MAP, 2026-12-24). A node whose app does not
 * let the caller create becomes a note, as a node of a type that has no app does; whoever may not create
 * notes either gets nothing of the map.
 */
class InvestigationMindMapCreateRightsTest extends TestCase
{
    use RefreshDatabase;

    private const P = 'inv-mmr-partition';

    private const TABLES = ['people', 'places', 'entities', 'events', 'hypotheses', 'motives', 'inventory_objects', 'notes', 'investigation_nodes', 'investigation_connections'];

    private IdentityUser $editor;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->app->make(Kernel::class); // names the routes' middleware, as before any request
        IdentityPartition::create(['record_id' => self::P, 'name' => 'P', 'is_active' => true]);
        $this->editor = IdentityUser::create([
            'record_id' => 'inv-mmr-editor', 'partition_id' => self::P, 'username' => 'invmmreditor', 'email' => 'invmmreditor@example.com',
            'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->grant('investigations.update');
        Investigation::create([
            'record_id' => 'case', 'title' => 'Case', 'case_number' => 'CASE-MMR-1', 'partition_id' => self::P, 'created_by' => $this->editor->record_id, 'is_public' => false,
        ]);
    }

    private function grant(string $permission): void
    {
        $this->editor->assignPermission(Permission::create([
            'record_id' => "perm-{$permission}", 'name' => $permission, 'permission_type' => 'action', 'entity_type' => explode('.', $permission)[0], 'partition_id' => self::P,
        ]));
    }

    /** @param array<string, string> $nodes content => AI type */
    private function apply(array $nodes): TestResponse
    {
        $map = ['nodes' => [], 'connections' => []];
        foreach ($nodes as $content => $type) {
            $map['nodes'][] = ['id' => $content, 'content' => $content, 'type' => $type];
        }

        return $this->authenticateAs($this->editor->fresh(), self::P)->postJson('/api/investigations/case/ai/apply-mindmap', $map);
    }

    /** @return array<string, int> the tables that hold rows, with how many */
    private function stored(): array
    {
        return array_filter(array_combine(self::TABLES, array_map(static fn (string $table): int => DB::table($table)->count(), self::TABLES)));
    }

    #[Test]
    public function test_whoever_may_create_no_record_gets_nothing_of_the_map(): void
    {
        $this->apply(['A meeting' => 'event'])->assertForbidden()->assertJsonPath('result', 'You do not have permission to create the records of this mind map');
        $this->grant('events.create');
        // one node that may be created does not let the other through: all or nothing
        $this->apply(['A meeting' => 'event', 'A man' => 'person'])->assertForbidden();
        $this->assertSame([], $this->stored());

        $this->apply(['A meeting' => 'Event'])->assertOk()->assertJsonPath('result.nodesCreated', 1);
        $this->assertSame(['events' => 1, 'investigation_nodes' => 1], $this->stored());
        // a title that is on the canvas already creates nothing, so nothing is asked for it
        $this->apply(['A meeting' => 'person'])->assertOk()->assertJsonPath('result.nodesReused', 1);
        $this->assertSame(['events' => 1, 'investigation_nodes' => 1], $this->stored());
    }

    #[Test]
    public function test_a_node_whose_app_does_not_let_the_caller_create_becomes_a_note(): void
    {
        $this->grant('notes.create');
        $this->grant('places.create');

        $this->apply(['A meeting' => 'event', 'A pier' => 'place', 'A thought' => 'something else'])->assertOk()->assertJsonPath('result.nodesCreated', 3);

        $this->assertSame(['places' => 1, 'notes' => 2, 'investigation_nodes' => 3], $this->stored());
        $this->assertEqualsCanonicalizing(['note', 'place', 'note'], DB::table('investigation_nodes')->pluck('entity_type')->all());
        $this->assertEqualsCanonicalizing(['A meeting', 'A thought'], DB::table('notes')->pluck('title')->all());
    }

    #[Test]
    public function test_the_app_switched_off_in_the_partition_or_kept_for_its_admins_is_not_written_to(): void
    {
        $this->grant('events.create');
        $app = function (bool $on, bool $adminOnly): void {
            PartitionApp::updateOrCreate(['partition_id' => self::P, 'plugin_id' => 'events-mini-app'], ['is_enabled' => $on, 'admin_only' => $adminOnly]);
            app(PartitionAppService::class)->clearCache(self::P, 'events-mini-app');
        };
        foreach ([[false, false], [true, true]] as [$on, $adminOnly]) {
            $app($on, $adminOnly);
            $this->apply(['A meeting' => 'event'])->assertForbidden();
        }
        $this->assertSame([], $this->stored());
        $app(true, false);
        $this->apply(['A meeting' => 'event'])->assertOk();
        $this->assertSame(['events' => 1, 'investigation_nodes' => 1], $this->stored());
    }

    #[Test]
    public function test_a_module_switched_off_is_not_written_to(): void
    {
        $this->grant('events.create');
        $user = $this->editor->fresh();
        $this->assertTrue(CreateRoute::isOpen('api/events', $user, self::P));

        $registry = \Mockery::mock(ModuleRegistry::class);
        $registry->shouldReceive('isEnabled')->andReturnUsing(static fn (string $module): bool => $module !== 'events');
        $this->app->instance(ModuleRegistry::class, $registry);

        $this->assertFalse(CreateRoute::isOpen('api/events', $user, self::P));
        $this->apply(['A meeting' => 'event'])->assertForbidden();
        $this->assertSame([], $this->stored());
    }

    /**
     * A gate added to a create route counts at once, and is asked about the caller and the case's partition
     * (whatever partition is the caller's own); one that refuses on the way out refuses too. Signing in is
     * not asked again: auth.api would refuse this user, whose password must be changed.
     */
    #[Test]
    public function test_a_gate_of_the_create_route_is_asked_as_the_route_asks_it(): void
    {
        $user = $this->editor->fresh();
        $this->assertNotNull($user);
        $user->setAttribute('password_change_required', true);
        $asked = [];
        $gate = new class
        {
            public ?\Closure $answer = null;

            public function handle(Request $request, \Closure $next): mixed
            {
                return $this->answer === null ? null : ($this->answer)($request, $next);
            }
        };
        $this->app->instance('probe-gate', $gate);
        Route::post('api/probe', static fn (): string => 'made')->middleware(['auth.api', 'probe-gate']);

        $gate->answer = static function (Request $request, \Closure $next) use (&$asked): mixed {
            $asked = [$request->method(), $request->path(), $request->user(), $request->attributes->get('authenticated_user'), PartitionContext::current($request)];

            return $next($request);
        };
        $this->assertTrue(CreateRoute::isOpen('api/probe', $user, 'another-partition'));
        $this->assertSame(['POST', 'api/probe', $user, $user, 'another-partition'], $asked);

        $gate->answer = static fn (): Response => new Response('no', 403);
        $this->assertFalse(CreateRoute::isOpen('api/probe', $user, self::P));
        $gate->answer = static function (Request $request, \Closure $next): never {
            $next($request);
            abort(403);
        };
        $this->assertFalse(CreateRoute::isOpen('api/probe', $user, self::P));
    }

    /**
     * How often is not whether: the rate limit of a create route neither refuses the map (a 429 read as "may
     * not" made a note of each further record) nor counts the asking as one of the caller's calls.
     */
    #[Test]
    public function test_the_rate_limit_of_a_create_route_is_neither_asked_nor_used_up(): void
    {
        $user = $this->editor->fresh();
        $this->assertNotNull($user);
        foreach (['throttle:2,1', ThrottleRequests::class.':2,1', AtomicThrottleRequests::class.':2,1'] as $i => $limit) {
            Cache::flush(); // the limits count one address together
            Route::post("api/probe-{$i}", static fn (): string => 'made')->middleware([$limit]);
            for ($asked = 0; $asked < 4; $asked++) {
                $this->assertTrue(CreateRoute::isOpen("api/probe-{$i}", $user, self::P), $limit);
            }
            $this->assertSame([200, 200, 429], array_map(fn (): int => $this->postJson("/api/probe-{$i}")->status(), range(1, 3)), "{$limit}: both calls are left");
        }
    }

    /** Every kind of record a map may create names its app's create route, and that route asks for its create permission. */
    #[Test]
    public function test_every_kind_of_record_is_created_under_its_apps_own_gates(): void
    {
        $kinds = (new \ReflectionClassConstant(MindMapRecord::class, 'KINDS'))->getValue();
        $this->assertGreaterThan(8, count($kinds));
        $gates = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($route->methods()[0] === 'POST') {
                $gates[$route->uri()] = $route->gatherMiddleware();
            }
        }
        $user = $this->editor->fresh();
        foreach ($kinds as $type => $kind) {
            $this->assertArrayHasKey($kind['create_route'], $gates, $type);
            $create = array_values(array_filter($gates[$kind['create_route']], static fn (string $gate): bool => str_starts_with($gate, 'permission:')));
            $this->assertSame(['permission:'.(new $kind['class'])->getTable().'.create'], $create, $type);
            $this->assertCount(1, array_filter($gates[$kind['create_route']], static fn (string $gate): bool => str_starts_with($gate, 'partition.app:')), $type);
            $this->assertFalse(CreateRoute::isOpen($kind['create_route'], $user, self::P), $type);
        }
        $this->assertFalse(CreateRoute::isOpen('api/no-such-app', $user, self::P), 'an app that is not installed');

        $this->mayCreateRecords($this->editor);
        foreach ($kinds as $type => $kind) {
            $this->assertTrue(CreateRoute::isOpen($kind['create_route'], $this->editor->fresh(), self::P), $type);
        }
    }
}
