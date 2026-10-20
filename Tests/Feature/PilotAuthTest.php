<?php

namespace Modules\StratosCore\Tests\Feature;

use App\Models\Enums\UserState;
use App\Models\Rank;
use App\Models\User;
use Modules\StratosCore\Tests\TestCase;

class PilotAuthTest extends TestCase
{
    public function test_verify_returns_required_fields(): void
    {
        $user = User::factory()->create();

        $response = $this->withToken($user->api_key)->getJson('/api/stratos/pilot/verify')
            ->assertOk()
            ->assertJsonPath('db_id', $user->id)
            ->assertJsonPath('pilot_id', $user->ident)
            ->assertJsonStructure(['first_name', 'last_name', 'email', 'rank', 'rank_level', 'rank_image', 'avatar', 'profile_url']);

        $this->assertNotEmpty($response->json('first_name'));
    }

    public function test_rank_level_counts_the_ranks_below_the_pilots(): void
    {
        // The contract's 0-based tier: how many ranks need fewer hours than the pilot's
        Rank::query()->delete();
        $first = Rank::factory()->create(['hours' => 0]);
        Rank::factory()->create(['hours' => 50]);
        $third = Rank::factory()->create(['hours' => 200]);

        $this->withToken(User::factory()->create(['rank_id' => $first->id])->api_key)
            ->getJson('/api/stratos/pilot/verify')->assertJsonPath('rank_level', 0);

        $this->withToken(User::factory()->create(['rank_id' => $third->id])->api_key)
            ->getJson('/api/stratos/pilot/verify')->assertJsonPath('rank_level', 2);
    }

    public function test_verify_rejects_unknown_key(): void
    {
        $this->withToken('nope')->getJson('/api/stratos/pilot/verify')
            ->assertStatus(401)
            ->assertJsonPath('error.http_code', 'Unauthorized');
    }

    public function test_verify_rejects_inactive_user(): void
    {
        $user = User::factory()->create(['state' => UserState::SUSPENDED]);

        $this->withToken($user->api_key)->getJson('/api/stratos/pilot/verify')
            ->assertStatus(401)
            ->assertJsonPath('error.http_code', 'Unauthorized');
    }

    public function test_login_returns_api_key_as_token(): void
    {
        $user = User::factory()->create(['password' => bcrypt('secret-pass')]);

        $response = $this->postJson('/api/stratos/pilot/login', ['username' => $user->email, 'password' => 'secret-pass'])
            ->assertOk()
            ->assertJsonPath('token', $user->api_key)
            ->assertJsonPath('db_id', $user->id)
            ->assertJsonPath('pilot_id', $user->ident);

        $this->assertEqualsWithDelta(now()->addYear()->timestamp, $response->json('expiry'), 60);
    }

    public function test_login_accepts_pilot_ident(): void
    {
        $user = User::factory()->create(['password' => bcrypt('secret-pass')]);

        $this->postJson('/api/stratos/pilot/login', ['username' => $user->ident, 'password' => 'secret-pass'])
            ->assertOk()
            ->assertJsonPath('token', $user->api_key);
    }

    public function test_login_wrong_password(): void
    {
        $user = User::factory()->create(['password' => bcrypt('secret-pass')]);

        $this->postJson('/api/stratos/pilot/login', ['username' => $user->email, 'password' => 'wrong'])
            ->assertStatus(401)
            ->assertJson(['message' => 'Invalid username or password']);
    }

    public function test_login_rejects_inactive_user(): void
    {
        $user = User::factory()->create(['state' => UserState::SUSPENDED, 'password' => bcrypt('secret-pass')]);

        $this->postJson('/api/stratos/pilot/login', ['username' => $user->email, 'password' => 'secret-pass'])
            ->assertStatus(401)
            ->assertJsonStructure(['message']);
    }

    public function test_verify_accepts_user_on_leave(): void
    {
        $user = User::factory()->create(['state' => UserState::ON_LEAVE]);

        $this->withToken($user->api_key)->getJson('/api/stratos/pilot/verify')->assertOk();
    }

    public function test_preflight_succeeds_without_a_token(): void
    {
        $this->call('OPTIONS', '/api/stratos/pilot/verify')
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS')
            ->assertHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type, Accept, X-Requested-With, X-Stratos-Version, X-Stratos-Cache');
    }

    public function test_authenticated_responses_carry_cors_header(): void
    {
        $user = User::factory()->create();

        $this->withToken($user->api_key)->getJson('/api/stratos/pilot/verify')
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*');
    }

    public function test_login_is_throttled_after_five_attempts(): void
    {
        $body = ['username' => 'nobody@example.com', 'password' => 'wrong'];

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/stratos/pilot/login', $body)->assertStatus(401);
        }

        $this->postJson('/api/stratos/pilot/login', $body)
            ->assertStatus(429)
            ->assertJsonStructure(['message']);
    }

    public function test_login_throttle_ignores_forwarded_for_rotation(): void
    {
        $body = ['username' => 'Rotator@example.com', 'password' => 'wrong'];

        for ($i = 0; $i < 5; $i++) {
            $this->withHeader('X-Forwarded-For', '10.0.0.'.$i)
                ->postJson('/api/stratos/pilot/login', $body)->assertStatus(401);
        }

        $this->withHeader('X-Forwarded-For', '10.0.0.99')
            ->postJson('/api/stratos/pilot/login', ['username' => 'rotator@example.com', 'password' => 'x'])
            ->assertStatus(429);
    }

    public function test_login_without_password_is_a_422_with_message(): void
    {
        $this->postJson('/api/stratos/pilot/login', ['username' => 'someone@example.com'])
            ->assertStatus(422)
            ->assertJsonStructure(['message']);
    }
}
