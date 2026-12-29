<?php

namespace Modules\StratosCore\Http\Controllers\Admin;

use App\Contracts\Controller;
use App\Models\Enums\PirepState;
use App\Models\Pirep;
use App\Services\VersionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Laracasts\Flash\Flash;
use Modules\StratosCore\Http\Middleware\BatchSecretAuth;
use Modules\StratosCore\Models\LandingReport;
use Modules\StratosCore\Services\Diversions;
use Modules\StratosCore\StratosCore;

class AdminController extends Controller
{
    /** Where the airline's Stratos ID is kept, in phpVMS's key-value store, which outlives a reinstall */
    private const AIRLINE_ID_KEY = 'stratos.airline_id';

    /** Whether every additional field Stratos sends is stored, or only those defined in phpVMS. Missing means on. */
    private const STORE_ALL_FIELDS_KEY = 'stratos.store_all_fields';

    /** phpVMS settings that change what pilots see in Stratos, with what each one does */
    private const SETTINGS = [
        'bids.block_aircraft' => [
            'Bids: block aircraft',
            'The aircraft is reserved when a pilot books, so Stratos shows it as locked by the airline. Pilots can only pick an aircraft for a booking that has none.',
        ],
        'simbrief.block_aircraft' => [
            'SimBrief: block aircraft',
            'An aircraft on a pilot\'s unused SimBrief OFP isn\'t offered to anyone else until that flight is filed.',
        ],
        'pireps.only_aircraft_at_dpt_airport' => [
            'PIREPs: only aircraft at departure airport',
            'Stratos only offers aircraft parked at the departure airport, and a flight can\'t start in one parked elsewhere.',
        ],
        'pireps.handle_diversion' => [
            'PIREPs: handle PIREP diversion',
            'A flight filed as diverted moves its aircraft, pilot and arrival to the airport it landed at.',
        ],
    ];

    public function __construct(private readonly VersionService $version) {}

    public function index(): View
    {
        $airlineId = (string) kvp(self::AIRLINE_ID_KEY, '');
        $console = rtrim((string) config('stratos.console_url'), '/');

        return view('stratos::admin.index', [
            'endpoint' => url('/api/stratos'),
            'moduleVersion' => StratosCore::VERSION,
            'phpvmsVersion' => $this->version->getCurrentVersion(false),
            'airlineId' => $airlineId,
            'consoleLinks' => $airlineId === '' ? null : [
                'Overview' => $console.'/airlines/'.$airlineId,
                'Connection settings' => $console.'/airlines/'.$airlineId.'/edit?tab=connection',
                'Plugins' => $console.'/airlines/'.$airlineId.'/plugins',
                'Flights' => $console.'/airlines/'.$airlineId.'/flights',
            ],
            'consoleUrl' => $console.'/dashboard',
            'hasBatchSecret' => (string) kvp(BatchSecretAuth::SECRET_KEY, '') !== '',
            'storeAllFields' => (string) kvp(self::STORE_ALL_FIELDS_KEY, '1') !== '0',
            'repositioningFlights' => (string) kvp(Diversions::REPOSITIONING_KEY, '0') === '1',
            'handlesDiversions' => (bool) setting('pireps.handle_diversion', false),
            'settings' => collect(self::SETTINGS)->map(fn (array $about, string $key) => [
                'name' => $about[0],
                'about' => $about[1],
                'on' => (bool) setting($key, false),
            ])->values(),
            'filed' => Pirep::where('source_name', 'Stratos ACARS')
                ->whereIn('state', [PirepState::PENDING, PirepState::ACCEPTED, PirepState::REJECTED])
                ->where('submitted_at', '>=', now()->subDays(30)->startOfDay())
                ->count(),
            'inProgress' => Pirep::where('source_name', 'Stratos ACARS')
                ->whereIn('state', [PirepState::IN_PROGRESS, PirepState::PAUSED])
                ->count(),
            'landingReports' => LandingReport::count(),
        ]);
    }

    /**
     * Save the airline's Stratos ID. It takes the ID itself or any Console address that
     * holds it, so an owner can paste the address of their airline's page.
     */
    public function update(Request $request): RedirectResponse
    {
        $input = trim((string) $request->input('airline_id', ''));

        if ($input === '') {
            kvp_save(self::AIRLINE_ID_KEY, '');
            Flash::success('Stratos airline ID removed.');

            return redirect()->route('admin.stratos.index');
        }

        if (! preg_match('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $input, $match)) {
            Flash::error('That isn\'t a Stratos airline ID. Open your airline in Stratos Console and paste the address from your browser.');

            return redirect()->route('admin.stratos.index')->withInput();
        }

        kvp_save(self::AIRLINE_ID_KEY, strtolower($match[0]));
        Flash::success('Stratos airline ID saved.');

        return redirect()->route('admin.stratos.index');
    }

    /**
     * The switch for storing every additional field Stratos sends as a PIREP field value
     */
    public function fields(Request $request): RedirectResponse
    {
        kvp_save(self::STORE_ALL_FIELDS_KEY, $request->boolean('store_all_fields') ? '1' : '0');
        Flash::success('PIREP field values saved.');

        return redirect()->route('admin.stratos.index');
    }

    /**
     * The switch for creating a repositioning flight when a pilot diverts
     */
    public function diversions(Request $request): RedirectResponse
    {
        kvp_save(Diversions::REPOSITIONING_KEY, $request->boolean('create_repositioning_flights') ? '1' : '0');
        Flash::success('Diversions saved.');

        return redirect()->route('admin.stratos.index');
    }

    /**
     * Save the webhook secret Skyvex Software signs batched position updates with. Only a hash
     * is kept, so it can't be shown again. Saving it empty removes it.
     */
    public function secret(Request $request): RedirectResponse
    {
        $secret = trim((string) $request->input('batch_secret', ''));

        if ($secret === '') {
            kvp_save(BatchSecretAuth::SECRET_KEY, '');
            Flash::success('Webhook secret removed.');
        } else {
            kvp_save(BatchSecretAuth::SECRET_KEY, BatchSecretAuth::hash($secret));
            Flash::success('Webhook secret saved.');
        }

        return redirect()->route('admin.stratos.index');
    }
}
