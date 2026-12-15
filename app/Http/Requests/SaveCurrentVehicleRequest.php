<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SaveCurrentVehicleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('view franchise');
    }

    public function rules(): array
    {
        return [
            'make_type' => ['required', 'string', 'max:50'],
            'plate_number' => ['nullable', 'required_without_all:motor_number,chassis_number', 'string', 'max:20'],
            'mv_file_no' => ['sometimes', 'nullable', 'string', 'max:50'],
            'motor_number' => ['nullable', 'string', 'max:100'],
            'chassis_number' => ['nullable', 'string', 'max:100'],
        ];
    }
}
