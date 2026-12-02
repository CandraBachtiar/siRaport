<?php

namespace App\Http\Middleware;

use App\Services\HomeroomAuthorizationService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureGuruHasCurrentHomeroomWorkspace
{
    public function __construct(private HomeroomAuthorizationService $authorization) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || $this->authorization->classesForCurrentManagement($user)->isEmpty()) {
            abort(403);
        }

        return $next($request);
    }
}
