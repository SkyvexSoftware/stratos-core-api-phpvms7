<?php

namespace Modules\StratosCore\Tests\Feature;

use App\Events\AcarsUpdate;
use App\Events\PirepStatusChange;
use App\Events\PirepUpdated;
use App\Models\Acars;
use App\Models\Enums\AcarsType;
use App\Models\Enums\PirepState;
use App\Models\Enums\PirepStatus;
use App\Models\Pirep;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Modules\StratosCore\Events\FlightUpdating;
use Modules\StratosCore\Tests\TestCase;

class FlightUpdateTest extends TestCase
{
    private function createFlightPirep(User $user, array $attrs = []): Pirep
    {
        return Pirep::factory()->create(array_merge([
            'user_id' => $user->id,
            'airline_id' => $user->airline_id,
            'state' => PirepState::IN_PROGRESS,
            'status' => PirepStatus::BOARDING,
        ], $attrs));
    }

    private function payload(Pirep $pirep, array $extra = []): array
    {
        return array_merge([
            'uuid' => $pirep->id,
            'bid_id' => 1,
            'phase' => 'CRUISE',
            'latitude' => 51.47,
            'longitude' => -0.45,
            'heading' => 270,
            'altitude' => 35000,
            'ground_speed' => 450,
            'distance_remaining' => 1200,
            'time_remaining' => 9000,
        ], $extra);
    }

    public function test_update_sets_status_and_position(): void
    {
        $user = User::factory()->create();
        $pirep = $this->createFlightPirep($user);
        Pirep::where('id', $pirep->id)->update(['updated_at' => Carbon::now()->subHour()]);

        Event::fake([PirepUpdated::class, PirepStatusChange::class, AcarsUpdate::class]);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/update', $this->payload($pirep))
            ->assertSuccessful();

        $pirep->refresh();
        $this->assertSame(PirepStatus::ENROUTE, $pirep->status);
        $this->assertTrue($pirep->updated_at->isAfter(Carbon::now()->subMinute()));

        $acars = Acars::where('pirep_id', $pirep->id)->get();
        $this->assertCount(1, $acars);
        $this->assertSame(AcarsType::FLIGHT_PATH, $acars[0]->type);
        $this->assertEquals(51.47, $acars[0]->lat);
        $this->assertEquals(-0.45, $acars[0]->lon);
        $this->assertEquals(35000, $acars[0]->altitude_msl);
        $this->assertSame(450, $acars[0]->gs);

        Event::assertDispatched(PirepUpdated::class);
        Event::assertDispatched(PirepStatusChange::class);
        Event::assertDispatched(AcarsUpdate::class);
    }

    public function test_update_listener_receives_pirep(): void
    {
        $user = User::factory()->create();
        $pirep = $this->createFlightPirep($user);

        $seen = null;
        Event::listen(FlightUpdating::class, function (FlightUpdating $e) use (&$seen) {
            $seen = ['status' => $e->pirep->status, 'pirep' => $e->pirep->id];
        });

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/update', $this->payload($pirep))
            ->assertSuccessful();

        $this->assertSame(PirepStatus::BOARDING, $seen['status']);
        $this->assertEquals($pirep->id, $seen['pirep']);
    }

    public function test_update_unknown_phase_leaves_status(): void
    {
        $user = User::factory()->create();
        $pirep = $this->createFlightPirep($user);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/update', $this->payload($pirep, ['phase' => 'UNKNOWN']))
            ->assertSuccessful();

        $this->assertSame(PirepStatus::BOARDING, $pirep->fresh()->status);
        $this->assertSame(1, Acars::where('pirep_id', $pirep->id)->count());
    }

    public function test_update_unknown_tracking_id(): void
    {
        $user = User::factory()->create();

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/update', ['uuid' => 'nope', 'phase' => 'CRUISE'])
            ->assertNotFound()
            ->assertJson(['message' => 'PIREP not found']);
    }

    public function test_update_other_users_pirep(): void
    {
        $user = User::factory()->create();
        $pirep = $this->createFlightPirep(User::factory()->create());

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/update', $this->payload($pirep))
            ->assertNotFound();

        $this->assertSame(PirepStatus::BOARDING, $pirep->fresh()->status);
    }

