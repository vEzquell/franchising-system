<?php

namespace App\Http\Controllers\Admin;

use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use App\Http\Requests\FileFranchiseTransactionsRequest;
use App\Http\Requests\StoreFranchiseTransactionRequest;
use App\Models\Attachment;
use App\Models\Franchise;
use App\Models\FranchiseOwner;
use App\Models\FranchiseOwnership;
use App\Models\FranchiseTransaction;
use App\Models\Liner;
use App\Models\Vehicle;
use App\Services\Admin\AttachmentService;
use App\Services\Admin\FranchiseDocuments;
use App\Services\Admin\FranchiseServices;
use App\Services\Admin\FranchiseTransactionService;
use App\Services\Admin\TransactionCorrectionService;
use App\Services\Admin\TransactionReport;
use App\Services\Admin\TransactionReportExport;
use App\Services\RecordReference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FranchiseTransactionController extends Controller
{
    private const STATUSES = ['pending', 'under_review', 'first_approved', 'ready_to_endorse', ...FranchiseTransaction::ENDORSED_STATUSES, 'rejected', 'cancelled'];

    public function __construct(private readonly RecordReference $references) {}

    public function show(Request $request, FranchiseTransaction $transaction, TransactionCorrectionService $corrections, FranchiseServices $franchises, FranchiseDocuments $documents): JsonResponse
    {
        $reviewer = $request->user();
        $showOwnerContacts = $reviewer->can('view franchise') && $reviewer->can('view owners');
        $renewalOwner = $showOwnerContacts ? 'renewal.owner' : 'renewal.owner:id,first_name,middle_name,last_name,suffix';
        $transaction = FranchiseTransaction::query()->withFilingVehicleId()->with([
            'franchise', 'creator:id,name', 'processor:id,name', 'firstApprover:id,name', 'secondApprover:id,name', 'endorser:id,name', 'approver:id,name',
            'vehicleDetails.vehicle', 'filingVehicle:id,make_type,plate_number,mv_file_no,motor_number,chassis_number',
            'attachments', $renewalOwner, 'substitution.previousVehicle', 'substitution.newVehicle',
            'amendment.changes', 'amendment.transfer', 'amendment.owner:id,first_name,middle_name,last_name,suffix',
            'amendment.vehicle:id,make_type,plate_number,motor_number',
        ])->findOrFail($transaction->id);

        $canProcess = $reviewer->can('process transactions');
        $correction = $corrections->latest($transaction, $this->references);
        $canResubmit = $transaction->status === 'rejected' && ($correction['open'] ?? false) && $transaction->created_by === $reviewer->id;
        $franchise = $transaction->franchise;
        $canEditRelatedRecords = $canResubmit && $franchise !== null && $reviewer->can(['view franchise', 'edit franchise']);
        $currentOwners = $franchise === null ? [] : $franchises->currentOwnerships(
            $franchise,
            showContacts: $showOwnerContacts,
            showDocuments: false,
            showTransactionDocuments: false,
        )->filter(fn (FranchiseOwnership $ownership): bool => $ownership->owner !== null)
            ->map(fn (FranchiseOwnership $ownership): array => [
                ...$this->references->serialize($ownership->owner),
                ...($canEditRelatedRecords && $showOwnerContacts ? ['edit_id' => $ownership->id, 'started_at' => $ownership->started_at->toDateString()] : []),
            ])->values()->all();
        $filingVehicle = $transaction->filingVehicle;
        $canEditFilingVehicle = $canResubmit && $franchise !== null && $filingVehicle !== null
            && $reviewer->can(['view franchise', 'update vehicle'])
            && $franchise->vehicleAssignments()->current()->where('vehicle_id', $filingVehicle->id)->exists();
        $transfer = $transaction->transfer_details;
        if ($transfer !== null && ! ($showOwnerContacts || $canProcess || $transaction->created_by === $reviewer->id)) {
            $transfer['new_owner'] = Arr::except($transfer['new_owner'], ['address', 'contact_number']);
        }
        $data = $this->references->serialize($transaction);
        $data['status'] = $transaction->workflowStatus();
        $flagged = ($correction['open'] ?? false) ? $correction['flagged_attachments'] : [];
        $visibleIds = [];
        $groups = $transaction->attachments->groupBy(fn (Attachment $attachment): string => $documents->key($attachment) ?? 'attachment-'.$attachment->id);
        foreach ($groups as $group) {
            $required = $group->filter(fn (Attachment $attachment): bool => in_array($this->references->encrypt('attachments', $attachment->id), $flagged, true));
            if ($required->isNotEmpty()) {
                array_push($visibleIds, ...$required->modelKeys());
            } else {
                $visibleIds[] = $group->sortBy([['updated_at', 'desc'], ['id', 'desc']])->first()->id;
            }
        }
        $data['attachments'] = $transaction->attachments->only($visibleIds)->values()->map(fn (Attachment $attachment): array => [
            ...$this->references->serialize($attachment),
            'document_key' => $documents->key($attachment),
            'can_rescan' => $attachment->document_type !== Attachment::GENERATED_PA,
        ])->all();
        if (isset($data['amendment']) && ! $showOwnerContacts) {
            $data['amendment']['changes'] = collect($data['amendment']['changes'])
                ->map(function (array $change) use ($canProcess, $transaction, $reviewer): array {
                    if (in_array($change['field_name'], ['owner.address', 'owner.contact_number'], true)) {
                        $change['old_value'] = null;
                        if (! $canProcess && $transaction->created_by !== $reviewer->id) {
                            $change['new_value'] = null;
                        }
                    }

                    return $change;
                })->all();
        }

        return response()->json([
            'transaction' => [
                ...$data,
                'current_owners' => $currentOwners,
                'substitution_details' => $transaction->substitution_details === null
                    ? null : Arr::only($transaction->substitution_details, ['previous_vehicle', 'new_vehicle']),
                'transfer_details' => $transfer === null ? null : Arr::only($transfer, ['new_owner', 'liner', 'conveyance']),
            ],
            'document_requirements' => $documents->requirements($transaction->transaction_type),
            'next_statuses' => $canProcess ? $transaction->nextStatuses($reviewer) : [],
            'review_restriction' => $canProcess && $transaction->nextStatuses() !== [] ? $transaction->reviewRestriction($reviewer) : null,
            'can_edit_report_fields' => $canProcess,
            'correction' => $correction,
            'can_resubmit_correction' => $canResubmit,
            'correction_attachment_limits' => $canResubmit ? [
                'files' => FileFranchiseTransactionsRequest::MAX_ATTACHMENTS,
                'totalMegabytes' => FileFranchiseTransactionsRequest::MAX_TOTAL_ATTACHMENT_MEGABYTES,
            ] : null,
            'correction_editors' => $canResubmit ? [
                'franchise_status' => $canEditRelatedRecords ? $franchise->recorded_status : null,
                'vehicle_id' => $canEditFilingVehicle ? $filingVehicle->id : null,
                ...($transfer !== null ? [
                    'transfer_liner_id' => isset($transfer['liner_id']) ? $this->references->encrypt('liners', $transfer['liner_id']) : null,
                    'current_liner' => $franchise?->liner?->only(['name', 'route']),
                    'liners' => $this->linerOptions(),
                ] : []),
            ] : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function updateReportFields(Request $request, FranchiseTransaction $transaction): JsonResponse
    {
        $fields = $request->validate([
            'remarks' => ['nullable', 'string', 'max:5000'],
        ]);
        $transaction->update($fields);

        return response()->json(['fields' => $transaction->only(['remarks'])]);
    }

    public function batchReport(Request $request, TransactionReport $report): JsonResponse
    {
        $filters = $this->reportFilters($request);
        $batch = $report->batch($filters['type'], (int) ($filters['batch'] ?? 1), $filters['status'] ?? '');
        $rows = Arr::pull($batch, 'transactions')->map(fn (FranchiseTransaction $transaction) => [
            'id' => $this->references->encrypt($transaction->getTable(), $transaction->id),
            ...$report->row($transaction),
        ]);

        return response()->json(['report' => [
            ...$batch,
            'data' => $rows,
            'prev_page_url' => $batch['current_page'] > 1 ? $request->fullUrlWithQuery(['batch' => $batch['current_page'] - 1]) : null,
            'next_page_url' => $batch['current_page'] < $batch['last_page'] ? $request->fullUrlWithQuery(['batch' => $batch['current_page'] + 1]) : null,
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function submitBatch(Request $request, TransactionReport $report): JsonResponse
    {
        $filters = $this->reportFilters($request);
        $data = $request->validate([
            'transaction_count' => ['required', 'integer', 'min:1', 'max:'.TransactionReport::BATCH_SIZE],
        ]);

        $report->submit($filters['type'], (int) ($filters['batch'] ?? 1), (int) $data['transaction_count'], $request->user());

        return response()->json(['message' => 'Batch marked as submitted.']);
    }

    public function endorseBatch(Request $request, FranchiseTransactionService $service): JsonResponse
    {
        $filters = $this->reportFilters($request);
        $data = $request->validate([
            'transaction_count' => ['required', 'integer', 'min:1', 'max:'.TransactionReport::BATCH_SIZE],
        ]);

        $service->endorseBatch($filters['type'], (int) ($filters['batch'] ?? 1), (int) $data['transaction_count'], $request->user());

        return response()->json(['message' => 'Batch endorsed. Filings still awaiting approval moved forward.']);
    }

    public function exportReport(Request $request, string $format, TransactionReport $report, TransactionReportExport $export): HttpResponse
    {
        $filters = $this->reportFilters($request);
        $status = $filters['status'] ?? '';
        $batch = $report->batch($filters['type'], (int) ($filters['batch'] ?? 1), $format === 'xlsx' ? '' : $status);
        $transactions = $batch['transactions'];
        if ($format === 'xlsx' && $batch['endorsed_at'] === null && $status !== '') {
            $transactions = $transactions->where('status', $status);
        }
        $rows = $report->exportRows($transactions);
        $filename = (Str::slug($batch['type_label']) ?: 'transactions').'-batch-'.$batch['current_page'].'.'.$format;

        if ($format === 'xlsx') {
            return $this->excelDownload($export->excel($rows), $filename);
        }

        $title = $batch['type_label'].' Transactions';
        $subtitle = 'Batch '.$batch['current_page'].' of '.$batch['last_page'].' | '.($status !== '' ? ucfirst(str_replace('_', ' ', $status)) : 'All statuses');
        $disposition = $request->boolean('preview') ? 'inline' : 'attachment';

        return response($export->pdf($title, $subtitle, $rows), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function exportWorkbook(Request $request, TransactionReport $report, TransactionReportExport $export): BinaryFileResponse
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(self::STATUSES)]]);

        return $this->excelDownload($export->allTypesExcel($report, $data['status'] ?? ''), 'transaction-summary.xlsx');
    }

    private function excelDownload(string $path, string $filename): BinaryFileResponse
    {
        clearstatcache(true, $path);

        return response()->download($path, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend(true);
    }

    /** @return array{type: string, batch?: int|numeric-string, status?: ?string} */
    private function reportFilters(Request $request): array
    {
        return $request->validate([
            'type' => [...TransactionType::INPUT_RULES, Rule::notIn([TransactionType::Sticker->value])],
            'batch' => ['sometimes', 'integer', 'min:1', 'max:4294967295'],
            'status' => ['nullable', Rule::in(self::STATUSES)],
        ]);
    }

    public function updateStatus(Request $request, FranchiseTransaction $transaction, FranchiseTransactionService $service): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'string'],
            'reason' => ['nullable', 'prohibited_unless:status,rejected', 'string', 'max:5000'],
            'flagged_attachments' => ['sometimes', 'prohibited_unless:status,rejected', 'array', 'list', 'max:'.FileFranchiseTransactionsRequest::MAX_ATTACHMENTS],
            'flagged_attachments.*' => ['required', 'string', 'max:512', 'distinct'],
        ]);
        $attachmentIds = array_map(
            fn (string $reference): int => $this->references->validatedId('attachments', $reference, 'flagged_attachments'),
            $data['flagged_attachments'] ?? [],
        );
        $message = $service->updateStatus($transaction, $data['status'], $request->user(), $data['reason'] ?? null, $attachmentIds);

        return response()->json(['message' => $message]);
    }

    public function resubmitCorrection(Request $request, FranchiseTransaction $transaction, TransactionCorrectionService $corrections): JsonResponse
    {
        abort_unless($transaction->created_by === $request->user()->id, 403);
        $data = $request->validate([
            'correction_id' => ['required', 'string', 'max:512'],
            'remarks' => ['present', 'nullable', 'string', 'max:5000'],
            'attachments' => ['sometimes', 'array', 'list', 'max:'.FileFranchiseTransactionsRequest::MAX_ATTACHMENTS],
            'attachments.*' => ['required', 'array:id,file'],
            'attachments.*.id' => ['required', 'string', 'max:512', 'distinct'],
            'attachments.*.file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'new_attachments' => ['sometimes', 'array', 'list', 'max:'.FileFranchiseTransactionsRequest::MAX_ATTACHMENTS],
            'new_attachments.*' => ['required', 'array:document_name,file'],
            'new_attachments.*.document_name' => ['required', 'string', 'max:191'],
            'new_attachments.*.file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            ...$this->correctionDetailRules(),
        ]);
        $correctionId = $this->references->validatedId('transaction_corrections', $data['correction_id'], 'correction_id');
        $replacements = [];
        $totalSize = 0;
        $additions = $data['new_attachments'] ?? [];

        foreach ($data['attachments'] ?? [] as $attachment) {
            $id = $this->references->validatedId('attachments', $attachment['id'], 'attachments');
            if (isset($replacements[$id])) {
                throw ValidationException::withMessages(['attachments' => 'Choose one replacement per attachment.']);
            }

            $replacements[$id] = $attachment['file'];
            $totalSize += $attachment['file']->getSize();
        }

        if (count($replacements) + count($additions) > FileFranchiseTransactionsRequest::MAX_ATTACHMENTS) {
            throw ValidationException::withMessages(['new_attachments' => 'You can submit up to '.FileFranchiseTransactionsRequest::MAX_ATTACHMENTS.' attachments at once.']);
        }
        foreach ($additions as $attachment) {
            $totalSize += $attachment['file']->getSize();
        }
        if ($totalSize > FileFranchiseTransactionsRequest::MAX_TOTAL_ATTACHMENT_MEGABYTES * 1024 * 1024) {
            throw ValidationException::withMessages(['attachments' => 'Attachments must total no more than '.FileFranchiseTransactionsRequest::MAX_TOTAL_ATTACHMENT_MEGABYTES.' MB.']);
        }

        $corrections->resubmit($transaction, $request->user(), $correctionId, $replacements, $data['remarks'], $data['details'] ?? [], $additions);

        return response()->json(['message' => 'Transaction resubmitted for review.']);
    }

    /** @return array<string, list<string>> */
    private function correctionDetailRules(): array
    {
        $rules = [
            'details' => ['sometimes', 'array:transfer,substitution,vehicle,renewal,certificate_issue_date'],
            'details.transfer' => ['sometimes', 'array:first_name,middle_name,last_name,address,contact_number,liner_id,conveyance'],
            'details.transfer.first_name' => ['sometimes', 'required', 'string', 'max:50'],
            'details.transfer.middle_name' => ['nullable', 'string', 'max:50'],
            'details.transfer.last_name' => ['sometimes', 'required', 'string', 'max:50'],
            'details.transfer.address' => ['nullable', 'string', 'max:255'],
            'details.transfer.contact_number' => ['nullable', 'string', 'max:20'],
            'details.transfer.liner_id' => ['nullable', 'string', 'max:512'],
            'details.transfer.conveyance' => ['nullable', 'string', 'max:191'],
            'details.substitution' => ['sometimes', 'array:make_type,plate_number,mv_file_no,motor_number,chassis_number,conveyance'],
            'details.substitution.conveyance' => ['nullable', 'string', 'max:191'],
            'details.vehicle' => ['sometimes', 'array:make_type,plate_number,mv_file_no,motor_number,chassis_number'],
            'details.renewal' => ['sometimes', 'array:renewal_date,new_expiration_date'],
            'details.renewal.renewal_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'details.renewal.new_expiration_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'details.certificate_issue_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
        ];
        foreach (['make_type' => 50, 'plate_number' => 20, 'mv_file_no' => 50, 'motor_number' => 100, 'chassis_number' => 100] as $field => $length) {
            $rules["details.vehicle.{$field}"] = ['sometimes', $field === 'make_type' ? 'required' : 'nullable', 'string', "max:{$length}"];
            $rules["details.substitution.{$field}"] = ['sometimes', $field === 'mv_file_no' ? 'nullable' : 'required', 'string', "max:{$length}"];
        }

        return $rules;
    }

    public function download(FranchiseTransaction $transaction, Attachment $attachment): StreamedResponse
    {
        abort_unless($attachment->franchise_transaction_id === $transaction->id, 404);
        abort_unless(Storage::disk($attachment->disk)->exists($attachment->path), 404);

        return Storage::disk($attachment->disk)->download($attachment->path, $attachment->original_name, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function supportingDocuments(Request $request, Franchise $franchise, FranchiseDocuments $documents): JsonResponse
    {
        $data = $request->validate(['type' => ['nullable', 'string', 'max:24']]);
        $type = $data['type'] ?? null;
        $saved = $documents->saved($franchise, $request->user(), $type);

        return response()->json([
            'requirements' => $documents->requirements($type),
            'saved' => $saved->map(fn (Attachment $attachment): array => $this->supportingDocumentData($franchise, $attachment, $type)),
            'can_save' => $request->user()->can('view franchise'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function saveSupportingDocument(Request $request, Franchise $franchise, FranchiseDocuments $documents, AttachmentService $attachments): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'string', 'max:24'],
            'document_key' => ['required', 'string', 'max:64'],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ]);

        $attachment = $documents->saveScan($franchise, $data['type'], $data['document_key'], $data['file'], $attachments);

        return response()->json(['document' => $this->supportingDocumentData($franchise, $attachment, $data['type'])]);
    }

    /** @return array<string, mixed> */
    private function supportingDocumentData(Franchise $franchise, Attachment $attachment, ?string $type): array
    {
        return [
            ...$this->references->serialize($attachment),
            'saved_at' => $attachment->updated_at,
            'preview_url' => route('transactions.documents.download', [
                'franchise' => $this->references->encrypt('franchises', $franchise->id),
                'attachment' => $this->references->encrypt('attachments', $attachment->id),
                'type' => $type,
            ]),
        ];
    }

    public function downloadSupportingDocument(Request $request, Franchise $franchise, Attachment $attachment, FranchiseDocuments $documents): StreamedResponse
    {
        abort_unless($request->user()->can('view franchise'), 403);
        $data = $request->validate(['type' => ['nullable', 'string', 'max:24']]);
        abort_unless($documents->saved($franchise, $request->user(), $data['type'] ?? null)->contains('id', $attachment->id), 404);

        return Storage::disk($attachment->disk)->download($attachment->path, $attachment->original_name, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function index(Request $request, FranchiseTransactionService $service, TransactionReport $report, TransactionCorrectionService $corrections): Response|JsonResponse|RedirectResponse
    {
        $stickerOnly = $request->routeIs('transactions.stickers');
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'type' => ['nullable', 'string', 'max:24'],
            'batch' => ['nullable', Rule::anyOf([
                ['integer', 'min:1', 'max:4294967295'],
                ['string', Rule::in(['latest', 'all'])],
            ])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'corrections' => ['sometimes', 'boolean'],
        ]);
        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? '';
        $type = $stickerOnly ? TransactionType::Sticker->value : ($filters['type'] ?? '');
        if (! $stickerOnly && $type === TransactionType::Sticker->value) {
            return to_route('transactions.stickers', Arr::except($request->query(), ['type', 'batch']));
        }

        $batchNumbers = $stickerOnly ? [] : $report->batchNumbers($type);
        $batchFilter = $stickerOnly ? 'all' : ($filters['batch'] ?? 'latest');
        $batchFilter = is_numeric($batchFilter) ? (int) $batchFilter : $batchFilter;
        $batch = match ($batchFilter) {
            'latest' => Arr::last($batchNumbers),
            'all' => null,
            default => $batchFilter,
        };
        $correctionsOnly = (bool) ($filters['corrections'] ?? false);
        $filerId = $request->user()->id;
        $openTransaction = $request->query('open_transaction');
        $data = [
            'transactions' => $service->paginate($search, $status, $correctionsOnly ? $filerId : null, $type, $batch)
                ->through(fn (FranchiseTransaction $transaction): array => [
                    ...$this->references->serialize($transaction),
                    'status' => $transaction->workflowStatus(),
                ]),
            'stickerOnly' => $stickerOnly,
            'filters' => ['search' => $search, 'status' => $status, 'corrections' => $correctionsOnly, 'type' => $type, 'batch' => $batchFilter],
            'batchNumbers' => $batchNumbers,
            'openTransaction' => $this->references->decrypt('franchise_transactions', $openTransaction) === null ? null : $openTransaction,
            'myCorrectionsCount' => FranchiseTransaction::query()->where('created_by', $filerId)
                ->where('transaction_type', $stickerOnly ? '=' : '!=', TransactionType::Sticker->value)
                ->whereExists($corrections->waiting())->count(),
            'filingAttachmentLimits' => [
                'files' => FileFranchiseTransactionsRequest::MAX_ATTACHMENTS,
                'totalMegabytes' => FileFranchiseTransactionsRequest::MAX_TOTAL_ATTACHMENT_MEGABYTES,
            ],
            'canSubmitBatches' => $request->user()->can('submit indorsement'),
            'canProcessTransactions' => $request->user()->can('process transactions'),
            'canPrintCertificates' => ! $stickerOnly && $request->user()->can(['process transactions', 'view franchise', 'view owners']),
            'reportTypes' => $stickerOnly ? [] : $report->types(),
        ];

        return $request->wantsJson() ? response()->json($data) : Inertia::render('Admin/Transactions/Index', $data);
    }

    public function franchises(Request $request): JsonResponse
    {
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:50']]);
        $franchiseId = $this->references->validatedId('franchises', $request->query('id'), 'id');
        $query = Franchise::query()->select(['id', 'franchise_number', 'expiration_date']);
        if ($franchiseId !== null) {
            $query->whereKey($franchiseId);
        } else {
            $search = trim($filters['search'] ?? '');
            $query->where('franchise_number', 'like', '%'.$search.'%');
        }

        return response()->json([
            'franchises' => $query->orderBy('franchise_number')->limit(20)->get()->map($this->references->serialize(...)),
        ]);
    }

    public function renewalDetails(Request $request, Franchise $franchise, FranchiseServices $franchises): JsonResponse
    {
        $user = $request->user();
        $canViewFranchise = $user->can('view franchise');
        $canEditOwner = $canViewFranchise && $user->can('view owners');
        $canAddVehicle = $canViewFranchise && $user->can('add vehicle');
        $canUpdateVehicle = $canViewFranchise && $user->can('update vehicle');
        $ownerships = $franchises->currentOwnerships($franchise, $canEditOwner, false, false)
            ->filter(fn (FranchiseOwnership $ownership): bool => $ownership->owner !== null)->values();
        $withTrailingPeriod = static function (?string $value): ?string {
            $namePart = rtrim(ltrim($value ?? ''), ". \t\n\r\0\x0B");

            return $namePart === '' ? null : $namePart.'.';
        };
        $owners = $ownerships->pluck('owner')->map(fn (FranchiseOwner $owner): string => implode(' ', array_filter([
            $owner->first_name,
            $withTrailingPeriod($owner->middle_name),
            $owner->last_name,
            $withTrailingPeriod($owner->suffix),
        ])))->values();
        $vehicles = $franchise->vehicleAssignments()->current()
            ->with('vehicle:id,make_type,plate_number,mv_file_no,motor_number,chassis_number')
            ->orderByDesc('started_at')->orderByDesc('id')->get()->pluck('vehicle')->filter()
            ->map(fn (Vehicle $vehicle): array => [
                ...$this->references->serialize($vehicle),
                ...($canUpdateVehicle ? ['edit_id' => $vehicle->id] : []),
            ])->values();

        return response()->json([
            'franchise' => [
                ...$franchise->only(['franchise_number', 'status', 'recorded_status', 'date_issued', 'expiration_date', 'ttfo_number']),
                ...($canAddVehicle && $vehicles->isEmpty() ? ['id' => $franchise->id] : []),
            ],
            'owners' => $owners,
            ...($request->boolean('include_amendment') ? [
                'amendment_owners' => $ownerships->pluck('owner')->unique('id')->values()->map($this->references->serialize(...)),
            ] : []),
            'current_ownerships' => $canEditOwner ? $ownerships->map(fn (FranchiseOwnership $ownership): array => $ownership->only(['id', 'started_at', 'owner'])) : [],
            'vehicles' => $vehicles,
            ...($request->boolean('include_transfer') ? [
                'current_liner' => $franchise->liner?->only(['name', 'route']),
                'liners' => $this->linerOptions(),
            ] : []),
            'can_update_vehicle' => $canUpdateVehicle,
            'can_edit_franchise' => $canViewFranchise && $user->can('edit franchise'),
        ])->header('Cache-Control', 'private, no-store');
    }

    /** @return list<array{id: string, name: string, route: string}> */
    private function linerOptions(): array
    {
        return Liner::query()->orderBy('name')->orderBy('route')->get(['id', 'name', 'route'])
            ->map($this->references->serialize(...))->all();
    }

    public function storeSelected(StoreFranchiseTransactionRequest $request, FranchiseTransactionService $service): JsonResponse
    {
        $data = $request->validated();
        $service->create(Franchise::findOrFail($data['franchise_id']), $data, $request->user());

        return response()->json(['message' => 'Transaction added.'], 201);
    }

    public function file(FileFranchiseTransactionsRequest $request, FranchiseTransactionService $service): JsonResponse
    {
        $data = $request->validated();
        $service->file((int) $data['franchise_id'], $data['filings'], $request->user());

        return response()->json(['count' => count($data['filings'])], 201);
    }

    public function options(Franchise $franchise): JsonResponse
    {
        return response()->json([
            'current_vehicles' => $franchise->vehicleAssignments()->current()->with('vehicle')->get()->pluck('vehicle')
                ->map($this->references->serialize(...)),
            'owners' => FranchiseOwner::orderBy('last_name')->orderBy('first_name')->get(['id', 'first_name', 'middle_name', 'last_name', 'suffix'])
                ->map($this->references->serialize(...)),
            'current_owner_ids' => $franchise->ownerships()->whereDate('started_at', '<=', today())
                ->where(fn ($query) => $query->whereNull('ended_at')->orWhereDate('ended_at', '>', today()))
                ->pluck('franchise_owner_id')->map(fn (int $id) => $this->references->encrypt('franchise_owners', $id)),
            'vehicles' => Vehicle::orderBy('id')->get(['id', 'make_type', 'plate_number', 'motor_number', 'chassis_number'])
                ->map($this->references->serialize(...)),
        ]);
    }

    public function store(StoreFranchiseTransactionRequest $request, Franchise $franchise, FranchiseTransactionService $service): JsonResponse
    {
        $service->create($franchise, $request->validated(), $request->user());

        return response()->json(['message' => 'Transaction added.'], 201);
    }
}
