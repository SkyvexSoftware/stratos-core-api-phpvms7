<?php

namespace Modules\StratosCore\Tests\Feature;

use App\Models\Enums\PirepState;
use App\Models\Pirep;
use App\Models\User;
use Carbon\Carbon;
use Modules\StratosCore\Tests\TestCase;

class AdminPageTest extends TestCase
{
    private string $kvpPath;

    protected function setUp(): void
    {
        parent::setUp();

        // The key-value store is a file, so keep the tests out of the install's own
        $this->kvpPath = tempnam(sys_get_temp_dir(), 'stratos-kvp');
        config(['phpvms.kvp_storage_path' => $this->kvpPath]);
    }

    protected function tearDown(): void
    {
        @unlink($this->kvpPath);

        parent::tearDown();
    }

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
            ->assertSee('Stratos Core 1.0.0')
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

    public function test_the_modules_list_link_reaches_it(): void
    {
        $this->actingAs($this->createAdminUser())->get('/admin/stratoscore')->assertRedirect('/admin/stratos');
    }
}
