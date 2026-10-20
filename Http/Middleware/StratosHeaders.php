<?php

namespace Modules\StratosCore\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * CORS for the Stratos renderer, which calls the airline's site directly.
 */
class StratosHeaders
{
    private const HEADERS = [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
        'Access-Control-Allow-Headers' => 'Authorization, Content-Type, Accept, X-Requested-With, X-Stratos-Version, X-Stratos-Cache',
    ];

    public function handle(Request $request, Closure $next)
    {
        $response = $request->isMethod('OPTIONS') ? response()->noContent() : $next($request);

        foreach (self::HEADERS as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }
}
