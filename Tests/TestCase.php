<?php

namespace Modules\StratosCore\Tests;

use App\Models\Bid;
use App\Models\Flight;
use App\Models\SimBrief;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Modules\StratosCore\Providers\EventServiceProvider;
use Modules\StratosCore\Providers\RouteServiceProvider;
use Modules\StratosCore\Providers\StratosCoreServiceProvider;
use Tests\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    private string $kvpPath;

    protected function setUp(): void
    {
        parent::setUp();

        // The app boots against an empty database, so nwidart skips the module's
        // providers. Register them now that the base TestCase has enabled the module.
        $this->app->register(StratosCoreServiceProvider::class);
        $this->app->register(EventServiceProvider::class);
        $this->app->register(RouteServiceProvider::class);

        Artisan::call('module:migrate', ['module' => 'StratosCore', '--force' => true]);

        // phpVMS's key-value store is a file, so keep the tests out of the install's own
        $this->kvpPath = tempnam(sys_get_temp_dir(), 'stratos-kvp');
        config(['phpvms.kvp_storage_path' => $this->kvpPath]);
    }

    protected function tearDown(): void
    {
        @unlink($this->kvpPath);

        parent::tearDown();
    }

    /**
     * A pilot at the departure airport of a flight they may fly, with a subfleet of
     * aircraft parked there, and a bid on that flight unless $withBid is false
     *
     * @return array{user: User, flight: Flight, subfleet: \App\Models\Subfleet, aircraft: \Illuminate\Support\Collection, bid: ?Bid}
     */
    protected function createBooking(int $aircraftCount = 2, bool $withBid = true): array
    {
        $flight = Flight::factory()->create(['route' => 'DCT ABC DCT DEF DCT', 'level' => 350, 'flight_time' => 90]);
        $subfleet = $this->createSubfleetWithAircraft($aircraftCount, $flight->dpt_airport_id);
        $rank = $this->createRank(0, [$subfleet['subfleet']->id]);
        $flight->subfleets()->syncWithoutDetaching([$subfleet['subfleet']->id]);

        $user = User::factory()->create([
            'airline_id' => $flight->airline_id,
            'rank_id' => $rank->id,
            'curr_airport_id' => $flight->dpt_airport_id,
        ]);

        $bid = $withBid ? Bid::create(['user_id' => $user->id, 'flight_id' => $flight->id]) : null;

        return [
            'user' => $user,
            'flight' => $flight,
            'subfleet' => $subfleet['subfleet'],
            'aircraft' => $subfleet['aircraft'],
            'bid' => $bid,
        ];
    }

    /**
     * A SimBrief OFP generated from phpVMS's sample briefing
     */
    protected function createOfp(array $attrs): SimBrief
    {
        return SimBrief::factory()->create(array_merge([
            'ofp_xml' => file_get_contents(base_path('tests/data/simbrief/briefing.xml')),
            'fare_data' => '[]',
        ], $attrs));
    }
}
