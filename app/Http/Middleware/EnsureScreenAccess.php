<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Libera a rota somente para quem tem acesso à tela informada, ex.: `screen:release`. Com várias telas
 * (`screen:settings,raw`), basta ter acesso a uma delas.
 */
class EnsureScreenAccess
{
    /**
     * @param  Closure(Request): (Response)  $next
     *
     * @throws AuthorizationException
     */
    public function handle(Request $request, Closure $next, string ...$screens): Response
    {
        if (count($screens) === 1) {
            Gate::authorize('access-screen', $screens[0]);
        } elseif (! collect($screens)->contains(fn (string $screen): bool => Gate::allows('access-screen', $screen))) {
            throw new AuthorizationException;
        }

        return $next($request);
    }
}
