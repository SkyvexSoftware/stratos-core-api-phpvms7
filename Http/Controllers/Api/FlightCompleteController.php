<?php

namespace Modules\StratosCore\Http\Controllers\Api;

use App\Contracts\Controller;
use App\Exceptions\AbstractHttpException;
use App\Models\Enums\PirepState;
use App\Models\Pirep;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Modules\StratosCore\Exceptions\FlightBlocked;
use Modules\StratosCore\Services\FlightCompletion;
use Modules\StratosCore\Support\PirepLookup;

class FlightCompleteController extends Controller
{
    public function __construct(private readonly FlightCompletion $completion) {}

    /**
     * File a completed flight. The body is JSON, or, when plugins attached files,
     * multipart with the same JSON in the "payload" field and one part per file.
     */
    public function complete(Request $request): JsonResponse|Response
    {
        // PHP drops the whole form when an upload is over post_max_size. 413 makes Stratos
        // send the report again as JSON without the attachments.
        if (! $request->isJson() && ! $request->has('payload')) {
            return response()->json(['message' => 'The flight report did not arrive, the upload may be too large for this airline'], 413);
        }

        // phpVMS's ApiAuth merges the signed in user into the input
        $payload = $request->isJson() ? $request->except('user') : json_decode((string) $request->input('payload'), true);
        if (! is_array($payload)) {
            return response()->json(['message' => 'The flight report could not be read'], 422);
        }

        $pirep = PirepLookup::forUser(Auth::user(), $payload['tracking_id'] ?? null);
        if ($pirep instanceof JsonResponse) {
            return $pirep;
        }

        try {
            $this->completion->complete($pirep, $payload);
        } catch (FlightBlocked $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (AbstractHttpException $e) {
            return $this->refused($pirep, $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Stratos: filing PIREP '.$pirep->id.' failed');
            report($e);

            return response()->json(['message' => 'The flight could not be filed. Try again in a moment.'], 500);
        }

        return response()->noContent();
    }

    /**
     * phpVMS refused to file. If the PIREP was filed or closed meanwhile (two requests
     * at once), answer as for a second completion, otherwise pass on phpVMS's reason.
     */
    private function refused(Pirep $pirep, string $message): JsonResponse
    {
        $state = Pirep::where('id', $pirep->id)->value('state');
        if ($state !== null && ! in_array((int) $state, [PirepState::IN_PROGRESS, PirepState::PAUSED], true)) {
            return response()->json(['message' => 'PIREP is no longer in progress', 'state' => (int) $state], 409);
        }

        return response()->json(['message' => $message], 422);
    }
}
