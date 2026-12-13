<?php

namespace Modules\StratosCore\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Authenticates the batch endpoint, which Skyvex Software calls with the webhook secret the
 * airline pasted into Admin > Stratos instead of a pilot's API key. Only a hash is stored.
 */
class BatchSecretAuth
{
    /** Where the hash of the webhook secret is kept, in phpVMS's key-value store */
    public const SECRET_KEY = 'stratos.batch_secret';

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    public function handle(Request $request, Closure $next)
    {
        $stored = (string) kvp(self::SECRET_KEY, '');
        $given = (string) $request->bearerToken();

        if ($stored === '' || $given === '' || ! hash_equals($stored, self::hash($given))) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        return $next($request);
    }
}
