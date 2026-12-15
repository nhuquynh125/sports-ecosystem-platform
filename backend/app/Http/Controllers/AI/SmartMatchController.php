<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Concerns\ResolvesAuthUser;
use App\Http\Controllers\Controller;
use App\Models\PickupMatch;
use App\Services\AI\SmartMatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SmartMatchController extends Controller
{
    use ResolvesAuthUser;

    public function __construct(private readonly SmartMatchService $smartMatch) {}

    /** POST /ai/smart-match */
    public function recommend(Request $request): JsonResponse
    {
        $data = $request->validate([
            'match_id' => ['required', 'integer', 'exists:pickup_matches,id'],
            'top_n'    => ['nullable', 'integer', 'min:1', 'max:50'],
            'version'  => ['nullable', 'in:v1,v2'],
        ]);

        $match = PickupMatch::find($data['match_id']);
        if (! $match) {
            return $this->notFound('Match');
        }

        $topN = (int) ($data['top_n'] ?? 8);
        $version = $data['version'] ?? SmartMatchService::VERSION;

        return response()->json([
            'match_id'        => $match->id,
            'version'         => $version,
            'weights'         => $version === 'v1' ? SmartMatchService::V1_WEIGHTS : SmartMatchService::V2_WEIGHTS,
            'recommendations' => $this->smartMatch->recommend($match, $topN, $version),
        ]);
    }

    /** GET /ai/smart-match/evaluate */
    public function evaluate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'k' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        $k = (int) ($data['k'] ?? 3);

        return response()->json($this->smartMatch->evaluate($k));
    }
}
