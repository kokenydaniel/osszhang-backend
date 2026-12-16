<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\KshInflationService;
use Illuminate\Http\JsonResponse;

/**
 * Latest KSH inflation for the savings page (real return, purchasing
 * power). Public statistics, no household data; the route still sits
 * behind auth + the savings module like the rest of the page.
 */
class InflationController extends Controller
{
    public function __construct(private readonly KshInflationService $inflation) {}

    public function latest(): JsonResponse
    {
        try {
            return response()->json(['data' => $this->inflation->latest()]);
        } catch (\RuntimeException) {
            return response()->json([
                'message' => 'A KSH inflációs adat most nem érhető el. A kézi értékkel számolunk tovább.',
                'code' => 'inflation_unavailable',
            ], 503);
        }
    }
}
