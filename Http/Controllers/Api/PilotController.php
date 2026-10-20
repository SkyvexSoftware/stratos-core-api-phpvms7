<?php

namespace Modules\StratosCore\Http\Controllers\Api;

use App\Contracts\Controller;
use App\Exceptions\PilotIdNotFound;
use App\Models\Enums\UserState;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Modules\StratosCore\Http\Resources\PilotResource;

class PilotController extends Controller
{
    public function __construct(private readonly UserService $users) {}

    /**
     * Sign in with an email or pilot ident. The pilot's api_key is the session token.
     */
    public function login(Request $request): JsonResponse
    {
        // phpVMS's API handler turns a ValidationException into a 400 without a message
        $validator = Validator::make($request->all(), [
            'username' => 'required|string',
            'password' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $data = $validator->validated();

        // Same budget as phpVMS's own login: 5 failed attempts a minute per username (not per IP, as X-Forwarded-For is spoofable).
        // The phpVMS API exception handler rewrites a throttle middleware's 429, so count here.
        $throttleKey = 'stratos-login|'.strtolower($data['username']);
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            return response()->json(
                ['message' => 'Too many login attempts, please try again shortly'],
                429,
                ['Retry-After' => RateLimiter::availableIn($throttleKey)]
            );
        }

        $user = $this->findUser($data['username']);
        if ($user === null || ! Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($throttleKey, 60);

            return response()->json(['message' => 'Invalid username or password'], 401);
        }

        if (! in_array($user->state, [UserState::ACTIVE, UserState::ON_LEAVE], true)) {
            return response()->json(['message' => 'Your account is not active, please contact your airline'], 401);
        }

        return response()->json(PilotResource::fromUser($user) + [
            'token' => $user->api_key,
            'expiry' => now()->addYear()->timestamp,
        ]);
    }

    /**
     * The signed in pilot's identity
     */
    public function verify(): JsonResponse
    {
        return response()->json(PilotResource::fromUser(Auth::user()));
    }

    private function findUser(string $username): ?User
    {
        if (str_contains($username, '@')) {
            return User::where('email', $username)->first();
        }

        try {
            return $this->users->findUserByPilotId($username);
        } catch (PilotIdNotFound) {
            return null;
        }
    }
}
