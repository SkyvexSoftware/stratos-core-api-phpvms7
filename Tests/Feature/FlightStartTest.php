<?php

namespace Modules\StratosCore\Tests\Feature;

use App\Events\PirepPrefiled;
use App\Models\Aircraft;
use App\Models\Enums\FareType;
use App\Models\Enums\PirepSource;
use App\Models\Enums\PirepState;
use App\Models\Fare;
use App\Models\Pirep;
use App\Models\PirepFare;
use App\Models\PirepFieldValue;
use App\Models\SimBrief;
use App\Services\FareService;
use Illuminate\Support\Facades\Event;
use Modules\StratosCore\Events\FlightStarting;
use Modules\StratosCore\Exceptions\FlightBlocked;
use Modules\StratosCore\Tests\TestCase;

class FlightStartTest extends TestCase
{
    public function test_start_prefiles_from_bid(): void
    {
        Event::fake([PirepPrefiled::class]);

        ['user' => $user, 'flight' => $flight, 'aircraft' => $aircraft, 'bid' => $bid] = $this->createBooking();
        $bid->update(['aircraft_id' => $aircraft[0]->id]);

        $response = $this->withToken($user->api_key)->postJson('/api/stratos/flights/start', ['bid_id' => $bid->id])
            ->assertOk()
            ->assertJsonMissingPath('confirmation')
            ->assertJsonMissingPath('can_override');

        $pirep = Pirep::find($response->json('tracking_id'));
        $this->assertNotNull($pirep);
        $this->assertSame($user->id, $pirep->user_id);
        $this->assertEquals($flight->id, $pirep->flight_id);
        $this->assertSame($aircraft[0]->id, $pirep->aircraft_id);
        $this->assertSame(PirepState::IN_PROGRESS, $pirep->state);
        $this->assertSame(PirepSource::ACARS, $pirep->source);
        $this->assertSame('Stratos ACARS', $pirep->source_name);
        $this->assertSame('Stratos ACARS', PirepFieldValue::where(['pirep_id' => $pirep->id, 'name' => 'Filed by'])->value('value'));
        // Block off waits for pushback, which /flights/update stamps
        $this->assertNull($pirep->getRawOriginal('block_off_time'));

        Event::assertDispatched(PirepPrefiled::class, fn (PirepPrefiled $e) => $e->pirep->id === $pirep->id);
    }

    public function test_start_uses_ofp_load(): void
    {
        ['user' => $user, 'flight' => $flight, 'subfleet' => $subfleet, 'aircraft' => $aircraft, 'bid' => $bid] = $this->createBooking();

        $fares = app(FareService::class);
        $economy = Fare::factory()->create(['code' => 'Y', 'capacity' => 150]);
        $business = Fare::factory()->create(['code' => 'J', 'capacity' => 40]);
        $fares->setForSubfleet($subfleet, $economy);
        $fares->setForSubfleet($subfleet, $business);

        // Ticket #124: the OFP's load is Y 139 / J 35
        $ofp = $this->createOfp([
            'user_id' => $user->id,
            'flight_id' => $flight->id,
            'aircraft_id' => $aircraft[1]->id,
            'fare_data' => json_encode([
                ['id' => $economy->id, 'count' => 139],
                ['id' => $business->id, 'count' => 35],
            ]),
        ]);

        $trackingId = $this->withToken($user->api_key)->postJson('/api/stratos/flights/start', ['bid_id' => $bid->id])
            ->assertOk()
            ->json('tracking_id');

        // phpVMS copies the fare's code onto the PIREP fare and drops the fare id
        $this->assertSame(139, PirepFare::where(['pirep_id' => $trackingId, 'code' => 'Y'])->value('count'));
        $this->assertSame(35, PirepFare::where(['pirep_id' => $trackingId, 'code' => 'J'])->value('count'));
        $this->assertSame($trackingId, $ofp->fresh()->pirep_id);

        // The bid has no aircraft, so the OFP's is used
        $this->assertSame($aircraft[1]->id, Pirep::find($trackingId)->aircraft_id);
    }

    public function test_start_without_ofp_loads_from_load_factors(): void
    {
        ['user' => $user, 'flight' => $flight, 'subfleet' => $subfleet, 'aircraft' => $aircraft, 'bid' => $bid] = $this->createBooking();
        $flight->update(['load_factor' => 80, 'load_factor_variance' => 0]);
        $fares = app(FareService::class);
        $fares->setForSubfleet($subfleet, Fare::factory()->create(['code' => 'Y', 'capacity' => 150, 'type' => FareType::PASSENGER]));
        $fares->setForSubfleet($subfleet, Fare::factory()->create(['code' => 'C', 'capacity' => 10000, 'type' => FareType::CARGO]));
        $bid->update(['aircraft_id' => $aircraft[0]->id]);

        $trackingId = $this->withToken($user->api_key)->postJson('/api/stratos/flights/start', ['bid_id' => $bid->id])
            ->assertOk()
            ->json('tracking_id');

        // 80% of 150 seats, then 80% of the hold left after 120 bags at 35 lb
        $this->assertSame(120, PirepFare::where(['pirep_id' => $trackingId, 'code' => 'Y'])->value('count'));
        $this->assertSame(4640, PirepFare::where(['pirep_id' => $trackingId, 'code' => 'C'])->value('count'));
        $this->assertNull(Pirep::find($trackingId)->simbrief);
    }

