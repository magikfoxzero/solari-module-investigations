<?php

namespace Tests\Feature\API;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Investigations\Controllers\InvestigationAIController;
use NewSolari\Investigations\Controllers\InvestigationsController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every action's rethrow list (`catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|
 * AuthorizationException ...) { throw $e; }`) in both controllers: an HttpResponseException, an
 * AuthenticationException or an AuthorizationException raised inside an action's try block leaves the action as
 * it is (Laravel answers it: the exception's own response, 401, 403), not logged and answered 500 by the action's
 * catch (\Exception). Nothing the actions call throws these three today, so the failure is staged (MUT-8 "Who can
 * reach a method", 2026-12-12: "it would need a staged failure" is never equivalence): the first query the action
 * runs throws it (Connection::beforeExecuting), with the action called directly, as the router would, with the
 * request. No AI provider is called (stray HTTP requests are refused).
 */
class InvestigationActionRethrowTest extends TestCase
{
    use RefreshDatabase;

    /** the exception the next query throws, while an action runs */
    private ?\Throwable $staged = null;

    /** @return array<string, array{0: \Closure(): \Throwable}> */
    public static function exceptions(): array
    {
        return [
            'HttpResponseException' => [static fn (): \Throwable => new HttpResponseException(new JsonResponse(['staged' => true], 418))],
            'AuthenticationException' => [static fn (): \Throwable => new AuthenticationException('staged')],
            'AuthorizationException' => [static fn (): \Throwable => new AuthorizationException('staged')],
        ];
    }

    #[Test]
    #[DataProvider('exceptions')]
    public function test_every_action_lets_the_exception_through(\Closure $make): void
    {
        Http::preventStrayRequests();
        $partition = IdentityPartition::create(['record_id' => 'partition-inv-rethrow', 'name' => 'Rethrow', 'description' => 't']);
        $root = IdentityUser::create([
            'record_id' => 'user-inv-rethrow-root', 'partition_id' => $partition->record_id, 'username' => 'invrethrowroot',
            'email' => 'invrethrowroot@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $root->partitions()->attach($partition->record_id);
        $root->setSystemUser(true);
        Auth::setUser($root);
        DB::connection()->beforeExecuting(function (): void {
            if ($this->staged !== null) {
                throw $this->staged;
            }
        });

        $missed = [];
        // the actions with a rethrow list on 2026-12-12: 25 and 9
        foreach ([InvestigationsController::class => 25, InvestigationAIController::class => 9] as $class => $expected) {
            $controller = app($class);
            $file = (string) (new \ReflectionClass($class))->getFileName();
            $source = file($file);
            $actions = array_values(array_filter(
                (new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC),
                static fn (\ReflectionMethod $m): bool => $m->getFileName() === $file
                    && str_contains(implode('', array_slice($source, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1)),
                        'catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException'),
            ));
            $this->assertCount($expected, $actions, $class);

            foreach ($actions as $action) {
                $args = [];
                foreach ($action->getParameters() as $parameter) {
                    $type = $parameter->getType();
                    $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : 'string';
                    if (is_a($typeName, Request::class, true)) {
                        // search needs its term; store validates its fields before its first query
                        $body = match ($action->getName()) {
                            'search' => ['q' => 'staged'],
                            'store' => ['title' => 'Staged', 'case_number' => 'STAGED-001'],
                            default => [],
                        };
                        $request = $typeName::create('/api/investigations/staged', 'POST', $body);
                        if ($request instanceof FormRequest) {
                            $request->setContainer($this->app);
                            $request->setValidator(Validator::make(['title' => 'Staged'], ['title' => 'string']));
                        }
                        $request->attributes->set('authenticated_user', $root);
                        $request->attributes->set('partition_id', $partition->record_id);
                        $request->setUserResolver(static fn () => $root);
                        $this->app->instance('request', $request);
                        $args[] = $request;
                    } elseif ($typeName === 'int') {
                        $args[] = 1;
                    } else {
                        $args[] = (string) Str::uuid();
                    }
                }
                $exception = $make();
                $this->staged = $exception;
                try {
                    $answer = $action->invokeArgs($controller, $args);
                    $missed[] = class_basename($class).'::'.$action->getName().': answered '
                        .($answer instanceof JsonResponse ? $answer->getStatusCode().' '.substr((string) $answer->getContent(), 0, 160) : get_debug_type($answer));
                } catch (\Throwable $thrown) {
                    if ($thrown !== $exception) {
                        $missed[] = class_basename($class).'::'.$action->getName().': threw '.get_class($thrown).': '.substr($thrown->getMessage(), 0, 160);
                    }
                } finally {
                    $this->staged = null;
                }
            }
        }
        $this->assertSame([], $missed);
    }
}
