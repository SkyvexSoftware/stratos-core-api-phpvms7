<?php

namespace Modules\StratosCore\Http\Controllers\Api;

use App\Contracts\Controller;
use App\Services\VersionService;
use Illuminate\Http\JsonResponse;
use Modules\StratosCore\StratosCore;

class InfoController extends Controller
{
    public function __construct(private readonly VersionService $version) {}

    /**
     * The public Stratos handshake: who we are and which versions are running
     */
    public function index(): JsonResponse
    {
        return response()->json([
            'handler' => 'Stratos',
            'api_version' => StratosCore::VERSION,
            'module' => 'StratosCore',
            'phpvms' => $this->version->getCurrentVersion(false),
        ]);
    }
}