    public function test_start_load_factor_settings_and_cargo_factor(): void
    {
        $this->updateSetting('flights.default_load_factor', '50');
        $this->updateSetting('flights.load_factor_variance', '0');
        $this->updateSetting('flights.use_cargo_load_factor', 'true');
        $this->updateSetting('flights.default_cargo_load_factor', '25');
        $this->updateSetting('flights.cargo_load_factor_variance', '0');
        $this->updateSetting('units.weight', 'kg');

        ['user' => $user, 'flight' => $flight, 'subfleet' => $subfleet, 'aircraft' => $aircraft, 'bid' => $bid] = $this->createBooking();
        // 0 is the Dynamic Fares add-on turning static fares off, so the settings apply
        $flight->update(['load_factor' => 0, 'load_factor_variance' => 0]);
        $fares = app(FareService::class);
        $fares->setForSubfleet($subfleet, Fare::factory()->create(['code' => 'Y', 'capacity' => 100, 'type' => FareType::PASSENGER]));
        $fares->setForSubfleet($subfleet, Fare::factory()->create(['code' => 'C', 'capacity' => 5000, 'type' => FareType::CARGO]));
        $bid->update(['aircraft_id' => $aircraft[0]->id]);

        $trackingId = $this->withToken($user->api_key)->postJson('/api/stratos/flights/start', ['bid_id' => $bid->id])
            ->assertOk()
            ->json('tracking_id');

        // 50 passengers' bags at 35 lb are about 794 kg, leaving 4206 kg, 25% of it cargo
        $this->assertSame(50, PirepFare::where(['pirep_id' => $trackingId, 'code' => 'Y'])->value('count'));
        $this->assertSame(1052, PirepFare::where(['pirep_id' => $trackingId, 'code' => 'C'])->value('count'));
    }

    public function test_start_ofp_without_load_falls_back_to_load_factors(): void
    {
        ['user' => $user, 'flight' => $flight, 'subfleet' => $subfleet, 'aircraft' => $aircraft, 'bid' => $bid] = $this->createBooking();
        $flight->update(['load_factor' => 100, 'load_factor_variance' => 0]);
        app(FareService::class)->setForSubfleet($subfleet, Fare::factory()->create(['code' => 'Y', 'capacity' => 150, 'type' => FareType::PASSENGER]));

        $ofp = $this->createOfp(['user_id' => $user->id, 'flight_id' => $flight->id, 'aircraft_id' => $aircraft[0]->id]);

        $trackingId = $this->withToken($user->api_key)->postJson('/api/stratos/flights/start', ['bid_id' => $bid->id])
            ->assertOk()
            ->json('tracking_id');

        $this->assertSame(150, PirepFare::where(['pirep_id' => $trackingId, 'code' => 'Y'])->value('count'));
        $this->assertSame($trackingId, $ofp->fresh()->pirep_id);
    }

    public function test_start_ofp_expired_falls_back(): void
    {
        $this->updateSetting('simbrief.expire_hours', '6');

        ['user' => $user, 'flight' => $flight, 'subfleet' => $subfleet, 'aircraft' => $aircraft, 'bid' => $bid] = $this->createBooking();
        $flight->update(['load_factor' => 100, 'load_factor_variance' => 0]);
        $fare = Fare::factory()->create(['capacity' => 150, 'type' => FareType::PASSENGER]);
        app(FareService::class)->setForSubfleet($subfleet, $fare);
        $bid->update(['aircraft_id' => $aircraft[0]->id]);

        $ofp = $this->createOfp([
            'user_id' => $user->id,
            'flight_id' => $flight->id,
            'fare_data' => json_encode([['id' => $fare->id, 'count' => 10]]),
            'created_at' => now('UTC')->subHours(7),
        ]);

        $trackingId = $this->withToken($user->api_key)->postJson('/api/stratos/flights/start', ['bid_id' => $bid->id])
            ->assertOk()
            ->json('tracking_id');

        // The load comes from the load factor, not the expired OFP's 10
        $this->assertSame(150, PirepFare::where('pirep_id', $trackingId)->value('count'));
        $this->assertNull($ofp->fresh()->pirep_id);
        $this->assertNull(SimBrief::where('pirep_id', $trackingId)->first());
    }

