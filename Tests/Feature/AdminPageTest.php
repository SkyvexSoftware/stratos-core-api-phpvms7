<?php

namespace Modules\StratosCore\Tests\Feature;

use App\Models\Enums\PirepState;
use App\Models\Pirep;
use App\Models\User;
use Carbon\Carbon;
use Modules\StratosCore\Tests\TestCase;

class AdminPageTest extends TestCase
{
    public function test_admin_sees_connection_settings_and_activity(): void
    {
        setting_save('bids.block_aircraft', true);

        $pilot = User::factory()->create();
        Pirep::factory()->create(['user_id' => $pilot->id, 'source_name' => 'Stratos ACARS', 'state' => PirepState::IN_PROGRESS]);
        Pirep::factory()->create(['user_id' => $pilot->id, 'source_name' => 'Stratos ACARS', 'state' => PirepState::ACCEPTED, 'submitted_at' => Carbon::now()->subDays(3)]);
        Pirep::factory()->create(['user_id' => $pilot->id, 'source_name' => 'Stratos ACARS', 'state' => PirepState::ACCEPTED, 'submitted_at' => Carbon::now()->subDays(45)]);
        Pirep::factory()->create(['user_id' => $pilot->id, 'source_name' => 'vmsACARS', 'state' => PirepState::ACCEPTED, 'submitted_at' => Carbon::now()->subDays(2)]);

        $this->actingAs($this->createAdminUser())->get('/admin/stratos')
            ->assertOk()
            ->assertSee(url('/api/stratos'))
            ->assertSee('Stratos Core 1.2.0')
            ->assertSee('Open Stratos Console')
            ->assertViewHas('filed', 1)
            ->assertViewHas('inProgress', 1)
            ->assertViewHas('landingReports', 0)
            ->assertViewHas('settings', fn ($settings) => $settings->firstWhere('name', 'Bids: block aircraft')['on'] === true);
    }

    public function test_pilots_cannot_open_it(): void
    {
        // phpVMS's ability middleware sends anyone else away, as it does for its own admin pages
        $this->actingAs(User::factory()->create())->get('/admin/stratos')->assertRedirect()->assertDontSee(url('/api/stratos'));
        $this->actingAs(User::factory()->create())->post('/admin/stratos', ['airline_id' => '01a21f62-e523-71da-a894-6b5800558e7f'])->assertRedirect();

        $this->assertSame('', (string) kvp('stratos.airline_id', ''));
    }

    public function test_saving_a_console_address_keeps_the_airline_id(): void
    {
        // Set here, so a local STRATOS_CONSOLE_URL in the install's .env can't change it
        config(['stratos.console_url' => 'https://skyvexsoftware.com']);
        $admin = $this->createAdminUser();

        $this->actingAs($admin)->post('/admin/stratos', [
            'airline_id' => 'https://skyvexsoftware.com/airlines/01A21F62-E523-71DA-A894-6B5800558E7F/edit?tab=connection',
        ])->assertRedirect('/admin/stratos');

        $this->assertSame('01a21f62-e523-71da-a894-6b5800558e7f', kvp('stratos.airline_id'));

        $this->actingAs($admin)->get('/admin/stratos')
            ->assertOk()
            ->assertSee('https://skyvexsoftware.com/airlines/01a21f62-e523-71da-a894-6b5800558e7f/edit?tab=connection', false)
            ->assertDontSee('Open Stratos Console');
    }

    public function test_an_address_without_an_id_is_refused(): void
    {
        $admin = $this->createAdminUser();
        kvp_save('stratos.airline_id', '01a21f62-e523-71da-a894-6b5800558e7f');

        $this->actingAs($admin)->post('/admin/stratos', ['airline_id' => 'https://skyvexsoftware.com/dashboard'])
            ->assertRedirect('/admin/stratos');

        $this->assertSame('01a21f62-e523-71da-a894-6b5800558e7f', kvp('stratos.airline_id'));
    }

    public function test_saving_it_empty_removes_it(): void
    {
        kvp_save('stratos.airline_id', '01a21f62-e523-71da-a894-6b5800558e7f');

        $this->actingAs($this->createAdminUser())->post('/admin/stratos', ['airline_id' => ''])
            ->assertRedirect('/admin/stratos');

        $this->assertSame('', kvp('stratos.airline_id'));
    }

