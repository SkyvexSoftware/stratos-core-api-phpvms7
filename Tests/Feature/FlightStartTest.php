<?php

namespace Modules\StratosCore\Tests\Feature;

use App\Events\PirepPrefiled;
use App\Models\Aircraft;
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

    public function test_start_without_ofp_sends_no_fares(): void
    {
        ['user' => $user, 'subfleet' => $subfleet, 'aircraft' => $aircraft, 'bid' => $bid] = $this->createBooking();
        app(FareService::class)->setForSubfleet($subfleet, Fare::factory()->create());
        $bid->update(['aircraft_id' => $aircraft[0]->id]);

        $trackingId = $this->withToken($user->api_key)->postJson('/api/stratos/flights/start', ['bid_id' => $bid->id])
            ->assertOk()
            ->json('tracking_id');

        $this->assertSame(0, PirepFare::where('pirep_id', $trackingId)->count());
        $this->assertNull(Pirep::find($trackingId)->simbrief);
    }

    public function test_start_ofp_expired_falls_back(): void
    {
        $this->updateSetting('simbrief.expire_hours', '6');

        ['user' => $user, 'flight' => $flight, 'subfleet' => $subfleet, 'aircraft' => $aircraft, 'bid' => $bid] = $this->createBooking();
        $fare = Fare::factory()->create();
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

        $this->assertSame(0, PirepFare::where('pirep_id', $trackingId)->count());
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