    public function test_start_reuses_in_progress_pirep(): void
    {
        ['user' => $user, 'aircraft' => $aircraft, 'bid' => $bid] = $this->createBooking();
        $bid->update(['aircraft_id' => $aircraft[0]->id]);

        $first = $this->withToken($user->api_key)->postJson('/api/stratos/flights/start', ['bid_id' => $bid->id])
            ->assertOk()
            ->json('tracking_id');

        $second = $this->withToken($user->api_key)->postJson('/api/stratos/flights/start', ['bid_id' => $bid->id])
            ->assertOk()
            ->json('tracking_id');

        $this->assertSame($first, $second);
        $this->assertSame(1, Pirep::where('user_id', $user->id)->count());
    }

    public function test_start_matches_aircraft_icao(): void
    {
        ['user' => $user, 'aircraft' => $aircraft, 'bid' => $bid] = $this->createBooking();
        Aircraft::where('id', $aircraft[1]->id)->update(['icao' => 'B738']);

        $trackingId = $this->withToken($user->api_key)->postJson('/api/stratos/flights/start', [
            'bid_id' => $bid->id,
            'aircraft_icao' => 'B738',
        ])->assertOk()->json('tracking_id');

        $this->assertSame($aircraft[1]->id, Pirep::find($trackingId)->aircraft_id);
    }

    public function test_start_needs_aircraft(): void
    {
        ['user' => $user, 'bid' => $bid] = $this->createBooking();

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/start', [
            'bid_id' => $bid->id,
            'aircraft_icao' => 'ZZZZ',
        ])
            ->assertStatus(422)
            ->assertExactJson(['message' => 'Pick an aircraft for this booking in Stratos before starting.']);
    }

    public function test_start_blocked_by_listener(): void
    {
        Event::listen(FlightStarting::class, function () {
            throw new FlightBlocked('Not today');
        });

        ['user' => $user, 'aircraft' => $aircraft, 'bid' => $bid] = $this->createBooking();
        $bid->update(['aircraft_id' => $aircraft[0]->id]);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/start', ['bid_id' => $bid->id])
            ->assertStatus(422)
            ->assertExactJson(['message' => 'Not today']);

        $this->assertSame(0, Pirep::where('user_id', $user->id)->count());
    }

    public function test_start_rolls_back_when_prefile_fails(): void
    {
        Event::listen(PirepPrefiled::class, function () {
            throw new \RuntimeException('Listener failed');
        });

        ['user' => $user, 'aircraft' => $aircraft, 'bid' => $bid] = $this->createBooking();
        $bid->update(['aircraft_id' => $aircraft[0]->id]);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/start', ['bid_id' => $bid->id])
            ->assertServerError();

        // Nothing half made, so a retry prefiles from scratch instead of resuming it
        $this->assertSame(0, Pirep::where('user_id', $user->id)->count());
        $this->assertSame(0, PirepFieldValue::count());
    }

    public function test_start_listener_receives_models(): void
    {
        ['user' => $user, 'aircraft' => $aircraft, 'bid' => $bid] = $this->createBooking();
        $bid->update(['aircraft_id' => $aircraft[0]->id]);

        $seen = null;
        Event::listen(FlightStarting::class, function (FlightStarting $event) use (&$seen) {
            $seen = $event;
        });

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/start', ['bid_id' => $bid->id])
            ->assertOk();

        $this->assertSame($user->id, $seen->user->id);
        $this->assertSame($bid->id, $seen->bid->id);
    }

    public function test_start_surfaces_phpvms_checks(): void
    {
        $this->updateSetting('pilots.only_flights_from_current', 'true');

        ['user' => $user, 'aircraft' => $aircraft, 'bid' => $bid] = $this->createBooking();
        $bid->update(['aircraft_id' => $aircraft[0]->id]);
        $user->update(['curr_airport_id' => $bid->flight->arr_airport_id]);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/start', ['bid_id' => $bid->id])
            ->assertStatus(422)
            ->assertExactJson(['message' => 'Pilot is not at the departure airport']);
    }

    public function test_start_unknown_bid(): void
    {
        ['bid' => $bid] = $this->createBooking();
        ['user' => $other] = $this->createBooking(1, false);

        $this->withToken($other->api_key)->postJson('/api/stratos/flights/start', ['bid_id' => $bid->id])
            ->assertNotFound()
            ->assertJsonStructure(['message']);

        $this->withToken($other->api_key)->postJson('/api/stratos/flights/start', ['bid_id' => 999999])
            ->assertNotFound();
    }

    public function test_start_needs_bid_id(): void
    {
        ['user' => $user] = $this->createBooking(1, false);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/start', [])
            ->assertStatus(422)
            ->assertJsonStructure(['message']);
    }
}
