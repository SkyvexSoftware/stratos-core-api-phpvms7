<?php

namespace Modules\StratosCore\Tests\Feature;

use App\Events\PirepCancelled;
use App\Models\Enums\PirepState;
use App\Models\Enums\PirepStatus;
use App\Models\Pirep;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Event;
use Modules\StratosCore\Events\FlightCancelling;
use Modules\StratosCore\Exceptions\FlightBlocked;
use Modules\StratosCore\Tests\TestCase;

class FlightCancelTest extends TestCase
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

    public function test_cancel_without_body(): void
    {
        $user = User::factory()->create();
        $pirep = $this->createFlightPirep($user);

        Event::fake([PirepCancelled::class, FlightCancelling::class]);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/cancel')->assertNoContent();

        $pirep->refresh();
        $this->assertSame(PirepState::CANCELLED, $pirep->state);
        $this->assertSame(PirepStatus::CANCELLED, $pirep->status);
        Event::assertDispatched(PirepCancelled::class);
        Event::assertDispatched(FlightCancelling::class, fn ($e) => $e->pirep->id === $pirep->id);
    }

    public function test_cancel_rolls_back_when_a_listener_fails(): void
    {
        $user = User::factory()->create();
        $pirep = $this->createFlightPirep($user);

        Event::listen(PirepCancelled::class, function () {
            throw new \RuntimeException('Listener failed');
        });

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/cancel')->assertServerError();

        $this->assertSame(PirepState::IN_PROGRESS, $pirep->fresh()->state);
    }

    public function test_cancel_picks_most_recent(): void
    {
        $user = User::factory()->create();
        $older = $this->createFlightPirep($user);
        $newer = $this->createFlightPirep($user);
        Pirep::where('id', $older->id)->update(['updated_at' => Carbon::now()->subHour()]);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/cancel')->assertNoContent();

        $this->assertSame(PirepState::CANCELLED, $newer->fresh()->state);
        $this->assertSame(PirepState::IN_PROGRESS, $older->fresh()->state);
    }

    public function test_cancel_with_tracking_id(): void
    {
        $user = User::factory()->create();
        $older = $this->createFlightPirep($user);
        $newer = $this->createFlightPirep($user);
        Pirep::where('id', $older->id)->update(['updated_at' => Carbon::now()->subHour()]);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/cancel', ['tracking_id' => $older->id])
            ->assertNoContent();

        $this->assertSame(PirepState::CANCELLED, $older->fresh()->state);
        $this->assertSame(PirepState::IN_PROGRESS, $newer->fresh()->state);
    }

    public function test_cancel_nothing_active(): void
    {
        $user = User::factory()->create();
        $this->createFlightPirep($user, ['state' => PirepState::ACCEPTED]);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/cancel')
            ->assertNotFound()
            ->assertJson(['message' => 'No flight in progress']);
    }

    public function test_cancel_already_cancelled_tracking_id_conflicts(): void
    {
        $user = User::factory()->create();
        $pirep = $this->createFlightPirep($user, ['state' => PirepState::CANCELLED]);

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/cancel', ['tracking_id' => $pirep->id])
            ->assertStatus(409)
            ->assertJson(['state' => PirepState::CANCELLED]);
    }

    public function test_cancel_listener_can_block(): void
    {
        $user = User::factory()->create();
        $pirep = $this->createFlightPirep($user);

        Event::listen(FlightCancelling::class, fn () => throw new FlightBlocked('Speak to the chief pilot first'));

        $this->withToken($user->api_key)->postJson('/api/stratos/flights/cancel')
            ->assertStatus(422)
            ->assertJson(['message' => 'Speak to the chief pilot first']);

        $this->assertSame(PirepState::IN_PROGRESS, $pirep->fresh()->state);
    }
}