    public function test_update_cancelled_by_cron(): void
    {
        $user = User::factory()->create();
        $pirep = $this->createFlightPirep($user, ['state' => PirepState::CANCELLED]);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/update', $this->payload($pirep))
            ->assertStatus(409)
            ->assertJson(['state' => 3]);
    }

    public function test_update_filed(): void
    {
        $user = User::factory()->create();
        $pirep = $this->createFlightPirep($user, ['state' => PirepState::PENDING]);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/update', $this->payload($pirep))
            ->assertStatus(409)
            ->assertJson(['state' => 1]);
    }

    public function test_update_paused_pirep_accepted(): void
    {
        $user = User::factory()->create();
        $pirep = $this->createFlightPirep($user, ['state' => PirepState::PAUSED]);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/update', $this->payload($pirep))
            ->assertSuccessful();
    }

    public function test_block_off_waits_for_pushback_and_stamps_once(): void
    {
        $user = User::factory()->create();
        $pirep = $this->createFlightPirep($user, ['block_off_time' => null, 'block_on_time' => null]);

        // Paused at the gate before pushback
        $this->withToken($user->api_key)->postJson('/api/stratos/flights/update', $this->payload($pirep, ['phase' => 'PAUSED']))
            ->assertSuccessful();
        $this->assertNull($pirep->fresh()->getRawOriginal('block_off_time'));

        Carbon::setTestNow('2026-10-24 01:00:00');
        $this->withToken($user->api_key)->postJson('/api/stratos/flights/update', $this->payload($pirep, ['phase' => 'PUSH_BACK']))
            ->assertSuccessful();

        Carbon::setTestNow('2026-10-24 01:10:00');
        $this->withToken($user->api_key)->postJson('/api/stratos/flights/update', $this->payload($pirep, ['phase' => 'TAXI']))
            ->assertSuccessful();

        $this->assertSame('2026-10-24 01:00:00', $pirep->fresh()->block_off_time->format('Y-m-d H:i:s'));
        $this->assertNull($pirep->fresh()->getRawOriginal('block_on_time'));
        Carbon::setTestNow();
    }

    public function test_block_off_from_airborne_start(): void
    {
        $user = User::factory()->create();
        $pirep = $this->createFlightPirep($user, ['block_off_time' => null, 'block_on_time' => null]);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/update', $this->payload($pirep, ['phase' => 'CRUISE']))
            ->assertSuccessful();

        $this->assertNotNull($pirep->fresh()->getRawOriginal('block_off_time'));
    }

    public function test_block_on_at_first_deboarding(): void
    {
        $user = User::factory()->create();
        $pirep = $this->createFlightPirep($user, ['block_off_time' => '2026-10-24 01:00:00', 'block_on_time' => null]);

        Carbon::setTestNow('2026-10-24 03:00:00');
        $this->withToken($user->api_key)->postJson('/api/stratos/flights/update', $this->payload($pirep, ['phase' => 'DEBOARDING']))
            ->assertSuccessful();

        Carbon::setTestNow('2026-10-24 03:05:00');
        $this->withToken($user->api_key)->postJson('/api/stratos/flights/update', $this->payload($pirep, ['phase' => 'DEBOARDING']))
            ->assertSuccessful();

        $pirep->refresh();
        $this->assertSame('2026-10-24 03:00:00', $pirep->block_on_time->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-24 01:00:00', $pirep->block_off_time->format('Y-m-d H:i:s'));
        Carbon::setTestNow();
    }

    public function test_update_stores_streamed_fields_on_position(): void
    {
        $user = User::factory()->create();
        $pirep = $this->createFlightPirep($user);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/update', $this->payload($pirep, [
            'altitude_agl' => 34120.5,
            'indicated_airspeed' => 281,
            'vertical_speed' => -1200,
        ]))->assertSuccessful();

        $acars = Acars::where('pirep_id', $pirep->id)->first();
        $this->assertEquals(34120.5, $acars->altitude_agl);
        $this->assertSame(281, $acars->ias);
        $this->assertEquals(-1200, $acars->vs);
    }
}
