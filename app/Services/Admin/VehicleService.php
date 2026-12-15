<?php

namespace App\Services\Admin;

use App\Models\Franchise;
use App\Models\FranchiseSubstitution;
use App\Models\FranchiseTransaction;
use App\Models\FranchiseVehicleAssignment;
use App\Models\Vehicle;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VehicleService
{
    public function substituteFromFiling(Franchise $franchise, FranchiseTransaction $transaction): void
    {
        $details = $transaction->substitution_details;
        $date = today()->toDateString();
        $previousId = $details['previous_vehicle_id'] ?? null;

        if ($previousId === null && $details['previous_vehicle'] !== null) {
            $previousDetails = collect($details['previous_vehicle']);
            $matches = $franchise->vehicleAssignments()->current()->with('vehicle')->get()->pluck('vehicle')
                ->filter(fn (Vehicle $vehicle): bool => $previousDetails->every(
                    fn (mixed $value, string $field): bool => $vehicle->getAttribute($field) === $value,
                ));

            if ($matches->count() !== 1) {
                throw ValidationException::withMessages(['status' => 'The previous unit recorded in the filing does not match a single current vehicle.']);
            }

            $previousId = $matches->sole()->id;
        }

        $vehicle = $this->resolve(['mode' => 'new', ...$details['new_vehicle']]);
        if ($previousId === null) {
            $this->assign($franchise, ['vehicle' => ['mode' => 'existing', 'id' => $vehicle->id], 'started_at' => $date]);

            return;
        }

        $substitution = new FranchiseSubstitution([
            'previous_vehicle_id' => $previousId,
            'new_vehicle_id' => $vehicle->id,
            'substitution_date' => $date,
        ]);
        $this->substitute($franchise, $substitution);
        $transaction->substitution()->save($substitution);
    }

    public function substitute(Franchise $franchise, FranchiseSubstitution $substitution): void
    {
        $date = $substitution->substitution_date->toDateString();
        $assignments = $franchise->vehicleAssignments()
            ->where('vehicle_id', $substitution->previous_vehicle_id)
            ->whereDate('started_at', '<=', $date)
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhereDate('ended_at', '>', $date))
            ->lockForUpdate()
            ->get();

        if ($assignments->count() !== 1) {
            throw ValidationException::withMessages(['status' => 'The previous vehicle is no longer assigned on the substitution date.']);
        }

        $assignments->sole()->update(['ended_at' => $date]);
        $this->assign($franchise, [
            'vehicle' => ['mode' => 'existing', 'id' => $substitution->new_vehicle_id],
            'started_at' => $date,
        ]);
    }

    public function resolve(array $data): Vehicle
    {
        if ($data['mode'] === 'existing') {
            return Vehicle::findOrFail($data['id']);
        }

        return $this->saveVehicle(new Vehicle, Arr::only($data, ['make_type', 'plate_number', 'motor_number', 'chassis_number', 'mv_file_no']), 'vehicle.plate_number');
    }

    public function updateCurrent(Franchise $franchise, string $vehicleId, array $data): Vehicle
    {
        return DB::transaction(function () use ($franchise, $vehicleId, $data): Vehicle {
            $franchise = Franchise::query()->lockForUpdate()->findOrFail($franchise->id);
            $assignment = $franchise->vehicleAssignments()->current()->where('vehicle_id', $vehicleId)->firstOrFail();
            $vehicle = $assignment->vehicle()->lockForUpdate()->firstOrFail();

            return $this->saveVehicle($vehicle, $data, 'plate_number');
        });
    }

    /** @param array{plate_number?: string, mv_file_no?: string} $values */
    public function fillMissingForRenewal(Franchise $franchise, ?int $vehicleId, array $values, string $field): void
    {
        $currentIds = $franchise->vehicleAssignments()->current()->limit(2)->pluck('vehicle_id');
        if ($vehicleId === null || $currentIds->count() !== 1 || (int) $currentIds->sole() !== $vehicleId) {
            throw ValidationException::withMessages(["{$field}.vehicle_id" => 'The current vehicle has changed. Refresh the renewal details.']);
        }

        $vehicle = Vehicle::query()->lockForUpdate()->findOrFail($vehicleId);
        foreach ($values as $name => $value) {
            if (filled($vehicle->{$name}) && $vehicle->{$name} !== $value) {
                throw ValidationException::withMessages(["{$field}.{$name}" => 'This vehicle field is already recorded. Refresh the renewal details.']);
            }
        }

        $this->saveVehicle($vehicle, $values, "{$field}.plate_number");
    }

    private function saveVehicle(Vehicle $vehicle, array $data, string $errorField): Vehicle
    {
        try {
            $vehicle->fill($data)->save();
        } catch (UniqueConstraintViolationException $exception) {
            if (! str_contains($exception->getPrevious()->getMessage(), 'vehicles_details_unique')) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                $errorField => 'A vehicle with these same details already exists.',
            ]);
        }

        return $vehicle;
    }

    public function assign(Franchise $franchise, array $data): FranchiseVehicleAssignment
    {
        return DB::transaction(function () use ($franchise, $data) {
            $franchise = Franchise::query()->lockForUpdate()->findOrFail($franchise->id);
            $vehicle = $this->resolve($data['vehicle']);
            Vehicle::whereKey($vehicle->id)->lockForUpdate()->firstOrFail();
            $overlap = FranchiseVehicleAssignment::where(fn ($query) => $query->where('franchise_id', $franchise->id)->orWhere('vehicle_id', $vehicle->id))
                ->where(fn ($query) => $query->whereNull('ended_at')->orWhereDate('ended_at', '>', $data['started_at']))->exists();
            if ($overlap) {
                throw ValidationException::withMessages(['vehicle.id' => 'The franchise or vehicle already has an overlapping assignment. Use a substitution request to replace it.']);
            }

            return $franchise->vehicleAssignments()->create(['vehicle_id' => $vehicle->id, 'started_at' => $data['started_at']]);
        });
    }
}
