<?php

namespace Modules\StratosCore\Tests\Feature;

use App\Events\PirepStatusChange;
use App\Models\Aircraft;
use App\Models\Airport;
use App\Models\Bid;
use App\Models\Enums\FlightType;
use App\Models\Enums\PirepState;
use App\Models\Enums\PirepStatus;
use App\Models\Flight;
use App\Models\Pirep;
use App\Models\PirepField;
use App\Models\PirepFieldValue;
use App\Services\FlightService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Modules\StratosCore\Tests\TestCase;
use Nwidart\Modules\Facades\Module;
use PHPUnit\Framework\Attributes\DataProvider;

class DiversionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        setting_save('pireps.handle_diversion', true);
        setting_save('general.auto_airport_lookup', false);

        // The same on an install that has vmsACARS and one that doesn't
        Module::shouldReceive('find')->with('VMSAcars')->andReturnNull()->byDefault();
    }

    /**
     * A flight from YBBN to YMML in progress, with YSSY in phpVMS to divert to
     *
     * @return array{user: \App\Models\User, pirep: Pirep, bid: Bid, subfleet: \App\Models\Subfleet, flight: Flight, aircraft: \Illuminate\Support\Collection}
     */
    private function startFlight(): array
    {
        $booking = $this->createBooking();

        Airport::factory()->create(['id' => 'YBBN', 'lat' => -27.3842, 'lon' => 153.1175]);
        Airport::factory()->create(['id' => 'YMML', 'lat' => -37.6733, 'lon' => 144.8433]);
        Airport::factory()->create(['id' => 'YSSY', 'lat' => -33.9461, 'lon' => 151.1772]);

        $booking['flight']->update([
            'dpt_airport_id' => 'YBBN',
            'arr_airport_id' => 'YMML',
            'callsign' => '12AB',
            'flight_type' => FlightType::SCHED_CARGO,
        ]);
        $booking['user']->update(['curr_airport_id' => 'YBBN']);
        Aircraft::whereIn('id', $booking['aircraft']->pluck('id'))->update(['airport_id' => 'YBBN']);
        $booking['bid']->update(['aircraft_id' => $booking['aircraft'][0]->id]);

        $trackingId = $this->withToken($booking['user']->api_key)
            ->postJson('/api/stratos/flights/start', ['bid_id' => $booking['bid']->id])
            ->assertOk()
            ->json('tracking_id');

        return $booking + ['pirep' => Pirep::find($trackingId)];
    }

    private function complete(array $flight, mixed $diversion = [], array $extra = []): void
    {
        if (is_array($diversion)) {
            $diversion += [
                'planned_arrival' => 'YMML',
                'actual_arrival' => 'YSSY',
                'latitude' => -33.9461,
                'longitude' => 151.1772,
                'reason' => 'weather',
                'reason_label' => 'Weather',
                'reason_text' => null,
            ];
        }

        $this->withToken($flight['user']->api_key)->postJson('/api/stratos/flights/complete', $extra + [
            'tracking_id' => $flight['pirep']->id,
            'status' => 'diverted',
            'flight_time' => 1.5,
            'landing_rate' => -142,
            'fuel_used' => 5000,
            'block_fuel' => 9000,
            'simulator_version' => 'MSFS 2024',
            'diversion' => $diversion,
        ])->assertNoContent();
    }

    private function fieldValue(Pirep $pirep, string $name): ?string
    {
        return PirepFieldValue::where(['pirep_id' => $pirep->id, 'name' => $name])->value('value');
    }

    private function repositioning(): \Illuminate\Support\Collection
    {
        return Flight::where('route_code', PirepStatus::DIVERTED)->get();
    }

    private function assertFiledAt(string $airport, string $status, Pirep $pirep): void
    {
        $pirep->refresh();
        $this->assertContains($pirep->state, [PirepState::PENDING, PirepState::ACCEPTED]);
        $this->assertSame($airport, $pirep->arr_airport_id);
        $this->assertSame($status, $pirep->status);
    }

    public function test_a_diversion_moves_the_arrival_aircraft_and_pilot(): void
    {
        $flight = $this->startFlight();
        $this->complete($flight);

        $this->assertFiledAt('YSSY', PirepStatus::DIVERTED, $flight['pirep']);
        $this->assertSame('YMML', $flight['pirep']->alt_airport_id);
        $this->assertSame('YSSY', $flight['user']->fresh()->curr_airport_id);
        $this->assertSame('YSSY', $flight['aircraft'][0]->fresh()->airport_id);
        $this->assertNull(Bid::find($flight['bid']->id));

        $this->assertSame('YSSY', $this->fieldValue($flight['pirep'], 'Diversion Airport'));
        $this->assertSame('Weather', $this->fieldValue($flight['pirep'], 'Diversion Reason'));

        // Off unless the airline turns it on
        $this->assertCount(0, $this->repositioning());
    }

    public function test_an_accepted_diversion_stays_diverted(): void
    {
        $flight = $this->startFlight();
        $flight['user']->rank->update(['auto_approve_acars' => true]);
        $this->complete($flight);

        $this->assertFiledAt('YSSY', PirepStatus::DIVERTED, $flight['pirep']);
        $this->assertSame(PirepState::ACCEPTED, $flight['pirep']->state);
        $this->assertSame('YSSY', $flight['user']->fresh()->curr_airport_id);
        $this->assertSame('YSSY', $flight['aircraft'][0]->fresh()->airport_id);
    }

    public function test_the_pilots_own_reason_is_kept(): void
    {
        $flight = $this->startFlight();
        $this->complete($flight, ['reason' => 'other', 'reason_label' => 'Other', 'reason_text' => ' Bird strike ']);

        $this->assertSame('Bird strike', $this->fieldValue($flight['pirep'], 'Diversion Reason'));
    }

    public function test_the_fields_are_stored_when_only_defined_ones_are_kept(): void
    {
        kvp_save('stratos.store_all_fields', '0');

        $flight = $this->startFlight();
        $this->complete($flight);

        $this->assertSame('YSSY', $this->fieldValue($flight['pirep'], 'Diversion Airport'));
        $this->assertSame('Weather', $this->fieldValue($flight['pirep'], 'Diversion Reason'));
    }

    public function test_an_additional_field_cannot_replace_the_diversion_airport(): void
    {
        PirepField::create(['name' => 'Diversion airport']);

        $flight = $this->startFlight();
        $this->complete($flight, [], ['additional_fields' => ['diversion-airport' => 'none', 'landing_ias' => 132]]);

        $this->assertFiledAt('YSSY', PirepStatus::DIVERTED, $flight['pirep']);
        $this->assertSame(['YSSY'], PirepFieldValue::where(['pirep_id' => $flight['pirep']->id, 'slug' => 'diversion-airport'])->pluck('value')->all());
        $this->assertSame('132', $this->fieldValue($flight['pirep'], 'landing_ias'));
    }

    public function test_the_repositioning_flight(): void
    {
        kvp_save('stratos.create_repositioning_flights', '1');

        $flight = $this->startFlight();
        $this->complete($flight);

        $this->assertFiledAt('YSSY', PirepStatus::DIVERTED, $flight['pirep']);
        $this->assertCount(1, $this->repositioning());

        $repositioning = $this->repositioning()->first();
        $this->assertSame('YSSY', $repositioning->dpt_airport_id);
        $this->assertSame('YMML', $repositioning->arr_airport_id);
        $this->assertSame($flight['flight']->airline_id, $repositioning->airline_id);
        $this->assertSame($flight['flight']->flight_number, $repositioning->flight_number);
        $this->assertSame('12AB', $repositioning->callsign);
        $this->assertSame(FlightType::SCHED_CARGO, $repositioning->flight_type);
        $this->assertSame($flight['user']->id, $repositioning->user_id);
        $this->assertTrue($repositioning->active);
        $this->assertTrue($repositioning->visible);
        $this->assertSame([$flight['subfleet']->id], $repositioning->subfleets->pluck('id')->all());

        // Sydney to Melbourne is about 381 nm, an hour and a half or so
        $this->assertEqualsWithDelta(381, $repositioning->distance->internal(), 3);
        $this->assertEqualsWithDelta(85, $repositioning->flight_time, 10);
    }

    public function test_no_second_flight_when_one_already_goes_there(): void
    {
        kvp_save('stratos.create_repositioning_flights', '1');

        $flight = $this->startFlight();
        $existing = Flight::factory()->create([
            'airline_id' => $flight['flight']->airline_id,
            'dpt_airport_id' => 'YSSY',
            'arr_airport_id' => 'YMML',
        ]);
        $existing->subfleets()->sync([$flight['subfleet']->id]);

        $this->complete($flight);

        $this->assertFiledAt('YSSY', PirepStatus::DIVERTED, $flight['pirep']);
        $this->assertCount(0, $this->repositioning());
    }

    public function test_phpvms_refusing_a_duplicate_does_not_stop_the_filing(): void
    {
        kvp_save('stratos.create_repositioning_flights', '1');

        // The same repositioning flight, for another subfleet
        $flight = $this->startFlight();
        Flight::factory()->create([
            'airline_id' => $flight['flight']->airline_id,
            'flight_number' => $flight['flight']->flight_number,
            'route_code' => PirepStatus::DIVERTED,
            'route_leg' => null,
            'days' => null,
            'dpt_airport_id' => 'YSSY',
            'arr_airport_id' => 'YMML',
        ]);

        $this->complete($flight);

        $this->assertFiledAt('YSSY', PirepStatus::DIVERTED, $flight['pirep']);
        $this->assertCount(1, $this->repositioning());
    }

    public function test_returning_to_the_departure_needs_no_repositioning_flight(): void
    {
        kvp_save('stratos.create_repositioning_flights', '1');

        $flight = $this->startFlight();
        $this->complete($flight, ['actual_arrival' => 'YBBN']);

        $this->assertFiledAt('YBBN', PirepStatus::DIVERTED, $flight['pirep']);
        $this->assertCount(0, $this->repositioning());
    }

    #[DataProvider('vmsAcarsFreeFlights')]
    public function test_one_repositioning_flight_with_vmsacars_installed(string $freeFlightsDisabled, int $flightTime): void
    {
        kvp_save('stratos.create_repositioning_flights', '1');

        $flight = $this->startFlight();

        if (! Schema::hasTable('vmsacars_config')) {
            Schema::create('vmsacars_config', function (Blueprint $table) {
                $table->string('id')->primary();
                $table->string('name');
                $table->string('value');
            });
        }
        DB::table('vmsacars_config')->updateOrInsert(['id' => 'disable_free_flights'], ['name' => 'Disable free flights', 'value' => $freeFlightsDisabled]);
        Module::shouldReceive('find')->with('VMSAcars')->andReturn(new \stdClass);

        $this->complete($flight);

        $this->assertFiledAt('YSSY', PirepStatus::DIVERTED, $flight['pirep']);
        $this->assertCount(1, $this->repositioning());

        // phpVMS's own has a placeholder time of one minute
        $this->assertEqualsWithDelta($flightTime, $this->repositioning()->first()->flight_time, $flightTime === 1 ? 0 : 10);
    }

    public static function vmsAcarsFreeFlights(): array
    {
        return [
            'phpVMS creates it' => ['1', 1],
            'the module creates it' => ['0', 85],
        ];
    }

    public function test_nothing_moves_when_phpvms_does_not_handle_diversions(): void
    {
        setting_save('pireps.handle_diversion', false);
        kvp_save('stratos.create_repositioning_flights', '1');

        $flight = $this->startFlight();
        $this->complete($flight);

        $this->assertFiledAt('YMML', PirepStatus::ARRIVED, $flight['pirep']);
        $this->assertSame('YSSY', $this->fieldValue($flight['pirep'], 'Diversion Airport'));
        $this->assertSame('Weather', $this->fieldValue($flight['pirep'], 'Diversion Reason'));
        $this->assertCount(0, $this->repositioning());
    }

    public function test_an_airport_phpvms_does_not_have(): void
    {
        kvp_save('stratos.create_repositioning_flights', '1');

        $flight = $this->startFlight();
        $this->complete($flight, ['actual_arrival' => 'YZZZ']);

        $this->assertFiledAt('YMML', PirepStatus::ARRIVED, $flight['pirep']);
        $this->assertSame('YZZZ', $this->fieldValue($flight['pirep'], 'Diversion Airport'));
        $this->assertCount(0, $this->repositioning());
        $this->assertNull(Airport::find('YZZZ'));
    }

    public function test_the_nightly_cleanup_keeps_the_flight_until_the_aircraft_moves(): void
    {
        kvp_save('stratos.create_repositioning_flights', '1');

        $flight = $this->startFlight();
        $flight['user']->rank->update(['auto_approve_acars' => true]);
        $this->complete($flight);

        app(FlightService::class)->removeExpiredRepositionFlights();
        $this->assertCount(1, $this->repositioning());

        $flight['aircraft'][0]->fresh()->update(['airport_id' => 'YMML']);
        app(FlightService::class)->removeExpiredRepositionFlights();
        $this->assertCount(0, $this->repositioning());
    }

    public function test_a_failure_after_filing_leaves_the_pirep_filed(): void
    {
        kvp_save('stratos.create_repositioning_flights', '1');

        $flight = $this->startFlight();
        $this->partialMock(FlightService::class, fn ($mock) => $mock->shouldReceive('createFlight')->once()->andThrow(new \TypeError('Broken')));

        $this->complete($flight);

        $this->assertFiledAt('YSSY', PirepStatus::DIVERTED, $flight['pirep']);
        $this->assertCount(0, $this->repositioning());
    }

    public function test_a_failing_status_listener_does_not_cost_the_flight(): void
    {
        kvp_save('stratos.create_repositioning_flights', '1');

        $flight = $this->startFlight();
        Event::listen(PirepStatusChange::class, function (PirepStatusChange $event) {
            if ($event->pirep->status === PirepStatus::DIVERTED) {
                throw new \RuntimeException('Discord is down');
            }
        });

        $this->complete($flight);

        $this->assertFiledAt('YSSY', PirepStatus::DIVERTED, $flight['pirep']);
        $this->assertCount(1, $this->repositioning());
    }

    #[DataProvider('unusableDiversions')]
    public function test_an_unusable_diversion_still_files(mixed $diversion, ?string $reason): void
    {
        kvp_save('stratos.create_repositioning_flights', '1');

        $flight = $this->startFlight();
        $this->complete($flight, $diversion);

        $this->assertFiledAt('YMML', PirepStatus::ARRIVED, $flight['pirep']);
        $this->assertNull($this->fieldValue($flight['pirep'], 'Diversion Airport'));
        $this->assertSame($reason, $this->fieldValue($flight['pirep'], 'Diversion Reason'));
        $this->assertCount(0, $this->repositioning());
    }

    public static function unusableDiversions(): array
    {
        return [
            'missing' => [null, null],
            'not an object' => ['YSSY', null],
            'no airport' => [['actual_arrival' => null], 'Weather'],
            'airport is a list' => [['actual_arrival' => ['YSSY']], 'Weather'],
            'the booked arrival' => [['actual_arrival' => 'ymml'], 'Weather'],
            'no usable values' => [['actual_arrival' => ' ', 'reason' => 5, 'reason_label' => [], 'reason_text' => ['x']], null],
        ];
    }

    public function test_a_partial_diversion_still_moves(): void
    {
        $flight = $this->startFlight();
        $this->complete($flight, ['actual_arrival' => ' yssy ', 'reason' => 'weather', 'reason_label' => null, 'latitude' => 'x']);

        $this->assertFiledAt('YSSY', PirepStatus::DIVERTED, $flight['pirep']);
        $this->assertSame('weather', $this->fieldValue($flight['pirep'], 'Diversion Reason'));
    }

    public function test_a_completed_flight_ignores_diversion_details(): void
    {
        $flight = $this->startFlight();
        $this->complete($flight, [], ['status' => 'completed']);

        $this->assertFiledAt('YMML', PirepStatus::ARRIVED, $flight['pirep']);
        $this->assertNull($this->fieldValue($flight['pirep'], 'Diversion Airport'));
        $this->assertNull($this->fieldValue($flight['pirep'], 'Diversion Reason'));
    }
}
