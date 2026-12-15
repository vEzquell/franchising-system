<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\AssignVehicleRequest;
use App\Http\Requests\SaveCurrentVehicleRequest;
use App\Models\Franchise;
use App\Models\Vehicle;
use App\Services\Admin\VehicleService;
use Illuminate\Http\JsonResponse;

class VehicleAssignmentController extends Controller
{
    public function options(Franchise $franchise): JsonResponse
    {
        return response()->json([
            'vehicles' => Vehicle::orderBy('id')->get(),
            'current_assignment' => $franchise->vehicleAssignments()->current()->with('vehicle')
                ->orderByDesc('started_at')->orderByDesc('id')->first(),
        ]);
    }

    public function store(AssignVehicleRequest $request, Franchise $franchise, VehicleService $service): JsonResponse
    {
        $service->assign($franchise, $request->validated());

        return response()->json(['message' => 'Vehicle assigned.'], 201);
    }

    public function updateCurrent(SaveCurrentVehicleRequest $request, Franchise $franchise, string $vehicle, VehicleService $service): JsonResponse
    {
        $updated = $service->updateCurrent($franchise, $vehicle, $request->validated());

        return response()->json(['record' => $updated->only(['make_type', 'plate_number', 'mv_file_no', 'motor_number', 'chassis_number'])]);
    }
}
