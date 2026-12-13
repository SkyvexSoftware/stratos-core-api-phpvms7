<?php

namespace Modules\StratosCore\Http\Controllers\Api;

use App\Contracts\Controller;
use App\Models\Enums\PirepState;
use App\Models\Pirep;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Modules\StratosCore\Services\PositionWriter;
use Throwable;

class FlightPositionsController extends Controller
{
    public function __construct(private readonly PositionWriter $positions) {}

    /**
     * Apply the positions Skyvex Software batched for several flights. Each flight gets its
     * own result, and one that fails never stops the rest.
     */
    public function store(Request $request): JsonResponse
    {
        $results = [];

        foreach ((array) $request->input('flights', []) as $flight) {
            $flight = is_array($flight) ? $flight : [];
            $uuid = $flight['uuid'] ?? null;

            try {
                $result = $this->applyFlight($flight);
            } catch (Throwable $e) {
                report($e);
                $result = ['status' => 'error', 'message' => $e->getMessage()];
            }

            $results[] = ['uuid' => $uuid] + $result;
        }

        return response()->json(['results' => $results]);
    }

    private function applyFlight(array $flight): array
    {
        $uuid = $flight['uuid'] ?? null;
        $pilotId = $flight['pilot_id'] ?? null;

        $query = Pirep::where('id', is_scalar($uuid) ? $uuid : '');
        if ($pilotId !== null) {
            $query->where('user_id', $pilotId);
        }

        $pirep = $query->first();
        if ($pirep === null) {
            return ['status' => 'not_found'];
        }

        if (! in_array($pirep->state, [PirepState::IN_PROGRESS, PirepState::PAUSED], true)) {
            return ['status' => 'not_in_progress', 'state' => $pirep->state];
        }

        foreach ($this->oldestFirst((array) ($flight['positions'] ?? [])) as $position) {
            $recordedAt = isset($position['recorded_at']) ? Carbon::parse($position['recorded_at'])->utc() : null;
            $pirep = $this->positions->write($pirep, $position, $recordedAt);
        }

        // Keeps the PIREP looking live to phpVMS's cron when nothing else changed
        $pirep->touch();

        return ['status' => 'ok'];
    }

    /**
     * Skyvex Software sends them oldest first already, so this only guards the order
     *
     * @return array<int, array<string, mixed>>
     */
    private function oldestFirst(array $positions): array
    {
        $positions = array_values(array_filter($positions, 'is_array'));
        usort($positions, fn (array $a, array $b) => strcmp((string) ($a['recorded_at'] ?? ''), (string) ($b['recorded_at'] ?? '')));

        return $positions;
    }
}
