<?php

namespace Tests\Feature\API;

use Illuminate\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\ControllerDispatcher;
use Illuminate\Routing\Contracts\ControllerDispatcher as ControllerDispatcherContract;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Controllers\InvestigationAIController;
use NewSolari\Investigations\Controllers\InvestigationsController;
use NewSolari\Investigations\Models\Investigation;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * What every investigation action (the case, its canvas, the AI tools) does when something fails
 * while it runs (the database, a service): an error it did not expect answers the action's own
 * message (500) and is logged with what the action was working on; an HTTP error keeps its
 * status; a validation error is a 422. The failure is raised by the first query the action itself
 * makes (after the route's middleware), so the action's own handling is what answers. Every routed
 * user action is in the table: one added later without an entry fails here. (channel-auth, the
 * websocket service's route, answers "not authorized" instead: InvestigationChannelAuthTest.)
 */
class InvestigationActionFailuresTest extends TestCase
{
    use RefreshDatabase;

    private const ERROR = 'injected failure';

    /** Context values that differ on every run: only their presence (a non-empty string) is checked. */
    private const VARYING = ['trace'];

    /**
     * Controller@action => [response message, log message, log context keys]
     *
     * @var array<string, array{0: string, 1: string, 2: list<string>}>
     */
    private const FAILURES = [
        'InvestigationsController@export' => ['Failed to export investigations', 'Export investigations failed', ['error']],
        'InvestigationsController@index' => ['Failed to list investigations', 'List investigations failed', ['error']],
        'InvestigationsController@search' => ['Failed to search investigations', 'Search investigations failed', ['error']],
        'InvestigationsController@statistics' => ['Failed to get statistics', 'Get investigation statistics failed', ['error']],
        'InvestigationsController@show' => ['Failed to retrieve investigation', 'Show investigation failed', ['error', 'id']],
        'InvestigationsController@getTimeline' => ['Failed to get timeline data', 'Get timeline failed', ['error']],
        'InvestigationsController@getGraph' => ['Failed to get graph data', 'Get graph failed', ['error']],
        'InvestigationsController@findExistingRelationships' => ['Failed to find relationships', 'Find existing relationships failed', ['error']],
        'InvestigationsController@store' => ['Failed to create investigation', 'Create investigation failed', ['error']],
        'InvestigationsController@update' => ['Failed to update investigation', 'Update investigation failed', ['error', 'id']],
        'InvestigationsController@updateCanvas' => ['Failed to update canvas state', 'Update canvas state failed', ['error', 'id']],
        'InvestigationsController@applyLayout' => ['Failed to apply layout', 'Apply layout failed', ['error']],
        'InvestigationsController@bulkStoreNodes' => ['Failed to add nodes', 'Bulk add nodes failed', ['error']],
        'InvestigationsController@updateNodePositions' => ['Failed to update node positions', 'Update node positions failed', ['error']],
        'InvestigationsController@storeNode' => ['Failed to add node', 'Add node failed', ['error']],
        'InvestigationsController@updateNode' => ['Failed to update node', 'Update node failed', ['error']],
        'InvestigationsController@destroyNode' => ['Failed to remove node', 'Remove node failed', ['error']],
        'InvestigationsController@storeConnection' => ['Failed to create connection', 'Create connection failed', ['error']],
        'InvestigationsController@updateConnection' => ['Failed to update connection', 'Update connection failed', ['error']],
        'InvestigationsController@destroyConnection' => ['Failed to delete connection', 'Delete connection failed', ['error']],
        'InvestigationsController@batchUpdateDrawings' => ['Failed to process drawings', 'Batch update drawings failed', ['error']],
        'InvestigationsController@storeDrawing' => ['Failed to add drawing', 'Add drawing failed', ['error', 'trace', 'investigation_id', 'request_data']],
        'InvestigationsController@updateDrawing' => ['Failed to update drawing', 'Update drawing failed', ['error']],
        'InvestigationsController@destroyDrawing' => ['Failed to delete drawing', 'Delete drawing failed', ['error']],
        'InvestigationAIController@summarizeNode' => ['Failed to summarize node. Please try again.', 'AI summarize node failed', ['error', 'trace', 'investigation_id']],
        'InvestigationAIController@summarizeFile' => ['Failed to summarize file. Please try again.', 'AI summarize file failed', ['error', 'trace', 'investigation_id']],
        'InvestigationAIController@summarizeInvestigation' => ['Failed to summarize investigation. Please try again.', 'AI summarize investigation failed', ['error', 'trace', 'investigation_id']],
        'InvestigationAIController@analyzeCorrelations' => ['Failed to analyze correlations. Please try again.', 'AI analyze correlations failed', ['error', 'trace', 'investigation_id']],
        'InvestigationAIController@generateMindMap' => ['Failed to generate mind map. Please try again.', 'AI generate mind map failed', ['error', 'trace', 'investigation_id']],
        'InvestigationAIController@applyMindMap' => ['Failed to apply mind map. Please try again.', 'AI apply mind map failed', ['error', 'trace', 'investigation_id']],
        'InvestigationAIController@analyzeSuggestions' => ['Failed to analyze suggestions. Please try again.', 'Suggestion analysis failed', ['error', 'trace', 'investigation_id']],
        'InvestigationAIController@acceptDuplicateSuggestion' => ['Failed to merge nodes. Please try again.', 'Accept duplicate suggestion failed', ['error', 'trace', 'investigation_id']],
        'InvestigationAIController@acceptConnectionSuggestion' => ['Failed to create connection. Please try again.', 'Accept connection suggestion failed', ['error', 'trace', 'investigation_id']],
        'InvestigationsController@destroy' => ['Failed to delete investigation', 'Delete investigation failed', ['error', 'id']],
    ];

    /** The failure the next query raises, once the action has started (see arm()). */
    private static ?\Throwable $armed = null;

    private static ?\Throwable $pending = null;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private Investigation $investigation;

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::$armed = null;
        self::$pending = null;

        $this->partition = IdentityPartition::create(['record_id' => 'inv-fail-p1', 'name' => 'P1', 'description' => 't']);
        $this->owner = IdentityUser::create([
            'record_id' => 'inv-fail-owner', 'partition_id' => $this->partition->record_id, 'username' => 'invfailowner',
            'email' => 'invfailowner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        foreach (['read', 'create', 'update', 'delete', 'export'] as $action) {
            $this->owner->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
                'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
                'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
            ]));
        }
        $this->investigation = Investigation::create([
            'record_id' => 'inv-fail-investigation', 'title' => 'Case', 'case_number' => 'CASE-FAIL-001',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);

        // the failure is raised by the first query after the action starts: the route's
        // middleware has run by then
        $this->app->bind(ControllerDispatcherContract::class, static fn (Container $app) => new class($app) extends ControllerDispatcher
        {
            public function dispatch(RoutingRoute $route, $controller, $method)
            {
                $parameters = $this->resolveParameters($route, $controller, $method);
                InvestigationActionFailuresTest::arm();

                return $controller->callAction($method, $parameters);
            }
        });
        DB::connection()->beforeExecuting(static function (): void {
            $failure = self::$armed;
            if ($failure !== null) {
                self::$armed = null;
                throw $failure;
            }
        });
        Log::listen(function (MessageLogged $message): void {
            $this->logged[] = [$message->level, $message->message, $message->context];
        });
    }

    public static function arm(): void
    {
        self::$armed = self::$pending;
        self::$pending = null;
    }

    #[Test]
    public function test_an_unexpected_error_in_any_action_answers_its_own_message_and_is_logged_with_what_it_worked_on(): void
    {
        $values = [
            'error' => self::ERROR, 'id' => $this->investigation->record_id,
            'investigation_id' => $this->investigation->record_id, 'request_data' => [],
        ];
        foreach ($this->routes() as $action => [$method, $uri]) {
            [$answer, $logMessage, $keys] = self::FAILURES[$action];
            $response = $this->failing($method, $uri, $action, new \RuntimeException(self::ERROR));

            $response->assertStatus(500);
            $this->assertSame(['value' => false, 'result' => $answer, 'code' => 500], $response->json(), $action);
            $errors = [];
            foreach ($this->logged as [$level, $message, $context]) {
                if ($level === 'error') {
                    unset($context['request_id']); // every log entry's (core's request context), not the action's
                    foreach (self::VARYING as $key) {
                        if (isset($context[$key]) && is_string($context[$key]) && $context[$key] !== '') {
                            $context[$key] = '(present)';
                        }
                    }
                    $errors[] = [$level, $message, $context];
                }
            }
            $expected = [];
            foreach ($keys as $key) {
                $expected[$key] = in_array($key, self::VARYING, true) ? '(present)' : $values[$key];
            }
            // the action's own entry (a core service it calls may log its own as well: store's
            // createContainerItem() logs "Failed to create meta-app container" first)
            $own = array_values(array_filter($errors, static fn (array $entry): bool => $entry[1] === $logMessage));
            $this->assertEquals([['error', $logMessage, $expected]], $own, $action);
        }
    }

    #[Test]
    public function test_an_http_error_in_any_action_keeps_its_status(): void
    {
        foreach ($this->routes() as $action => [$method, $uri]) {
            $this->failing($method, $uri, $action, new HttpException(409, 'injected conflict'))
                ->assertStatus(409);
        }
    }

    #[Test]
    public function test_a_validation_error_in_any_action_is_a_422_with_its_message(): void
    {
        foreach ($this->routes() as $action => [$method, $uri]) {
            $response = $this->failing($method, $uri, $action, ValidationException::withMessages(['injected' => 'injected invalid']));
            $response->assertStatus(422);
            $this->assertStringContainsString('injected invalid', (string) $response->getContent(), $action);
        }
    }

    #[Test]
    public function test_every_routed_user_action_has_its_failure_answer(): void
    {
        $this->assertSame(array_keys(self::FAILURES), array_keys($this->routes()));
    }

    private function failing(string $method, string $uri, string $action, \Throwable $failure): \Illuminate\Testing\TestResponse
    {
        $this->logged = [];
        self::$pending = $failure;
        // store checks its input before its first query; the others read theirs after it
        $body = $action === 'InvestigationsController@store' ? ['title' => 'Another case'] : [];
        $response = $this->authenticateAs($this->owner, $this->partition->record_id)->json($method, $uri, $body);
        // the action reached the database (else the answer above says nothing about its handling)
        $this->assertNull(self::$pending, "{$action}: the action did not start");
        $this->assertNull(self::$armed, "{$action}: the action made no query");

        return $response;
    }

    /** @return array<string, array{0: string, 1: string}> Controller@action => [method, uri], in the table's order */
    private function routes(): array
    {
        $params = [
            'id' => $this->investigation->record_id, 'nodeId' => 'node-x', 'connectionId' => 'connection-x', 'drawingId' => 'drawing-x',
        ];
        $routes = [];
        foreach (Route::getRoutes() as $route) {
            $name = ltrim($route->getActionName(), '\\'); // a route made by Route::middleware()->get() names it with a leading \
            if (! str_starts_with($name, InvestigationsController::class.'@') && ! str_starts_with($name, InvestigationAIController::class.'@')) {
                continue;
            }
            if (str_contains($route->uri(), 'channel-auth')) {
                continue; // the websocket service's route (service token), not a user action
            }
            $action = class_basename($route->getControllerClass()).'@'.$route->getActionMethod();
            $uri = preg_replace_callback('/\{(\w+)\}/', static fn (array $m): string => $params[$m[1]], $route->uri());
            $routes[$action] = [array_values(array_diff($route->methods(), ['HEAD']))[0], '/'.$uri.(str_ends_with($uri, '/search') ? '?q=case' : '')];
        }
        $ordered = [];
        foreach (array_keys(self::FAILURES) as $action) {
            if (isset($routes[$action])) {
                $ordered[$action] = $routes[$action];
                unset($routes[$action]);
            }
        }

        return $ordered + $routes;
    }
}
