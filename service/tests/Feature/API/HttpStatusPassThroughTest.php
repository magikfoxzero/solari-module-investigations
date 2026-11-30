<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * getAuthenticatedUser() throws HttpException(401) when the request carries no user. The
 * investigations actions call it (directly, or through InvestigationAIController::validateAccess())
 * inside `try { ... } catch (\Exception)`, which turned the 401 into the action's own 500. They
 * now rethrow the HTTP exceptions (HttpExceptionInterface, HttpResponseException and Laravel's
 * authentication / authorization / validation exceptions) before the broad catch. The route
 * middleware normally rejects such a request first, so these run without it: the controller's
 * own check is what is tested.
 */
class HttpStatusPassThroughTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_without_a_user_is_401_not_500(): void
    {
        $this->withoutMiddleware()->getJson('/api/investigations')
            ->assertStatus(401)
            ->assertJsonPath('message', 'Authentication required');
    }

    public function test_ai_summarize_node_without_a_user_is_401_not_500(): void
    {
        // the 401 comes from validateAccess(), a helper the action calls inside its try
        $this->withoutMiddleware()->postJson('/api/investigations/any-investigation/ai/summarize-node', ['node_id' => 'n1'])
            ->assertStatus(401)
            ->assertJsonPath('message', 'Authentication required');
    }
}
