<?php

namespace Modules\StratosCore\Http\Middleware;

use App\Http\Middleware\ApiAuth;
use Closure;
use Illuminate\Http\Request;

/**
 * phpVMS's API key auth, also accepting the key as a Bearer token
 */
class StratosAuth extends ApiAuth
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->bearerToken() !== null) {
            $request->headers->set('X-API-KEY', $request->bearerToken());
        }

        return parent::handle($request, $next);
    }
}
