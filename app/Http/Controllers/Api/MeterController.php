<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MeterService;
use App\Support\UtilityAgentFields;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MeterController extends Controller
{
    public function __construct(private readonly MeterService $meterService) {}

    public function index(Request $request)
    {
        return response()->json($this->meterService->listForHousehold($request->user()->household));
    }

    public function store(Request $request)
    {
        $v = $request->validate([
            'name' => 'required|string',
            'unit' => 'required|string',
            'location' => 'nullable|string',
            'serviceId' => 'sometimes|nullable|integer',
            'serviceType' => ['sometimes', 'nullable', Rule::in(UtilityAgentFields::SERVICE_TYPES)],
            'meterRole' => ['sometimes', 'nullable', Rule::in(UtilityAgentFields::METER_ROLES)],
            'weatherLocationLabel' => 'sometimes|nullable|string|max:191',
            'weatherLatitude' => 'sometimes|nullable|numeric|between:-90,90',
            'weatherLongitude' => 'sometimes|nullable|numeric|between:-180,180',
        ]);

        try {
            return response()->json($this->meterService->create($request->user()->household, $v), 201);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function update(Request $request, $id)
    {
        $v = $request->validate([
            'name' => 'sometimes|string',
            'unit' => 'sometimes|string',
            'location' => 'sometimes|nullable|string',
            'serviceId' => 'sometimes|nullable|integer',
            'serviceType' => ['sometimes', 'nullable', Rule::in(UtilityAgentFields::SERVICE_TYPES)],
            'meterRole' => ['sometimes', 'nullable', Rule::in(UtilityAgentFields::METER_ROLES)],
            'weatherLocationLabel' => 'sometimes|nullable|string|max:191',
            'weatherLatitude' => 'sometimes|nullable|numeric|between:-90,90',
            'weatherLongitude' => 'sometimes|nullable|numeric|between:-180,180',
        ]);

        try {
            return response()->json($this->meterService->update($request->user()->household, $id, $v));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function show(Request $request, $id)
    {
        return response()->json($this->meterService->show($request->user()->household, $id));
    }

    public function addReading(Request $request, $id)
    {
        $v = $request->validate([
            'value' => 'required|numeric',
            'date' => 'required|date',
        ]);

        return response()->json(
            $this->meterService->addReading($request->user()->household, $id, $v, $request),
        );
    }

    public function updateReading(Request $request, $meterId, $readingId)
    {
        $v = $request->validate([
            'value' => 'required|numeric',
            'date' => 'required|date',
        ]);

        return response()->json(
            $this->meterService->updateReading($request->user()->household, $meterId, $readingId, $v, $request),
        );
    }

    public function deleteReading(Request $request, $meterId, $readingId)
    {
        return response()->json(
            $this->meterService->deleteReading($request->user()->household, $meterId, $readingId),
        );
    }

    public function bulkDeleteReadings(Request $request, $meterId)
    {
        $v = $request->validate([
            'reading_ids' => 'required|array|min:1',
            'reading_ids.*' => 'integer',
        ]);

        return response()->json(
            $this->meterService->deleteReadingsBulk($request->user()->household, $meterId, $v['reading_ids']),
        );
    }

    public function destroy($id)
    {
        $this->meterService->delete(auth()->user()->household_id, $id);

        return response()->json(null, 204);
    }
}
