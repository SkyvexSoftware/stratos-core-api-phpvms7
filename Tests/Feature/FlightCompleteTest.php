<?php

namespace Modules\StratosCore\Tests\Feature;

use App\Events\PirepFiled;
use App\Models\Acars;
use App\Models\Bid;
use App\Models\Enums\AcarsType;
use App\Models\Enums\FareType;
use App\Models\Enums\PirepState;
use App\Models\Fare;
use App\Models\Pirep;
use App\Models\PirepFare;
use App\Models\PirepField;
use App\Models\PirepFieldValue;
use App\Models\SimBrief;
use App\Models\User;
use App\Services\FareService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Modules\StratosCore\Events\FlightCompleting;
use Modules\StratosCore\Events\LandingReportStored;
use Modules\StratosCore\Exceptions\FlightBlocked;
use Modules\StratosCore\Models\LandingReport;
use Modules\StratosCore\Tests\TestCase;

class FlightCompleteTest extends TestCase
{
    /**
     * Start a flight from a booking the way Stratos does
     *
     * @return array{user: User, pirep: Pirep, bid: Bid, subfleet: \App\Models\Subfleet, flight: \App\Models\Flight}
     */
    private function startFlight(?callable $beforeStart = null): array
    {
        $booking = $this->createBooking();
        $booking['bid']->update(['aircraft_id' => $booking['aircraft'][0]->id]);

        if ($beforeStart !== null) {
            $beforeStart($booking);
        }

        $trackingId = $this->withToken($booking['user']->api_key)
            ->postJson('/api/stratos/flights/start', ['bid_id' => $booking['bid']->id])
            ->assertOk()
            ->json('tracking_id');

        return $booking + ['pirep' => Pirep::find($trackingId)];
    }

    private function payload(Pirep $pirep, array $extra = []): array
    {
        return array_merge([
            'tracking_id' => $pirep->id,
            'bid_id' => 1,
            'status' => 'completed',
            'flight_time' => 1.5,
            'landing_rate' => -142,
            'fuel_used' => 5000,
            'block_fuel' => 9000,
            'zfw' => 120000,
            'simulator_version' => 'MSFS 2024',
            'comments' => [],
            'history' => [
                ['time' => 1760000000, 'latitude' => 51.47, 'longitude' => -0.45, 'alt' => 0, 'gs' => 0],
                ['time' => 1760001800, 'latitude' => 52.0, 'longitude' => 1.0, 'alt' => 35000, 'gs' => 450],
                ['time' => 1760005400, 'latitude' => 52.31, 'longitude' => 4.76, 'alt' => 0, 'gs' => 10],
            ],
            'flight_log' => [
                ['timestamp' => '2026-10-20T01:00:00.000Z', 'event' => 'Engines started'],
                ['timestamp' => '2026-10-20T02:30:00.000Z', 'event' => 'Touched down at -142 fpm'],
            ],
            'landing_report' => [
                'version' => 1,
                'compositeScore' => 88,
                'grade' => 'A',
                'touchdown' => [
                    'latitude' => 52.3105,
                    'longitude' => 4.7683,
                    'gForce' => 1.21,
                    'landingRateFpm' => -142,
                ],
            ],
        ], $extra);
    }

