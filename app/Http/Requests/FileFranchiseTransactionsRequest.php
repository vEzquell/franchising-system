<?php

namespace App\Http\Requests;

use App\Enums\TransactionType;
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
        return [
            'franchise_id' => ['required', 'integer', 'exists:franchises,id'],
            'filings' => ['required', 'array', 'list', 'min:1'],
            'filings.*' => ['required', 'array:transaction_type,attachments,remarks,renewal_details'],
            'filings.*.transaction_type' => [...TransactionType::INPUT_RULES, 'distinct'],
            'filings.*.renewal_details' => ['sometimes', 'prohibited_unless:filings.*.transaction_type,renewal', 'array:ttfo_number,plate_number,mv_file_no,vehicle_id'],
            'filings.*.renewal_details.ttfo_number' => ['nullable', 'string', 'max:50'],
            'filings.*.renewal_details.plate_number' => ['nullable', 'string', 'max:20'],
            'filings.*.renewal_details.mv_file_no' => ['nullable', 'string', 'max:50'],
            'filings.*.renewal_details.vehicle_id' => ['required_with:filings.*.renewal_details.plate_number,filings.*.renewal_details.mv_file_no', 'nullable', 'string', 'max:512'],
            'filings.*.remarks' => ['nullable', 'string', 'max:5000'],
            'filings.*.attachments' => ['sometimes', 'array', 'list', 'max:'.self::MAX_ATTACHMENTS],
            'filings.*.attachments.*' => ['required', 'array:document_name,file'],
            'filings.*.attachments.*.document_name' => ['required', 'string', 'max:191'],
            'filings.*.attachments.*.file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $totalSize = 0;
            $attachmentCount = 0;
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
