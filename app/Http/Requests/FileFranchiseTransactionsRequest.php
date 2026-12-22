<?php

namespace App\Http\Requests;

use App\Enums\TransactionType;
use App\Models\FranchiseAmendment;
use App\Services\RecordReference;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class FileFranchiseTransactionsRequest extends FormRequest
{
    public const int MAX_ATTACHMENTS = 30;

    public const int MAX_TOTAL_ATTACHMENT_MEGABYTES = 30;

    protected function prepareForValidation(): void
    {
        $this->merge(['franchise_id' => app(RecordReference::class)->validatedId('franchises', $this->input('franchise_id'), 'franchise_id')]);
    }

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('view transactions');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $substitutionTypes = implode(',', TransactionType::SUBSTITUTION_FILING_TYPES);
        $requiresReplacement = 'required_if:filings.*.transaction_type,'.$substitutionTypes;
        $transferTypes = implode(',', TransactionType::TRANSFER_FILING_TYPES);
        $requiresNewOwner = 'required_if:filings.*.transaction_type,'.$transferTypes;
        $amendmentRules = [];
        foreach (['owner' => FranchiseAmendment::OWNER_FIELDS, 'vehicle' => FranchiseAmendment::VEHICLE_FIELDS] as $group => $fields) {
            $prefix = 'filings.*.amendment_details';
            $amendmentRules["{$prefix}.{$group}"] = ['required_with:'.$prefix.'.'.$group.'_id', 'array:'.implode(',', array_keys($fields)), 'min:1'];
            $amendmentRules["{$prefix}.{$group}_id"] = ['required_with:'.$prefix.'.'.$group, 'string', 'max:512'];
            foreach ($fields as $field => $max) {
                $amendmentRules["{$prefix}.{$group}.{$field}"] = ['sometimes', 'required', 'string', 'max:'.$max];
            }
        }

        return [
            'franchise_id' => ['required', 'integer', 'exists:franchises,id'],
            'filings' => ['required', 'array', 'list', 'min:1'],
            'filings.*' => ['required', 'array:transaction_type,attachments,reused_attachments,remarks,renewal_details,substitution_details,transfer_details,amendment_details'],
            'filings.*.transaction_type' => [...TransactionType::INPUT_RULES, 'distinct'],
            'filings.*.amendment_details' => ['sometimes', 'prohibited_unless:filings.*.transaction_type,'.implode(',', TransactionType::AMENDMENT_FILING_TYPES), 'array:owner_id,owner,vehicle_id,vehicle', 'min:1'],
            ...$amendmentRules,
            'filings.*.renewal_details' => ['sometimes', 'prohibited_unless:filings.*.transaction_type,'.implode(',', TransactionType::RENEWAL_FILING_TYPES), 'array:ttfo_number,plate_number,mv_file_no,vehicle_id'],
            'filings.*.renewal_details.ttfo_number' => ['nullable', 'string', 'max:50'],
            'filings.*.renewal_details.plate_number' => ['nullable', 'string', 'max:20'],
            'filings.*.renewal_details.mv_file_no' => ['nullable', 'string', 'max:50'],
            'filings.*.renewal_details.vehicle_id' => ['required_with:filings.*.renewal_details.plate_number,filings.*.renewal_details.mv_file_no', 'nullable', 'string', 'max:512'],
            'filings.*.substitution_details' => [$requiresReplacement, 'prohibited_unless:filings.*.transaction_type,'.$substitutionTypes, 'array:previous_vehicle_id,make_type,plate_number,motor_number,chassis_number,mv_file_no,conveyance'],
            'filings.*.substitution_details.previous_vehicle_id' => ['nullable', 'string', 'max:512'],
            'filings.*.substitution_details.make_type' => [$requiresReplacement, 'string', 'max:50'],
            'filings.*.substitution_details.plate_number' => [$requiresReplacement, 'string', 'max:20'],
            'filings.*.substitution_details.motor_number' => [$requiresReplacement, 'string', 'max:100'],
            'filings.*.substitution_details.chassis_number' => [$requiresReplacement, 'string', 'max:100'],
            'filings.*.substitution_details.mv_file_no' => ['nullable', 'string', 'max:50'],
            'filings.*.substitution_details.conveyance' => ['nullable', 'string', 'max:191'],
            'filings.*.transfer_details' => [$requiresNewOwner, 'prohibited_unless:filings.*.transaction_type,'.$transferTypes, 'array:first_name,middle_name,last_name,address,contact_number,liner_id,conveyance'],
            'filings.*.transfer_details.first_name' => [$requiresNewOwner, 'string', 'max:50'],
            'filings.*.transfer_details.middle_name' => ['nullable', 'string', 'max:50'],
            'filings.*.transfer_details.last_name' => [$requiresNewOwner, 'string', 'max:50'],
            'filings.*.transfer_details.address' => ['nullable', 'string', 'max:255'],
            'filings.*.transfer_details.contact_number' => ['nullable', 'string', 'max:20'],
            'filings.*.transfer_details.liner_id' => ['nullable', 'string', 'max:512'],
            'filings.*.transfer_details.conveyance' => ['nullable', 'string', 'max:191'],
            'filings.*.remarks' => ['nullable', 'string', 'max:5000'],
            'filings.*.attachments' => ['sometimes', 'array', 'list', 'max:'.self::MAX_ATTACHMENTS],
            'filings.*.attachments.*' => ['required', 'array:document_name,file'],
            'filings.*.attachments.*.document_name' => ['required', 'string', 'max:191'],
            'filings.*.attachments.*.file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'filings.*.reused_attachments' => ['sometimes', 'array', 'list', 'max:'.self::MAX_ATTACHMENTS],
            'filings.*.reused_attachments.*' => ['required', 'string', 'max:512'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            foreach ($this->input('filings', []) as $index => $filing) {
                $amendment = $filing['amendment_details'] ?? null;
                if ($amendment !== null && empty($amendment['owner']) && empty($amendment['vehicle'])) {
                    $validator->errors()->add("filings.{$index}.amendment_details", 'Enter at least one proposed owner or vehicle change.');
                }
            }

            $totalSize = 0;
            $attachmentCount = collect($this->input('filings', []))->sum(fn (array $filing): int => count($filing['reused_attachments'] ?? []));
            foreach ($this->file('filings', []) as $filing) {
                foreach ($filing['attachments'] ?? [] as $attachment) {
                    $attachmentCount++;
                    $totalSize += $attachment['file']->getSize();
                }
            }

            if ($attachmentCount > self::MAX_ATTACHMENTS) {
                $validator->errors()->add('filings', 'You can submit up to '.self::MAX_ATTACHMENTS.' attachments at once.');
            }

            if ($totalSize > self::MAX_TOTAL_ATTACHMENT_MEGABYTES * 1024 * 1024) {
                $validator->errors()->add('filings', 'Attachments must total no more than '.self::MAX_TOTAL_ATTACHMENT_MEGABYTES.' MB per submission.');
            }
        }];
    }
}