    public function test_turning_off_store_all_fields(): void
    {
        $admin = $this->createAdminUser();

        $this->actingAs($admin)->get('/admin/stratos')->assertViewHas('storeAllFields', true);

        // An unticked box sends nothing
        $this->actingAs($admin)->post('/admin/stratos/fields', [])->assertRedirect('/admin/stratos');

        $this->assertSame('0', kvp('stratos.store_all_fields'));
        $this->actingAs($admin)->get('/admin/stratos')->assertViewHas('storeAllFields', false);

        $this->actingAs($admin)->post('/admin/stratos/fields', ['store_all_fields' => '1']);
        $this->assertSame('1', kvp('stratos.store_all_fields'));
    }

    public function test_pilots_cannot_change_store_all_fields(): void
    {
        $this->actingAs(User::factory()->create())->post('/admin/stratos/fields', [])->assertRedirect();

        $this->assertNull(kvp('stratos.store_all_fields'));
    }

    public function test_repositioning_flights_are_off_until_turned_on(): void
    {
        $admin = $this->createAdminUser();

        $this->actingAs($admin)->get('/admin/stratos')->assertViewHas('repositioningFlights', false);

        $this->actingAs($admin)->post('/admin/stratos/diversions', ['create_repositioning_flights' => '1'])
            ->assertRedirect('/admin/stratos');
        $this->assertSame('1', kvp('stratos.create_repositioning_flights'));
        $this->actingAs($admin)->get('/admin/stratos')->assertViewHas('repositioningFlights', true);

        // An unticked box sends nothing
        $this->actingAs($admin)->post('/admin/stratos/diversions', []);
        $this->assertSame('0', kvp('stratos.create_repositioning_flights'));
    }

    public function test_pilots_cannot_turn_on_repositioning_flights(): void
    {
        $this->actingAs(User::factory()->create())->post('/admin/stratos/diversions', ['create_repositioning_flights' => '1'])->assertRedirect();

        $this->assertNull(kvp('stratos.create_repositioning_flights'));
    }

    public function test_the_page_says_when_phpvms_does_not_handle_diversions(): void
    {
        $admin = $this->createAdminUser();

        setting_save('pireps.handle_diversion', true);
        $this->actingAs($admin)->get('/admin/stratos')
            ->assertViewHas('settings', fn ($settings) => $settings->firstWhere('name', 'PIREPs: handle PIREP diversion')['on'] === true)
            ->assertDontSee('is off in phpVMS');

        setting_save('pireps.handle_diversion', false);
        $this->actingAs($admin)->get('/admin/stratos')->assertSee('is off in phpVMS');
    }

    public function test_the_modules_list_link_reaches_it(): void
    {
        $this->actingAs($this->createAdminUser())->get('/admin/stratoscore')->assertRedirect('/admin/stratos');
    }

    public function test_saving_the_webhook_secret_keeps_only_its_hash(): void
    {
        $admin = $this->createAdminUser();

        $this->actingAs($admin)->get('/admin/stratos')->assertViewHas('hasBatchSecret', false);

        $this->actingAs($admin)->post('/admin/stratos/secret', ['batch_secret' => 'whsec_pasted'])
            ->assertRedirect('/admin/stratos');

        $stored = (string) kvp('stratos.batch_secret');
        $this->assertSame(hash('sha256', 'whsec_pasted'), $stored);
        $this->assertStringNotContainsString('whsec_pasted', $stored);

        $this->actingAs($admin)->get('/admin/stratos')
            ->assertViewHas('hasBatchSecret', true)
            ->assertSee('A secret is set.')
            ->assertDontSee('whsec_pasted');

        $this->actingAs($admin)->post('/admin/stratos/secret', ['batch_secret' => ''])->assertRedirect('/admin/stratos');
        $this->assertSame('', kvp('stratos.batch_secret'));
    }

    public function test_pilots_cannot_change_the_webhook_secret(): void
    {
        $this->actingAs(User::factory()->create())->post('/admin/stratos/secret', ['batch_secret' => 'x'])->assertRedirect();

        $this->assertSame('', (string) kvp('stratos.batch_secret', ''));
    }
}
