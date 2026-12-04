<?php

namespace App\Http\Requests;

use App\Services\RecordReference;
use Illuminate\Foundation\Http\FormRequest;

class StorePreviousOwnershipRequest extends FormRequest
{
    use ValidatesOwnershipAttachments;

    protected function prepareForValidation(): void
    {
        $references = app(RecordReference::class);
        foreach (['franchise_id' => 'franchises', 'franchise_owner_id' => 'franchise_owners'] as $field => $table) {
            if ($this->filled($field)) {
                $this->merge([$field => $references->validatedId($table, $this->input($field), $field)]);
            }
        }
    }

    public function authorize(): bool
    {
        return $this->user()->can('view ownerships')
            && (! $this->filled('owner') || $this->user()->can('view owners'));
    }

    public function rules(): array
    {
        return [
            'franchise_id' => ['required', 'integer', 'exists:franchises,id'],
            'franchise_owner_id' => ['required_without:owner', 'nullable', 'integer', 'exists:franchise_owners,id', 'prohibits:owner'],
            'owner' => ['required_without:franchise_owner_id', 'array:first_name,middle_name,last_name,suffix'],
            'owner.first_name' => ['required_with:owner', 'string', 'max:50'],
            'owner.middle_name' => ['nullable', 'string', 'max:50'],
            'owner.last_name' => ['required_with:owner', 'string', 'max:50'],
            'owner.suffix' => ['nullable', 'string', 'max:20'],
            'confirm_distinct_owner' => ['sometimes', 'boolean', 'prohibits:franchise_owner_id'],
            'started_at' => ['bail', 'required', 'date_format:Y-m-d'],
            'ended_at' => ['bail', 'required', 'date_format:Y-m-d', 'after:started_at', 'before_or_equal:'.today()->toDateString()],
            ...$this->ownershipAttachmentRules(required: false),
        ];
    }
}
