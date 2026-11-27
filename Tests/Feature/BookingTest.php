<?php

namespace Modules\StratosCore\Tests\Feature;

use App\Models\Bid;
use App\Models\Flight;
use Modules\StratosCore\Tests\TestCase;

class BookingTest extends TestCase
{
    public function test_bookings_list_bids(): void
    {
        ['user' => $user, 'flight' => $flight, 'bid' => $bid] = $this->createBooking();

        $response = $this->withToken($user->api_key)->getJson('/api/stratos/flights/bookings')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.bid_id', $bid->id)
            ->assertJsonPath('0.code', $flight->airline->icao)
            ->assertJsonPath('0.number', (string) $flight->flight_number)
            ->assertJsonPath('0.departure_airport', $flight->dpt_airport_id)
            ->assertJsonPath('0.arrival_airport', $flight->arr_airport_id)
            ->assertJsonPath('0.route', ['DCT', 'ABC', 'DCT', 'DEF', 'DCT'])
            ->assertJsonPath('0.flight_level', '350')
            ->assertJsonPath('0.flight_time', 1.5)
            ->assertJsonPath('0.aircraft', null)
            ->assertJsonPath('0.aircraft_id', null)
            ->assertJsonPath('0.aircraft_changeable', true);

        $this->assertEqualsWithDelta($flight->distance->toUnit('nmi'), $response->json('0.distance'), 0.01);
    }

    public function test_ofp_without_bid_is_not_listed(): void
    {
        $this->updateSetting('simbrief.only_bids', 'false');

        ['user' => $user, 'flight' => $flight] = $this->createBooking(1, false);
        $this->createOfp(['user_id' => $user->id, 'flight_id' => $flight->id]);

        $this->withToken($user->api_key)->getJson('/api/stratos/flights/bookings')
            ->assertOk()
            ->assertJsonCount(0);

        $this->assertSame(0, Bid::where('user_id', $user->id)->count());
    }

    public function test_ofp_plan_overrides_schedule(): void
    {
        ['user' => $user, 'flight' => $flight] = $this->createBooking();
        $ofp = $this->createOfp(['user_id' => $user->id, 'flight_id' => $flight->id]);

        $fixes = [];
        foreach ($ofp->xml->getRoute() as $fix) {
            $fixes[] = (string) $fix->ident;
        }

        $response = $this->withToken($user->api_key)->getJson('/api/stratos/flights/bookings')
            ->assertOk()
            ->assertJsonPath('0.route', $fixes)
            ->assertJsonPath('0.flight_level', '160');

        $this->assertEquals(134, $response->json('0.distance'));

        $this->assertContains('BOMUP', $fixes);
    }

    public function test_expired_ofp_does_not_override_schedule(): void
    {
        $this->updateSetting('simbrief.expire_hours', '6');

        ['user' => $user, 'flight' => $flight] = $this->createBooking();
        $this->createOfp(['user_id' => $user->id, 'flight_id' => $flight->id, 'created_at' => now('UTC')->subHours(7)]);

        $this->withToken($user->api_key)->getJson('/api/stratos/flights/bookings')
            ->assertOk()
            ->assertJsonPath('0.flight_level', '350');
    }

    public function test_booking_aircraft_and_change(): void
    {
        ['user' => $user, 'flight' => $flight, 'aircraft' => $aircraft, 'bid' => $bid] = $this->createBooking(2);

        // Another subfleet the pilot's rank doesn't allow
        $other = $this->createSubfleetWithAircraft(1, $flight->dpt_airport_id);
        $flight->subfleets()->syncWithoutDetaching([$other['subfleet']->id]);
        $forbidden = $other['aircraft'][0];

        $response = $this->withToken($user->api_key)->getJson("/api/stratos/flights/bookings/{$bid->id}/aircraft")
            ->assertOk()
            ->assertJsonPath('changeable', true)
            ->assertJsonCount(2, 'aircraft')
            ->assertJsonStructure(['aircraft' => [['id', 'name', 'registration', 'icao', 'subfleet']]]);

        $ids = collect($response->json('aircraft'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing($aircraft->pluck('id')->all(), $ids);
        $this->assertNotContains($forbidden->id, $ids);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/change-aircraft', [
            'bid_id' => $bid->id,
            'aircraft_id' => $forbidden->id,
        ])->assertStatus(422)->assertJsonStructure(['message']);

        $this->assertNull($bid->fresh()->aircraft_id);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/change-aircraft', [
            'bid_id' => $bid->id,
            'aircraft_id' => $aircraft[1]->id,
        ])
            ->assertOk()
            ->assertJsonPath('bid_id', $bid->id)
            ->assertJsonPath('aircraft', $aircraft[1]->id)
            ->assertJsonPath('aircraft_id', $aircraft[1]->id);

        $this->assertSame($aircraft[1]->id, $bid->fresh()->aircraft_id);
    }

    public function test_reserved_aircraft_is_not_changeable(): void
    {
        $this->updateSetting('bids.block_aircraft', 'true');

        ['user' => $user, 'aircraft' => $aircraft, 'bid' => $bid] = $this->createBooking(2);
        $bid->update(['aircraft_id' => $aircraft[0]->id]);

        $this->withToken($user->api_key)->getJson('/api/stratos/flights/bookings')
            ->assertJsonPath('0.aircraft_changeable', false);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/change-aircraft', [
            'bid_id' => $bid->id,
            'aircraft_id' => $aircraft[1]->id,
        ])->assertStatus(422)->assertJsonStructure(['message']);
    }

    public function test_aircraft_for_unknown_bid(): void
    {
        ['bid' => $bid] = $this->createBooking();
        ['user' => $other] = $this->createBooking();

        $this->withToken($other->api_key)->getJson("/api/stratos/flights/bookings/{$bid->id}/aircraft")
            ->assertNotFound()
            ->assertJsonStructure(['message']);
    }

    public function test_unbook(): void
    {
        ['user' => $user, 'bid' => $bid] = $this->createBooking();

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/unbook', ['bid_id' => $bid->id])
            ->assertOk();

        $this->assertNull(Bid::find($bid->id));
    }

    public function test_unbook_rolls_back_when_a_later_write_fails(): void
    {
        ['user' => $user, 'bid' => $bid] = $this->createBooking();

        Flight::saving(function () {
            throw new \RuntimeException('Write failed');
        });

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/unbook', ['bid_id' => $bid->id])
            ->assertServerError();

        $this->assertNotNull(Bid::find($bid->id));
    }

    public function test_unbook_unknown_bid(): void
    {
        ['user' => $user] = $this->createBooking(1, false);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/unbook', ['bid_id' => 999999])
            ->assertNotFound()
            ->assertJsonStructure(['message']);
    }
}
