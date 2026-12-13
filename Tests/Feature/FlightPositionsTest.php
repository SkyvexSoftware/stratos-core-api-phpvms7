<?php

namespace Modules\StratosCore\Tests\Feature;

use App\Models\Acars;
use App\Models\Enums\PirepState;
use App\Models\Enums\PirepStatus;
use App\Models\Pirep;
use App\Models\User;
use Illuminate\Support\Carbon;
use Modules\StratosCore\Http\Middleware\BatchSecretAuth;
use Modules\StratosCore\Tests\TestCase;

class FlightPositionsTest extends TestCase
{
    private const SECRET = 'whsec_test_secret';

    private function withSecret(): static
    {
        kvp_save(BatchSecretAuth::SECRET_KEY, BatchSecretAuth::hash(self::SECRET));

        return $this->withToken(self::SECRET);
    }

    private function createFlightPirep(User $user, array $attrs = []): Pirep
    {
        return Pirep::factory()->create(array_merge([
            'user_id' => $user->id,
            'airline_id' => $user->airline_id,
            'state' => PirepState::IN_PROGRESS,
            'status' => PirepStatus::BOARDING,
        ], $attrs));
    }

    private function position(Pirep $pirep, string $recordedAt, array $extra = []): array
    {
        return array_merge([
            'recorded_at' => $recordedAt,
            'uuid' => $pirep->id,
            'phase' => 'CRUISE',
            'latitude' => 51.47,
            'longitude' => -0.45,
            'heading' => 270,
            'altitude' => 35000,
            'ground_speed' => 450,
        ], $extra);
    }

    public function test_it_needs_the_secret(): void
    {
        $body = ['sent_at' => '2026-12-13T10:00:15Z', 'flights' => []];

        // No secret set on the install
        $this->postJson('/api/stratos/flights/positions', $body)->assertUnauthorized();
        $this->withToken('anything')->postJson('/api/stratos/flights/positions', $body)->assertUnauthorized();

        kvp_save(BatchSecretAuth::SECRET_KEY, BatchSecretAuth::hash(self::SECRET));

        $this->postJson('/api/stratos/flights/positions', $body)->assertUnauthorized();
        $this->withToken('wrong')->postJson('/api/stratos/flights/positions', $body)->assertUnauthorized();
        $this->withToken(self::SECRET)->postJson('/api/stratos/flights/positions', $body)->assertOk();
    }

    public function test_a_pilot_api_key_does_not_open_it(): void
    {
        $user = User::factory()->create();
        $this->withSecret();

        $this->flushHeaders()->withToken($user->api_key)
            ->postJson('/api/stratos/flights/positions', ['flights' => []])->assertUnauthorized();
    }

    public function test_an_empty_batch_is_the_test_call(): void
    {
        $this->withSecret()->postJson('/api/stratos/flights/positions', ['sent_at' => '2026-12-13T10:00:15Z', 'flights' => []])
            ->assertOk()
            ->assertExactJson(['results' => []]);
    }

    public function test_it_writes_positions_with_their_recorded_times_and_touches_once(): void
    {
        $user = User::factory()->create();
        $pirep = $this->createFlightPirep($user);
        Pirep::where('id', $pirep->id)->update(['updated_at' => Carbon::now()->subHour()]);

        $this->withSecret()->postJson('/api/stratos/flights/positions', [
            'flights' => [[
                'uuid' => $pirep->id,
                'pilot_id' => $user->id,
                'positions' => [
                    $this->position($pirep, '2026-12-13T09:59:47Z', ['latitude' => 51.0]),
                    $this->position($pirep, '2026-12-13T10:00:02Z', ['latitude' => 51.1, 'altitude_agl' => 1200]),
                ],
            ]],
        ])->assertOk()->assertExactJson(['results' => [['uuid' => $pirep->id, 'status' => 'ok']]]);

        $acars = Acars::where('pirep_id', $pirep->id)->orderBy('created_at')->get();
        $this->assertCount(2, $acars);
        $this->assertEquals(51.0, $acars[0]->lat);
        $this->assertSame('2026-12-13 09:59:47', $acars[0]->created_at->utc()->format('Y-m-d H:i:s'));
        $this->assertEquals(51.1, $acars[1]->lat);
        $this->assertSame('2026-12-13 10:00:02', $acars[1]->created_at->utc()->format('Y-m-d H:i:s'));
        $this->assertEquals(1200, $acars[1]->altitude_agl);

        $pirep->refresh();
        $this->assertSame(PirepStatus::ENROUTE, $pirep->status);
        $this->assertTrue($pirep->updated_at->isAfter(Carbon::now()->subMinute()));
    }

