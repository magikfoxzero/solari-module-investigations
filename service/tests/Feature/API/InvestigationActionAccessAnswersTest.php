<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as LaravelEvent;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use NewSolari\AIService\Contracts\AIServiceInterface;
use NewSolari\AIService\Exceptions\AIServiceException;
use NewSolari\Core\Security\CheckPermission;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Controllers\InvestigationsController;
use NewSolari\Investigations\Events\NodeAdded;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every case action answers for itself: a case that does not exist is not found (404), a case
 * the caller may not open is refused (403 "Permission denied"), a caller without the app's
 * permission is refused by the action too (the routes' permission middleware answers first, so
 * it is taken out for that test: the action's own refusal holds whatever middleware a route puts
 * in front of it), and input an action cannot use is answered with its own 400 or 404. An AI
 * client that fails before the suggestion analysis starts is answered 503 if a retry may help,
 * else 400, with the client's message (the analysis itself absorbs the clients' failures).
 */
class InvestigationActionAccessAnswersTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private IdentityUser $other;

    private IdentityUser $none;

    private Investigation $case;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'inv-acc-p1', 'name' => 'P1', 'description' => 't']);
        $permissions = [];
        foreach (['read', 'create', 'update', 'delete', 'export'] as $action) {
            $permissions[] = Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]);
        }
        foreach (['owner' => true, 'other' => true, 'none' => false] as $role => $granted) {
            $this->{$role} = IdentityUser::create([
                'record_id' => "inv-acc-{$role}", 'partition_id' => $this->partition->record_id, 'username' => "invacc{$role}",
                'email' => "invacc{$role}@example.com", 'password_hash' => 'password', 'is_active' => true,
            ]);
            foreach ($granted ? $permissions : [] as $permission) {
                $this->{$role}->assignPermission($permission);
            }
        }
        $this->case = Investigation::create([
            'record_id' => 'inv-acc-case', 'title' => 'Case', 'case_number' => 'C-1', 'status' => 'open',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
    }

    #[Test]
    public function test_every_case_action_answers_an_unknown_case_as_not_found(): void
    {
        foreach ($this->caseRoutes('inv-unknown') as $action => [$method, $uri]) {
            $this->assertAnswer([404, 'Investigation not found'], $this->as($this->owner)->json($method, $uri, []), $action);
        }
    }

    #[Test]
    public function test_every_case_action_refuses_a_member_who_may_not_open_the_case(): void
    {
        foreach ($this->caseRoutes($this->case->record_id) as $action => [$method, $uri]) {
            $this->assertAnswer([403, 'Permission denied'], $this->as($this->other)->json($method, $uri, []), $action);
        }
        $this->assertNotNull(Investigation::find($this->case->record_id));
    }

    #[Test]
    public function test_the_list_search_statistics_export_and_create_refuse_a_user_without_the_permission(): void
    {
        $this->withoutMiddleware(CheckPermission::class);

        foreach ([
            'index' => ['GET', '/api/investigations'],
            'search' => ['GET', '/api/investigations/search?q=Case'],
            'statistics' => ['GET', '/api/investigations/stats'],
            'export' => ['GET', '/api/investigations/export'],
            'store' => ['POST', '/api/investigations'],
        ] as $action => [$method, $uri]) {
            $this->assertAnswer([403, 'Permission denied'], $this->as($this->none)->json($method, $uri, ['title' => 'New']), $action);
        }
        $this->assertSame(1, Investigation::count());
    }

    #[Test]
    public function test_input_an_action_cannot_use_is_answered_with_its_own_message(): void
    {
        $base = "/api/investigations/{$this->case->record_id}";
        $many = static fn (int $n, array $item): array => array_fill(0, $n, $item);
        foreach ([
            ['POST', "{$base}/nodes", [], [400, 'entity_type and entity_id are required']],
            ['POST', "{$base}/nodes", ['entity_type' => 'bogus', 'entity_id' => 'x'], [400, 'Invalid entity type']],
            ['POST', "{$base}/nodes", ['entity_type' => 'event', 'entity_id' => 'event-missing'], [404, 'Entity not found']],
            ['DELETE', "{$base}/nodes/node-missing", [], [404, 'Node not found']],
            ['DELETE', "{$base}/connections/connection-missing", [], [404, 'Connection not found']],
            ['POST', "{$base}/nodes/bulk", ['entities' => 'x'], [400, 'Invalid entities data']],
            ['POST', "{$base}/nodes/bulk", ['entities' => $many(101, ['entity_type' => 'event', 'entity_id' => 'e'])], [400, 'Too many entities in batch (max 100)']],
            ['PUT', "{$base}/nodes/positions", ['positions' => 'x'], [400, 'Invalid positions data']],
            ['PUT', "{$base}/nodes/positions", ['positions' => $many(501, ['id' => 'n', 'x' => 0, 'y' => 0])], [400, 'Too many positions in batch (max 500)']],
            ['GET', "{$base}/relationships/existing", [], [400, 'entity_type and entity_id are required']],
            ['GET', "{$base}/relationships/existing?entity_type=bogus&entity_id=x", [], [400, 'Invalid entity type']],
            ['PUT', "{$base}/drawings/batch", ['drawings' => 'x'], [400, 'Invalid drawings data']],
            ['PUT', "{$base}/drawings/batch", ['drawings' => $many(101, ['tool' => 'pen'])], [400, 'Too many drawings in batch (max 100)']],
        ] as [$method, $uri, $body, $expected]) {
            $this->assertAnswer($expected, $this->as($this->owner)->json($method, $uri, $body), "{$method} {$uri}");
        }

        $this->assertAnswer(
            [400, 'Invalid layout type. Valid types: freeform, grid, timeline, hierarchical, radial, force-directed'],
            $this->as($this->owner)->postJson("{$base}/layout", ['layout_type' => 'bogus']),
            'applyLayout',
        );
    }

    #[Test]
    public function test_a_case_export_keeps_only_the_status_asked_for(): void
    {
        Investigation::create([
            'record_id' => 'inv-acc-closed', 'title' => 'Closed case', 'case_number' => 'C-2', 'status' => 'closed',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);

        $response = $this->as($this->owner)->getJson('/api/investigations/export?status=closed&format=json');

        $response->assertStatus(200);
        $this->assertStringContainsString('Closed case', (string) $response->getContent());
        $this->assertStringNotContainsString('"Case"', (string) $response->getContent());
    }

    #[Test]
    public function test_deleting_a_case_logs_who_deletes_which_case(): void
    {
        Log::spy();

        $this->as($this->owner)->deleteJson("/api/investigations/{$this->case->record_id}")->assertStatus(200);

        Log::shouldHaveReceived('info')->with('Calling deleteContainerItem', [
            'investigation_id' => $this->case->record_id,
            'user_id' => $this->owner->record_id,
        ])->once();
    }

    #[Test]
    public function test_a_node_restored_and_then_removed_meanwhile_is_answered_as_not_found(): void
    {
        $event = Event::create([
            'title' => 'Harbour meeting', 'description' => 'x', 'start_date' => '2026-01-01', 'end_date' => '2026-01-01',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => true,
        ]);
        $node = InvestigationNode::create([
            'investigation_id' => $this->case->record_id, 'entity_type' => 'event', 'entity_id' => $event->record_id,
            'x' => 0, 'y' => 0, 'partition_id' => $this->partition->record_id,
        ]);
        $node->delete();
        // another request removes the row for good between the restore and the answer's read
        LaravelEvent::listen(NodeAdded::class, static fn (NodeAdded $added) => DB::table('investigation_nodes')->where('record_id', $node->record_id)->delete());

        $this->assertAnswer([404, 'Node not found'], $this->as($this->owner)->postJson("/api/investigations/{$this->case->record_id}/nodes", [
            'entity_type' => 'event', 'entity_id' => $event->record_id,
        ]), 'storeNode');
        $this->assertSame(0, DB::table('investigation_nodes')->where('record_id', $node->record_id)->count());
    }

    #[Test]
    public function test_an_ai_client_that_cannot_start_the_suggestion_analysis_is_answered_with_its_own_message(): void
    {
        $uri = "/api/investigations/{$this->case->record_id}/ai/analyze-suggestions";
        foreach ([[false, 400], [true, 503]] as [$retryable, $status]) {
            $this->app->bind(AIServiceInterface::class, static fn () => throw new AIServiceException('client failure', 'The AI service is not set up', $retryable));

            $this->assertAnswer([$status, 'The AI service is not set up'], $this->as($this->owner)->postJson($uri), $retryable ? 'retryable' : 'not retryable');
        }
    }

    /** @param array{0: int, 1: string} $expected */
    private function assertAnswer(array $expected, \Illuminate\Testing\TestResponse $response, string $what): void
    {
        $this->assertSame(['value' => false, 'result' => $expected[1], 'code' => $expected[0]], $response->json(), $what);
        $response->assertStatus($expected[0]);
    }

    /** @return array<string, array{0: string, 1: string}> every case action of the controller: action => [method, uri] */
    private function caseRoutes(string $caseId): array
    {
        $params = ['id' => $caseId, 'nodeId' => 'node-x', 'connectionId' => 'connection-x', 'drawingId' => 'drawing-x'];
        $routes = ['destroy' => ['DELETE', "/api/investigations/{$caseId}"]];
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->getActionName(), InvestigationsController::class.'@') && str_contains($route->uri(), '{id}')) {
                $uri = '/'.preg_replace_callback('/\{(\w+)\}/', static fn (array $m): string => $params[$m[1]], $route->uri());
                $routes[$route->getActionMethod()] = [array_values(array_diff($route->methods(), ['HEAD']))[0], $uri];
            }
        }
        $this->assertCount(20, $routes);

        return $routes;
    }

    private function as(IdentityUser $user): static
    {
        return $this->authenticateAs($user, $this->partition->record_id);
    }
}
