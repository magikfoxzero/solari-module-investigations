<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use NewSolari\AIService\Contracts\AIServiceInterface;
use NewSolari\Events\Models\Event;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Investigations\Controllers\InvestigationAIController;
use NewSolari\Investigations\Models\Investigation;
use NewSolari\Investigations\Models\InvestigationNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The AI tools on a case refuse before anything reaches the AI: a missing case is not found, a
 * user without the right to change cases or without access to this one is refused, and input a
 * tool cannot use (no node, a node of another case, a node whose record is gone, no file, too few
 * nodes, missing ids) is answered as such. The AI service here fails any call.
 */
class InvestigationAIRefusalsTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $owner;

    private IdentityUser $reader;

    private IdentityUser $outsider;

    private Investigation $case;

    private InvestigationNode $node;

    private InvestigationNode $foreignNode;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'inv-ai-ref-p1', 'name' => 'P1', 'description' => 't']);
        $permission = fn (string $action): Permission => Permission::create([
            'record_id' => (string) Str::uuid(), 'name' => "investigations.{$action}", 'display_name' => "Investigations {$action}",
            'description' => "investigations.{$action}", 'permission_type' => 'action', 'entity_type' => 'investigations',
            'partition_id' => $this->partition->record_id, 'created_by' => 'system', 'updated_by' => 'system',
        ]);
        $read = $permission('read');
        $update = $permission('update');
        foreach (['owner' => [$read, $update], 'reader' => [$read], 'outsider' => [$read, $update]] as $role => $grants) {
            $this->{$role} = IdentityUser::create([
                'record_id' => "inv-ai-ref-{$role}", 'partition_id' => $this->partition->record_id, 'username' => "invairef{$role}",
                'email' => "invairef{$role}@example.com", 'password_hash' => 'password', 'is_active' => true,
            ]);
            foreach ($grants as $grant) {
                $this->{$role}->assignPermission($grant);
            }
        }
        $case = fn (string $id): Investigation => Investigation::create([
            'record_id' => $id, 'title' => 'Case', 'case_number' => 'CASE-'.strtoupper($id),
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        $this->case = $case('inv-ai-ref-case');
        $this->case->shareWith($this->reader, $this->owner, 'write'); // a write share: the missing permission is what refuses
        $other = $case('inv-ai-ref-other');
        $event = Event::create([
            'title' => 'Meeting', 'description' => 'notes', 'start_date' => '2026-03-14', 'end_date' => '2026-03-14',
            'partition_id' => $this->partition->record_id, 'created_by' => $this->owner->record_id, 'is_public' => false,
        ]);
        $this->node = InvestigationNode::create([
            'investigation_id' => $this->case->record_id, 'entity_type' => 'event', 'entity_id' => $event->record_id,
            'x' => 0, 'y' => 0, 'partition_id' => $this->partition->record_id,
        ]);
        $this->foreignNode = InvestigationNode::create([
            'investigation_id' => $other->record_id, 'entity_type' => 'event', 'entity_id' => $event->record_id,
            'x' => 0, 'y' => 0, 'partition_id' => $this->partition->record_id,
        ]);

        // any call to the AI fails the request (a Mockery mock without expectations)
        $this->app->instance(AIServiceInterface::class, \Mockery::mock(AIServiceInterface::class));
    }

    private function as(IdentityUser $user)
    {
        return $this->authenticateAs($user, $this->partition->record_id);
    }

    /** @return array<string, string> action => path under /api/investigations/{id}/ */
    private function aiRoutes(): array
    {
        $routes = [];
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with(ltrim($route->getActionName(), '\\'), InvestigationAIController::class.'@')) {
                $routes[$route->getActionMethod()] = substr($route->uri(), strlen('api/investigations/{id}/'));
            }
        }

        return $routes;
    }

    #[Test]
    public function test_every_ai_tool_checks_the_case_and_the_caller_first(): void
    {
        $routes = $this->aiRoutes();
        $this->assertCount(9, $routes);
        foreach ($routes as $action => $path) {
            $this->as($this->owner)->postJson("/api/investigations/inv-ai-ref-nope/{$path}", ['node_id' => $this->node->record_id])
                ->assertStatus(404)->assertJsonPath('result', 'Investigation not found');
            // the routes' permission middleware refuses first (403); the controller's own check is below
            $this->as($this->reader)->postJson("/api/investigations/{$this->case->record_id}/{$path}", ['node_id' => $this->node->record_id])
                ->assertStatus(403)->assertJsonPath('value', false);
            $this->as($this->outsider)->postJson("/api/investigations/{$this->case->record_id}/{$path}", ['node_id' => $this->node->record_id])
                ->assertStatus(403)->assertJsonPath('result', 'Access denied to this investigation');
        }
    }

    #[Test]
    public function test_the_controllers_own_check_refuses_a_user_who_may_not_change_cases(): void
    {
        $controller = app(InvestigationAIController::class);
        $validate = new \ReflectionMethod(InvestigationAIController::class, 'validateAccess');
        $call = function (IdentityUser $user, string $id) use ($controller, $validate) {
            $request = Request::create("/api/investigations/{$id}/ai/summarize", 'POST');
            $request->attributes->set('authenticated_user', $user);
            $request->attributes->set('partition_id', $this->partition->record_id);
            $this->app->instance('request', $request);

            return $validate->invoke($controller, $request, $id);
        };

        // called directly (no route middleware): the reader holds a write share but not investigations.update
        foreach ([$this->case->record_id, 'inv-ai-ref-nope'] as $id) {
            $refused = $call($this->reader, $id);
            $this->assertInstanceOf(JsonResponse::class, $refused, $id);
            $this->assertSame(403, $refused->getStatusCode(), $id);
            $this->assertSame(['value' => false, 'result' => 'Permission denied', 'code' => 403], $refused->getData(true), $id);
        }

        $allowed = $call($this->owner, $this->case->record_id);
        $this->assertIsArray($allowed);
        $this->assertSame($this->owner->record_id, $allowed['user']->record_id);
        $this->assertSame($this->case->record_id, $allowed['investigation']->record_id);
    }

    #[Test]
    public function test_each_ai_tool_refuses_input_it_cannot_use(): void
    {
        $base = "/api/investigations/{$this->case->record_id}/ai";
        $refused = [
            ['summarize-node', [], 422, 'Validation failed'],
            ['summarize-node', ['node_id' => $this->foreignNode->record_id], 404, 'Node not found'],
            ['summarize-file', [], 422, 'Validation failed'],
            ['generate', [], 422, 'Validation failed'],
            ['correlations', [], 422, 'At least 2 nodes are required for correlation analysis'],
            ['apply-mindmap', [], 422, 'Validation failed'],
            ['accept-duplicate', ['keepNodeId' => $this->node->record_id], 422, 'Validation failed'],
            ['accept-duplicate', ['deleteNodeId' => $this->node->record_id], 422, 'Validation failed'],
            ['accept-connection', ['fromNodeId' => $this->node->record_id], 422, 'Validation failed'],
            ['accept-connection', ['toNodeId' => $this->node->record_id], 422, 'Validation failed'],
        ];
        foreach ($refused as [$path, $body, $status, $answer]) {
            $this->as($this->owner)->postJson("{$base}/{$path}", $body)
                ->assertStatus($status)->assertJsonPath('result', $answer);
        }

        // a node whose record is gone
        Event::query()->whereKey($this->node->entity_id)->update(['deleted' => true]);
        $this->as($this->owner)->postJson("{$base}/summarize-node", ['node_id' => $this->node->record_id])
            ->assertStatus(404)->assertJsonPath('result', 'Entity not found');
    }

    /**
     * The 422 of the two accept actions names the field that is missing, as every validation refusal
     * does (MUT8-INV, 2026-12-11: mutation testing found their `errors` unchecked).
     */
    #[Test]
    public function test_an_accept_refusal_names_the_missing_field(): void
    {
        $base = "/api/investigations/{$this->case->record_id}/ai";
        foreach ([
            ['accept-duplicate', ['keepNodeId' => $this->node->record_id], 'deleteNodeId'],
            ['accept-duplicate', ['deleteNodeId' => $this->node->record_id], 'keepNodeId'],
            ['accept-connection', ['fromNodeId' => $this->node->record_id], 'toNodeId'],
            ['accept-connection', ['toNodeId' => $this->node->record_id], 'fromNodeId'],
        ] as [$path, $body, $missing]) {
            $this->as($this->owner)->postJson("{$base}/{$path}", $body)
                ->assertStatus(422)->assertJsonValidationErrors([$missing]);
        }
    }
}