    public function test_a_paused_flight_is_still_written(): void
    {
        $user = User::factory()->create();
        $pirep = $this->createFlightPirep($user, ['state' => PirepState::PAUSED]);

        $this->withSecret()->postJson('/api/stratos/flights/positions', [
            'flights' => [['uuid' => $pirep->id, 'pilot_id' => $user->id, 'positions' => [$this->position($pirep, '2026-12-13T10:00:02Z')]]],
        ])->assertOk()->assertJsonPath('results.0.status', 'ok');

        $this->assertSame(1, Acars::where('pirep_id', $pirep->id)->count());
    }

    public function test_another_pilots_flight_is_not_found(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $pirep = $this->createFlightPirep($owner);

        $this->withSecret()->postJson('/api/stratos/flights/positions', [
            'flights' => [
                ['uuid' => $pirep->id, 'pilot_id' => $other->id, 'positions' => [$this->position($pirep, '2026-12-13T10:00:02Z')]],
                ['uuid' => 'does-not-exist', 'pilot_id' => $owner->id, 'positions' => []],
            ],
        ])->assertOk()->assertExactJson(['results' => [
            ['uuid' => $pirep->id, 'status' => 'not_found'],
            ['uuid' => 'does-not-exist', 'status' => 'not_found'],
        ]]);

        $this->assertSame(0, Acars::where('pirep_id', $pirep->id)->count());
    }

    public function test_a_null_pilot_skips_the_ownership_check(): void
    {
        $pirep = $this->createFlightPirep(User::factory()->create());

        $this->withSecret()->postJson('/api/stratos/flights/positions', [
            'flights' => [['uuid' => $pirep->id, 'pilot_id' => null, 'positions' => [$this->position($pirep, '2026-12-13T10:00:02Z')]]],
        ])->assertOk()->assertJsonPath('results.0.status', 'ok');

        $this->assertSame(1, Acars::where('pirep_id', $pirep->id)->count());
    }

    public function test_a_flight_no_longer_in_progress_is_reported_with_its_state(): void
    {
        $user = User::factory()->create();
        $pirep = $this->createFlightPirep($user, ['state' => PirepState::ACCEPTED]);

        $this->withSecret()->postJson('/api/stratos/flights/positions', [
            'flights' => [['uuid' => $pirep->id, 'pilot_id' => $user->id, 'positions' => [$this->position($pirep, '2026-12-13T10:00:02Z')]]],
        ])->assertOk()->assertExactJson(['results' => [
            ['uuid' => $pirep->id, 'status' => 'not_in_progress', 'state' => PirepState::ACCEPTED],
        ]]);

        $this->assertSame(0, Acars::where('pirep_id', $pirep->id)->count());
    }

    public function test_a_mixed_batch_gives_one_result_per_flight(): void
    {
        $user = User::factory()->create();
        $live = $this->createFlightPirep($user);
        $filed = $this->createFlightPirep($user, ['state' => PirepState::PENDING]);
        $broken = $this->createFlightPirep($user);

        $response = $this->withSecret()->postJson('/api/stratos/flights/positions', [
            'flights' => [
                ['uuid' => $live->id, 'pilot_id' => $user->id, 'positions' => [$this->position($live, '2026-12-13T10:00:02Z')]],
                ['uuid' => $filed->id, 'pilot_id' => $user->id, 'positions' => [$this->position($filed, '2026-12-13T10:00:02Z')]],
                // A recorded_at that can't be read fails this flight only
                ['uuid' => $broken->id, 'pilot_id' => $user->id, 'positions' => [$this->position($broken, 'not a time')]],
                ['uuid' => 'missing', 'pilot_id' => $user->id, 'positions' => []],
            ],
        ])->assertOk();

        $response->assertJsonCount(4, 'results')
            ->assertJsonPath('results.0.status', 'ok')
            ->assertJsonPath('results.1.status', 'not_in_progress')
            ->assertJsonPath('results.2.status', 'error')
            ->assertJsonPath('results.3.status', 'not_found');
        $this->assertNotEmpty($response->json('results.2.message'));

        $this->assertSame(1, Acars::where('pirep_id', $live->id)->count());
        $this->assertSame(0, Acars::where('pirep_id', $filed->id)->count());
    }
}
