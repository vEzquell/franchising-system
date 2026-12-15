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
use App\Models\Vehicle;
use App\Services\Admin\FranchiseServices;
use App\Services\Admin\FranchiseTransactionService;
use App\Services\Admin\TransactionCorrectionService;
use App\Services\Admin\TransactionReport;
use App\Services\Admin\TransactionReportExport;
use App\Services\RecordReference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FranchiseTransactionController extends Controller
{
    private const STATUSES = ['pending', 'under_review', 'first_approved', 'ready_to_endorse', 'endorsed', 'approved', 'rejected', 'cancelled'];

    public function __construct(private readonly RecordReference $references) {}

    public function show(Request $request, FranchiseTransaction $transaction, TransactionCorrectionService $corrections, FranchiseServices $franchises): JsonResponse
    {
        $reviewer = $request->user();
        $showOwnerContacts = $reviewer->can('view franchise') && $reviewer->can('view owners');
        $renewalOwner = $showOwnerContacts ? 'renewal.owner' : 'renewal.owner:id,first_name,middle_name,last_name,suffix';
        $transaction = FranchiseTransaction::query()->withFilingVehicleId()->with([
            'franchise', 'creator:id,name', 'processor:id,name', 'firstApprover:id,name', 'secondApprover:id,name', 'endorser:id,name', 'approver:id,name',
            'vehicleDetails.vehicle', 'filingVehicle:id,make_type,plate_number,mv_file_no,motor_number,chassis_number',
            'attachments', $renewalOwner, 'substitution.previousVehicle', 'substitution.newVehicle',
            'amendment.changes', 'amendment.transfer',
        ])->findOrFail($transaction->id);

        $currentOwners = $transaction->franchise === null ? [] : $franchises->currentOwnerships(
            $transaction->franchise,
            showContacts: $showOwnerContacts,
            showDocuments: false,
            showTransactionDocuments: false,
        )->pluck('owner')->filter()->values()->map($this->references->serialize(...))->all();
        $canProcess = $reviewer->can('process transactions');
        $correction = $corrections->latest($transaction, $this->references);

        return response()->json([
            'transaction' => [
                ...$this->references->serialize($transaction),
                'current_owners' => $currentOwners,
                'substitution_details' => $transaction->substitution_details === null
                    ? null : Arr::only($transaction->substitution_details, ['previous_vehicle', 'new_vehicle']),
            ],
            'releases_sticker' => $transaction->releasesSticker(),
            'next_statuses' => $canProcess ? $transaction->nextStatuses($reviewer) : [],
            'can_approve' => $canProcess && $transaction->status === 'endorsed',
            'review_restriction' => $canProcess && $transaction->nextStatuses() !== [] ? $transaction->reviewRestriction($reviewer) : null,
            'can_edit_report_fields' => $canProcess,
            'correction' => $correction,
            'can_resubmit_correction' => $transaction->status === 'rejected' && ($correction['open'] ?? false) && $transaction->created_by === $reviewer->id,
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

        return response()->json(['message' => 'Batch endorsed. Its transactions are ready for final approval.']);
    }

    public function exportReport(Request $request, string $format, TransactionReport $report, TransactionReportExport $export): HttpResponse
    {
        $filters = $this->reportFilters($request);
        $status = $filters['status'] ?? '';
        $batch = $report->batch($filters['type'], (int) ($filters['batch'] ?? 1), $status);
        $rows = $report->exportRows($batch['transactions']);
        $filename = (Str::slug($batch['type_label']) ?: 'transactions').'-batch-'.$batch['current_page'].'.'.$format;

        if ($format === 'xlsx') {
            $path = $export->excel($rows);
            clearstatcache(true, $path);

            return response()->download($path, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'private, no-store',
            ])->deleteFileAfterSend(true);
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

    /** @return array{type: string, batch?: int|numeric-string, status?: ?string} */
    private function reportFilters(Request $request): array
    {
        return $request->validate([
            'type' => TransactionType::INPUT_RULES,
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

    public function approve(Request $request, FranchiseTransaction $transaction, FranchiseTransactionService $service): JsonResponse
    {
        $details = $request->validate([
            'ttfo_number' => ['required', 'string', 'max:50'],
            'date_issued' => ['required', 'date_format:Y-m-d'],
            'expiration_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_issued'],
            'sp_resolution_number' => ['required', 'string', 'max:100'],
            'sp_resolution_approved_date' => ['required', 'date_format:Y-m-d'],
            'entered_and_controlled_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:sp_resolution_approved_date'],
        ]);

        $service->approve($transaction, $request->user(), $details);

        return response()->json(['message' => 'Transaction approved.']);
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
        ]);
        $correctionId = $this->references->validatedId('transaction_corrections', $data['correction_id'], 'correction_id');
        $replacements = [];
        $totalSize = 0;

        foreach ($data['attachments'] ?? [] as $attachment) {
            $id = $this->references->validatedId('attachments', $attachment['id'], 'attachments');
            if (isset($replacements[$id])) {
                throw ValidationException::withMessages(['attachments' => 'Choose one replacement per attachment.']);
            }

            $replacements[$id] = $attachment['file'];
            $totalSize += $attachment['file']->getSize();
        }

        if ($totalSize > FileFranchiseTransactionsRequest::MAX_TOTAL_ATTACHMENT_MEGABYTES * 1024 * 1024) {
            throw ValidationException::withMessages(['attachments' => 'Attachments must total no more than '.FileFranchiseTransactionsRequest::MAX_TOTAL_ATTACHMENT_MEGABYTES.' MB.']);
        }

        $corrections->resubmit($transaction, $request->user(), $correctionId, $replacements, $data['remarks']);

        return response()->json(['message' => 'Transaction resubmitted for review.']);
    }

    public function download(FranchiseTransaction $transaction, Attachment $attachment): StreamedResponse
    {
        abort_unless($attachment->franchise_transaction_id === $transaction->id, 404);
        abort_unless(Storage::disk($attachment->disk)->exists($attachment->path), 404);

        return Storage::disk($attachment->disk)->download($attachment->path, $attachment->original_name);
    }

    public function index(Request $request, FranchiseTransactionService $service, TransactionReport $report, TransactionCorrectionService $corrections): Response|JsonResponse
    {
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
        $type = $filters['type'] ?? '';
        $batchNumbers = $report->batchNumbers($type);
        $batchFilter = $filters['batch'] ?? 'latest';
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
                ->through($this->references->serialize(...)),
            'filters' => ['search' => $search, 'status' => $status, 'corrections' => $correctionsOnly, 'type' => $type, 'batch' => $batchFilter],
            'batchNumbers' => $batchNumbers,
            'openTransaction' => $this->references->decrypt('franchise_transactions', $openTransaction) === null ? null : $openTransaction,
            'myCorrectionsCount' => FranchiseTransaction::query()->where('created_by', $filerId)->whereExists($corrections->waiting())->count(),
            'filingAttachmentLimits' => [
                'files' => FileFranchiseTransactionsRequest::MAX_ATTACHMENTS,
                'totalMegabytes' => FileFranchiseTransactionsRequest::MAX_TOTAL_ATTACHMENT_MEGABYTES,
            ],
            'canSubmitBatches' => $request->user()->can('submit indorsement'),
            'reportTypes' => $report->types(),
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
        $canEditFranchise = $request->user()->can('view franchise');
        $canEditOwner = $canEditFranchise && $request->user()->can('view owners');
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
                ...($canEditFranchise ? ['edit_id' => $vehicle->id] : []),
            ])->values();

        return response()->json([
            'franchise' => $franchise->only(['franchise_number', 'status', 'recorded_status', 'date_issued', 'expiration_date', 'ttfo_number']),
            'owners' => $owners,
            'current_ownerships' => $canEditOwner ? $ownerships->map(fn (FranchiseOwnership $ownership): array => $ownership->only(['id', 'started_at', 'owner'])) : [],
            'vehicles' => $vehicles,
            'can_edit_missing' => $canEditFranchise,
        ])->header('Cache-Control', 'private, no-store');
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
