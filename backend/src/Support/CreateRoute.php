<?php

namespace NewSolari\Investigations\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Router;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Http\PartitionContext;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Whether a user may create a record of another app, decided by that app's own create route: the
 * middleware in front of it is asked (the module on, the app on in the partition and not for its
 * administrators only, the create permission), so nothing of the decision is copied here and a gate
 * added to the route counts at once. Not asked: auth.api, which this request has passed, and the
 * route's rate limit: it says how often, not whether, and the asking would use the user's own calls up
 * (a 429 read as "may not" made notes of the records of a big map). No such route (the app is not
 * installed): no.
 */
final class CreateRoute
{
    public static function isOpen(string $uri, IdentityUserContract $user, string $partitionId): bool
    {
        $request = Request::create("/{$uri}", 'POST');
        $request->attributes->set('authenticated_user', $user);
        $request->attributes->set(PartitionContext::ATTRIBUTE, $partitionId);
        $request->setUserResolver(static fn (): ?Authenticatable => $user instanceof Authenticatable ? $user : null);

        $router = app(Router::class);
        $passed = false;
        try {
            /** @var list<string> $gates */
            $gates = $router->gatherRouteMiddleware($router->getRoutes()->match($request));
            /** @var list<string> $passedAlready */
            $passedAlready = $router->resolveMiddleware(['auth.api']);
            $asked = array_filter(array_diff($gates, $passedAlready), static fn (string $gate): bool => ! is_a(explode(':', $gate)[0], ThrottleRequests::class, true));
            app(Pipeline::class)->send($request)->through($asked)->then(static function () use (&$passed): Response {
                $passed = true;

                return new Response();
            });
        } catch (HttpExceptionInterface) {
            return false; // no such route, or a gate that refuses by throwing
        }

        return $passed;
    }
}