    public function test_complete_files_pirep(): void
    {
        ['user' => $user, 'pirep' => $pirep, 'bid' => $bid] = $this->startFlight();

        // Listened to rather than faked, so phpVMS's own PirepFiled listeners (bid removal) still run
        $filed = [];
        Event::listen(PirepFiled::class, function (PirepFiled $e) use (&$filed) {
            $filed[] = $e->pirep->id;
        });
        $stored = [];
        Event::listen(LandingReportStored::class, function (LandingReportStored $e) use (&$stored) {
            $stored[] = [$e->pirep->id, $e->report->id];
        });

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep))
            ->assertSuccessful();

        $pirep->refresh();
        $this->assertContains($pirep->state, [PirepState::PENDING, PirepState::ACCEPTED]);
        $this->assertSame(90, $pirep->flight_time);
        $this->assertEquals(-142, $pirep->landing_rate);
        $this->assertEquals(5000, $pirep->fuel_used->internal());
        $this->assertEquals(9000, $pirep->block_fuel->internal());
        $this->assertEquals(120000, $pirep->zfw);
        $this->assertGreaterThan(200, $pirep->distance->internal());
        $this->assertNotNull($pirep->submitted_at);

        $this->assertSame('MSFS 2024', PirepFieldValue::where(['pirep_id' => $pirep->id, 'name' => 'simulator_version'])->value('value'));

        $logs = Acars::where(['pirep_id' => $pirep->id, 'type' => AcarsType::LOG])->orderBy('created_at')->get();
        $this->assertCount(2, $logs);
        $this->assertSame('Engines started', $logs[0]->log);

        $this->assertSame([$pirep->id], $filed);
        $this->assertNull(Bid::find($bid->id));

        $report = LandingReport::where('pirep_id', $pirep->id)->first();
        $this->assertNotNull($report);
        $this->assertSame(-142, $report->landing_rate);
        $this->assertEquals(1.21, $report->touchdown_g);
        $this->assertEquals(52.3105, $report->touchdown_lat);
        $this->assertEquals(4.7683, $report->touchdown_lon);
        $this->assertSame(88, $report->landing_score);
        $this->assertSame('A', $report->landing_grade);
        $this->assertSame(88, $report->landing_report['compositeScore']);
        $this->assertSame($pirep->id, $report->pirep->id);

        $this->assertSame([[$pirep->id, $report->id]], $stored);
    }

    public function test_complete_resends_ofp_fares(): void
    {
        $economy = null;
        ['user' => $user, 'pirep' => $pirep] = $this->startFlight(function (array $booking) use (&$economy) {
            $economy = Fare::factory()->create(['code' => 'Y', 'capacity' => 200]);
            app(FareService::class)->setForSubfleet($booking['subfleet'], $economy);

            $this->createOfp([
                'user_id' => $booking['user']->id,
                'flight_id' => $booking['flight']->id,
                'aircraft_id' => $booking['aircraft'][0]->id,
                'fare_data' => json_encode([['id' => $economy->id, 'count' => 139]]),
            ]);
        });

        $this->assertSame(139, PirepFare::where(['pirep_id' => $pirep->id, 'code' => 'Y'])->value('count'));

        // The pilot regenerated the OFP mid-flight with a different load
        SimBrief::where('pirep_id', $pirep->id)->update([
            'fare_data' => json_encode([['id' => $economy->id, 'count' => 150]]),
        ]);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep))
            ->assertSuccessful();

        $this->assertSame(150, PirepFare::where(['pirep_id' => $pirep->id, 'code' => 'Y'])->value('count'));
    }

    public function test_complete_loads_a_flight_started_without_one(): void
    {
        ['user' => $user, 'pirep' => $pirep, 'flight' => $flight, 'subfleet' => $subfleet] = $this->startFlight();
        $this->assertSame(0, PirepFare::where('pirep_id', $pirep->id)->count());

        // The subfleet got its fares after the flight started, as on 1.0.0 with no OFP
        $flight->update(['load_factor' => 100, 'load_factor_variance' => 0]);
        app(FareService::class)->setForSubfleet($subfleet, Fare::factory()->create(['code' => 'Y', 'capacity' => 150, 'type' => FareType::PASSENGER]));

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep))
            ->assertSuccessful();

        $this->assertSame(150, PirepFare::where(['pirep_id' => $pirep->id, 'code' => 'Y'])->value('count'));
    }

    public function test_complete_keeps_the_load_from_start(): void
    {
        ['user' => $user, 'pirep' => $pirep] = $this->startFlight(function (array $booking) {
            $booking['flight']->update(['load_factor' => 60, 'load_factor_variance' => 0]);
            app(FareService::class)->setForSubfleet($booking['subfleet'], Fare::factory()->create(['code' => 'Y', 'capacity' => 100, 'type' => FareType::PASSENGER]));
        });
        $this->assertSame(60, PirepFare::where(['pirep_id' => $pirep->id, 'code' => 'Y'])->value('count'));

        $pirep->flight->update(['load_factor' => 100]);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep))
            ->assertSuccessful();

        $this->assertSame(60, PirepFare::where(['pirep_id' => $pirep->id, 'code' => 'Y'])->value('count'));
    }

    public function test_complete_links_ofp_generated_after_start(): void
    {
        ['user' => $user, 'pirep' => $pirep, 'flight' => $flight, 'subfleet' => $subfleet, 'aircraft' => $aircraft] = $this->startFlight();

        $economy = Fare::factory()->create(['code' => 'Y', 'capacity' => 200]);
        app(FareService::class)->setForSubfleet($subfleet, $economy);
        $ofp = $this->createOfp([
            'user_id' => $user->id,
            'flight_id' => $flight->id,
            'aircraft_id' => $aircraft[0]->id,
            'fare_data' => json_encode([['id' => $economy->id, 'count' => 139]]),
        ]);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep))
            ->assertSuccessful();

        $ofp = SimBrief::find($ofp->id);
        $this->assertSame($pirep->id, $ofp->pirep_id);
        $this->assertNull($ofp->flight_id);
        $this->assertSame(139, PirepFare::where(['pirep_id' => $pirep->id, 'code' => 'Y'])->value('count'));
    }

    public function test_complete_stamps_block_on_when_missing(): void
    {
        // phpVMS's file() does this, for a flight that never reported DEBOARDING
        ['user' => $user, 'pirep' => $pirep] = $this->startFlight();
        Pirep::where('id', $pirep->id)->update(['block_on_time' => null]);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep))
            ->assertSuccessful();

        $this->assertNotNull($pirep->fresh()->getRawOriginal('block_on_time'));
    }

    public function test_complete_keeps_block_on_from_deboarding(): void
    {
        ['user' => $user, 'pirep' => $pirep] = $this->startFlight();
        Pirep::where('id', $pirep->id)->update(['block_on_time' => '2026-10-24 03:00:00']);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep))
            ->assertSuccessful();

        $this->assertSame('2026-10-24 03:00:00', $pirep->fresh()->block_on_time->format('Y-m-d H:i:s'));
    }

    public function test_complete_uses_block_times_from_stratos(): void
    {
        ['user' => $user, 'pirep' => $pirep] = $this->startFlight();
        Pirep::where('id', $pirep->id)->update(['block_off_time' => '2026-10-24 17:38:00', 'block_on_time' => null]);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep, [
            'block_off_time' => '2026-10-24T17:52:10.000Z',
            'block_on_time' => '2026-10-25T03:52:40+02:00',
        ]))->assertSuccessful();

        $pirep->refresh();
        $this->assertSame('2026-10-24 17:52:10', $pirep->block_off_time->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-25 01:52:40', $pirep->block_on_time->format('Y-m-d H:i:s'));
    }

    public function test_complete_ignores_unreadable_block_times(): void
    {
        ['user' => $user, 'pirep' => $pirep] = $this->startFlight();
        Pirep::where('id', $pirep->id)->update(['block_off_time' => '2026-10-24 17:38:00']);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep, [
            'block_off_time' => 'not a time',
            'block_on_time' => 12345,
        ]))->assertSuccessful();

        $this->assertSame('2026-10-24 17:38:00', $pirep->fresh()->block_off_time->format('Y-m-d H:i:s'));
    }

    public function test_complete_twice(): void
    {
        ['user' => $user, 'pirep' => $pirep] = $this->startFlight();

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep))
            ->assertSuccessful();

        $response = $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep))
            ->assertStatus(409);

        $this->assertContains($response->json('state'), [PirepState::PENDING, PirepState::ACCEPTED, PirepState::REJECTED]);
        $this->assertSame(1, LandingReport::where('pirep_id', $pirep->id)->count());
        $this->assertSame(2, Acars::where(['pirep_id' => $pirep->id, 'type' => AcarsType::LOG])->count());
    }

    public function test_nested_fields_are_all_stored(): void
    {
        PirepField::create(['name' => 'Cargo Type']);

        ['user' => $user, 'pirep' => $pirep] = $this->startFlight();
        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep, [
            'additional_fields' => [
                'cargo-type' => 'Freight',
                'landing_ias' => 132,
                'simulator_version' => 'MSFS 2024',
            ],
        ]))->assertSuccessful();

        // A defined phpVMS field gives its name; anything else keeps the key Stratos sent
        $this->assertSame('Freight', PirepFieldValue::where(['pirep_id' => $pirep->id, 'name' => 'Cargo Type'])->value('value'));
        $this->assertSame('132', PirepFieldValue::where(['pirep_id' => $pirep->id, 'name' => 'landing_ias'])->value('value'));
        $this->assertSame('MSFS 2024', PirepFieldValue::where(['pirep_id' => $pirep->id, 'name' => 'simulator_version'])->value('value'));
    }

    public function test_only_defined_fields_are_stored_when_the_switch_is_off(): void
    {
        PirepField::create(['name' => 'Cargo Type']);
        kvp_save('stratos.store_all_fields', '0');

        ['user' => $user, 'pirep' => $pirep] = $this->startFlight();
        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep, [
            'additional_fields' => [
                'cargo-type' => 'Freight',
                'landing_ias' => 132,
                'simulator_version' => 'MSFS 2024',
            ],
        ]))->assertSuccessful();

        $this->assertSame('Freight', PirepFieldValue::where(['pirep_id' => $pirep->id, 'name' => 'Cargo Type'])->value('value'));
        $this->assertSame('MSFS 2024', PirepFieldValue::where(['pirep_id' => $pirep->id, 'name' => 'simulator_version'])->value('value'));
        $this->assertSame(0, PirepFieldValue::where(['pirep_id' => $pirep->id, 'name' => 'landing_ias'])->count());
    }

    public function test_top_level_fields_are_ignored(): void
    {
        PirepField::create(['name' => 'Pax Count']);

        ['user' => $user, 'pirep' => $pirep] = $this->startFlight();
        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep, [
            'Pax Count' => 180,
        ]))->assertSuccessful();

        $this->assertSame(0, PirepFieldValue::where(['pirep_id' => $pirep->id, 'name' => 'Pax Count'])->count());
    }

    public function test_complete_multipart(): void
    {
        ['user' => $user, 'pirep' => $pirep] = $this->startFlight();

        $payload = $this->payload($pirep, [
            'plugin_data' => [
                'acme' => [
                    'shot' => ['$file' => 'acme_0'],
                    'bad' => ['$file' => null, 'error' => 'unreadable'],
                ],
            ],
        ]);

        // A listener reads the plugin data and the files from the request, and keeps what it wants
        $seen = null;
        Event::listen(FlightCompleting::class, function (FlightCompleting $event) use (&$seen) {
            $seen = [
                'pirep' => $event->pirep->id,
                'payload' => json_decode(request()->input('payload'), true),
                'files' => request()->allFiles(),
            ];
        });

        $this->withToken($user->api_key)
            ->withHeader('Accept', 'application/json')
            ->post('/api/stratos/flights/complete', [
                'payload' => json_encode($payload),
                'acme_0' => UploadedFile::fake()->image('shot.png', 10, 10),
            ])
            ->assertSuccessful();

        $this->assertContains($pirep->fresh()->state, [PirepState::PENDING, PirepState::ACCEPTED]);

        $this->assertEquals($pirep->id, $seen['pirep']);
        $this->assertSame(['$file' => 'acme_0'], $seen['payload']['plugin_data']['acme']['shot']);
        $this->assertSame(['$file' => null, 'error' => 'unreadable'], $seen['payload']['plugin_data']['acme']['bad']);
        $this->assertSame(['acme_0'], array_keys($seen['files']));
        $this->assertSame('shot.png', $seen['files']['acme_0']->getClientOriginalName());

        $this->assertSame(1, LandingReport::where('pirep_id', $pirep->id)->count());
    }

    public function test_complete_without_landing_report(): void
    {
        ['user' => $user, 'pirep' => $pirep] = $this->startFlight();

        $stored = 0;
        Event::listen(LandingReportStored::class, function () use (&$stored) {
            $stored++;
        });

        $payload = $this->payload($pirep);
        unset($payload['landing_report']);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $payload)
            ->assertSuccessful();

        $this->assertContains($pirep->fresh()->state, [PirepState::PENDING, PirepState::ACCEPTED]);
        $this->assertSame(0, LandingReport::where('pirep_id', $pirep->id)->count());
        $this->assertSame(0, $stored);
    }

    public function test_complete_multipart_unreadable_payload(): void
    {
        ['user' => $user, 'pirep' => $pirep] = $this->startFlight();

        $this->withToken($user->api_key)
            ->withHeader('Accept', 'application/json')
            ->post('/api/stratos/flights/complete', [
                'payload' => '{not json',
                'acme_0' => UploadedFile::fake()->create('a.txt', 1),
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['message']);

        $this->assertSame(PirepState::IN_PROGRESS, $pirep->fresh()->state);
    }

    public function test_complete_blocked_by_listener(): void
    {
        ['user' => $user, 'pirep' => $pirep] = $this->startFlight();

        Event::listen(FlightCompleting::class, function () {
            throw new FlightBlocked('Your landing needs a review first');
        });

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep))
            ->assertStatus(422)
            ->assertExactJson(['message' => 'Your landing needs a review first']);

        $this->assertSame(PirepState::IN_PROGRESS, $pirep->fresh()->state);
        $this->assertSame(0, LandingReport::where('pirep_id', $pirep->id)->count());
        $this->assertSame(0, Acars::where(['pirep_id' => $pirep->id, 'type' => AcarsType::LOG])->count());
    }

    public function test_complete_failure_keeps_nothing(): void
    {
        ['user' => $user, 'pirep' => $pirep] = $this->startFlight();

        // phpVMS's file() breaks after the module has written its data
        Event::listen('eloquent.updating: '.Pirep::class, function () {
            throw new \RuntimeException('Database went away');
        });

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep))
            ->assertStatus(500)
            ->assertJsonStructure(['message']);

        $this->assertSame(PirepState::IN_PROGRESS, $pirep->fresh()->state);
        $this->assertSame(0, LandingReport::where('pirep_id', $pirep->id)->count());
        $this->assertSame(0, Acars::where(['pirep_id' => $pirep->id, 'type' => AcarsType::LOG])->count());
        $this->assertSame(0, PirepFieldValue::where(['pirep_id' => $pirep->id, 'name' => 'simulator_version'])->count());
    }

    public function test_complete_survives_failing_filed_listener(): void
    {
        ['user' => $user, 'pirep' => $pirep] = $this->startFlight();

        // Another module's PirepFiled listener breaks once the PIREP is filed
        Event::listen(PirepFiled::class, function () {
            throw new \RuntimeException('Webhook down');
        });

        $stored = 0;
        Event::listen(LandingReportStored::class, function () use (&$stored) {
            $stored++;
        });

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep))
            ->assertSuccessful();

        $this->assertNotSame(PirepState::IN_PROGRESS, $pirep->fresh()->state);
        $this->assertContains($pirep->fresh()->state, [PirepState::PENDING, PirepState::ACCEPTED]);
        $this->assertSame(1, LandingReport::where('pirep_id', $pirep->id)->count());
        $this->assertSame(1, $stored);

        // Stratos asking again learns the flight is filed
        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep))
            ->assertStatus(409)
            ->assertJsonPath('state', $pirep->fresh()->state);
    }

    public function test_complete_survives_failing_report_stored_listener(): void
    {
        ['user' => $user, 'pirep' => $pirep] = $this->startFlight();

        Event::listen(LandingReportStored::class, function () {
            throw new \RuntimeException('Widget cache down');
        });

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep))
            ->assertSuccessful();

        $this->assertContains($pirep->fresh()->state, [PirepState::PENDING, PirepState::ACCEPTED]);
    }

    public function test_complete_multipart_without_payload(): void
    {
        ['user' => $user, 'pirep' => $pirep] = $this->startFlight();

        // What arrives when the body was over post_max_size: PHP drops the form
        $this->withToken($user->api_key)
            ->withHeader('Accept', 'application/json')
            ->post('/api/stratos/flights/complete', [
                'acme_0' => UploadedFile::fake()->create('big.zip', 1),
            ])
            ->assertStatus(413)
            ->assertJsonStructure(['message']);

        $this->assertSame(PirepState::IN_PROGRESS, $pirep->fresh()->state);
    }

    public function test_complete_without_tracking_id(): void
    {
        ['user' => $user, 'pirep' => $pirep] = $this->startFlight();

        $payload = $this->payload($pirep);
        unset($payload['tracking_id']);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $payload)
            ->assertNotFound()
            ->assertJson(['message' => 'PIREP not found']);

        $this->withToken($user->api_key)
            ->withHeader('Accept', 'application/json')
            ->post('/api/stratos/flights/complete', ['payload' => json_encode($payload)])
            ->assertNotFound();

        $this->assertSame(PirepState::IN_PROGRESS, $pirep->fresh()->state);
    }

    public function test_complete_leaves_missing_values_unset(): void
    {
        ['user' => $user, 'pirep' => $pirep] = $this->startFlight();
        $flight_time = $pirep->flight_time;

        $payload = $this->payload($pirep);
        unset($payload['flight_time'], $payload['landing_rate']);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $payload)
            ->assertSuccessful();

        $pirep->refresh();
        $this->assertNull($pirep->landing_rate);
        $this->assertSame($flight_time, $pirep->flight_time);
        $this->assertNull(LandingReport::where('pirep_id', $pirep->id)->value('landing_rate'));
    }

    public function test_complete_without_history_uses_planned_distance(): void
    {
        ['user' => $user, 'pirep' => $pirep] = $this->startFlight();
        $planned = $pirep->planned_distance->internal();

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', $this->payload($pirep, ['history' => []]))
            ->assertSuccessful();

        $this->assertEquals($planned, $pirep->fresh()->distance->internal());
    }

    public function test_complete_unknown(): void
    {
        $user = User::factory()->create();

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/complete', ['tracking_id' => 'nope'])
            ->assertNotFound()
            ->assertJson(['message' => 'PIREP not found']);
    }
}
