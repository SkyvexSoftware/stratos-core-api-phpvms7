<?php

namespace Modules\StratosCore\Tests\Feature;

use App\Models\Aircraft;
use App\Models\Airport;
use App\Models\Enums\AircraftStatus;
use App\Models\Enums\PirepState;
use App\Models\News;
use App\Models\Pirep;
use App\Models\Rank;
use App\Models\Subfleet;
use App\Models\User;
use Modules\StratosCore\Tests\TestCase;

class DataTest extends TestCase
{
    public function test_aircraft_shape(): void
    {
        $aircraft = Aircraft::factory()->create();
        $user = User::factory()->create();

        $this->withToken($user->api_key)->getJson('/api/stratos/data/aircraft')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonStructure([['id', 'code', 'name', 'registration', 'service_ceiling', 'maximum_passengers', 'maximum_cargo', 'minimum_rank']])
            ->assertJsonPath('0.id', $aircraft->id)
            ->assertJsonPath('0.registration', $aircraft->registration);
    }

    public function test_airports_shape(): void
    {
        $airport = Airport::factory()->create();
        $user = User::factory()->create();

        $this->withToken($user->api_key)->getJson('/api/stratos/data/airports')
            ->assertOk()
            ->assertJsonStructure([['code', 'name', 'latitude', 'longitude']])
            ->assertJsonFragment(['code' => $airport->icao]);
    }

    public function test_announcements_from_news(): void
    {
        $user = User::factory()->create();
        $old = News::factory()->create(['user_id' => $user->id, 'created_at' => now()->subDay()]);
        $new = News::factory()->create(['user_id' => $user->id, 'created_at' => now()]);

        $response = $this->withToken($user->api_key)->getJson('/api/stratos/data/announcements')
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.id', $new->id)
            ->assertJsonPath('0.title', $new->subject)
            ->assertJsonPath('0.subtitle', null)
            ->assertJsonPath('0.body', $new->body)
            ->assertJsonPath('0.link', null)
            ->assertJsonPath('0.image', null)
            ->assertJsonPath('1.id', $old->id);

        $this->assertSame($new->created_at->toIso8601String(), $response->json('0.publish_date'));
    }

    public function test_news_shape(): void
    {
        $user = User::factory()->create();
        $old = News::factory()->create(['user_id' => $user->id, 'created_at' => now()->subDay()]);
        $new = News::factory()->create(['user_id' => $user->id, 'created_at' => now()]);

        $response = $this->withToken($user->api_key)->getJson('/api/stratos/data/news')
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonStructure([['title', 'body', 'posted_at', 'posted_by']])
            ->assertJsonPath('0.title', $new->subject)
            ->assertJsonPath('0.body', $new->body)
            ->assertJsonPath('0.posted_by', $user->name)
            ->assertJsonPath('1.title', $old->subject);

        $this->assertSame($new->created_at->toIso8601String(), $response->json('0.posted_at'));
    }

    public function test_aircraft_code_falls_back_to_subfleet_type(): void
    {
        $subfleet = Subfleet::factory()->create(['type' => 'B738']);
        Aircraft::factory()->create(['subfleet_id' => $subfleet->id, 'icao' => null]);
        $user = User::factory()->create();

        $this->withToken($user->api_key)->getJson('/api/stratos/data/aircraft')
            ->assertOk()
            ->assertJsonPath('0.code', 'B738');
    }

    public function test_aircraft_minimum_rank_is_lowest_on_subfleet(): void
    {
        $subfleet = Subfleet::factory()->create();
        $high = Rank::factory()->create(['hours' => 500]);
        $low = Rank::factory()->create(['hours' => 10]);
        $subfleet->ranks()->attach([$high->id, $low->id]);
        Aircraft::factory()->create(['subfleet_id' => $subfleet->id]);
        $user = User::factory()->create();

        $this->withToken($user->api_key)->getJson('/api/stratos/data/aircraft')
            ->assertOk()
            ->assertJsonPath('0.minimum_rank', $low->name);
    }

    public function test_inactive_aircraft_are_excluded(): void
    {
        $active = Aircraft::factory()->create();
        Aircraft::factory()->create(['status' => AircraftStatus::RETIRED]);
        $user = User::factory()->create();

        $this->withToken($user->api_key)->getJson('/api/stratos/data/aircraft')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $active->id);
    }

    public function test_statistics(): void
    {
        $user = User::factory()->create(['flight_time' => 600, 'flights' => 4]);
        $pirep = ['user_id' => $user->id, 'state' => PirepState::ACCEPTED];
        Pirep::factory()->create($pirep + ['landing_rate' => -120]);
        Pirep::factory()->create($pirep + ['landing_rate' => -180]);
        Pirep::factory()->create(['user_id' => $user->id, 'state' => PirepState::CANCELLED, 'landing_rate' => -900]);

        $this->withToken($user->api_key)->getJson('/api/stratos/pilot/statistics')
            ->assertOk()
            ->assertJsonPath('hours_flown', 10)
            ->assertJsonPath('flights_flown', 4)
            ->assertJsonPath('average_landing_rate', -150)
            ->assertJsonPath('pireps_filed', 2)
            ->assertJsonPath('location', $user->curr_airport_id)
            ->assertJsonPath('flight_streak', null)
            ->assertJsonPath('ff_level', null)
            ->assertJsonPath('ff_status', null)
            ->assertJsonStructure(['total_pay', 'rank_image']);
    }

    public function test_data_requires_auth(): void
    {
        $this->getJson('/api/stratos/data/aircraft')
            ->assertStatus(401)
            ->assertJsonPath('error.http_code', 'Unauthorized');
    }
}
