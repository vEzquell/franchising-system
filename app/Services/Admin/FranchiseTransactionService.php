<?php

namespace App\Services\Admin;

use App\Enums\TransactionType;
use App\Http\Controllers\PDF\PA;
use App\Models\Attachment;
use App\Models\Franchise;
use App\Models\FranchiseOwnership;
use App\Models\FranchiseTransaction;
use App\Models\FranchiseTransfer;
use App\Models\Liner;
use App\Models\User;
use App\Services\RecordReference;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FranchiseTransactionService
{
    public function __construct(private readonly TransactionNotificationService $notifications) {}

    /** @param list<int> $attachmentIds */
    public function updateStatus(FranchiseTransaction $transaction, string $status, User $actor, ?string $reason = null, array $attachmentIds = []): string
    {
        return DB::transaction(function () use ($transaction, $status, $actor, $reason, $attachmentIds): string {
            $franchise = Franchise::query()->lockForUpdate()->findOrFail($transaction->franchise_id);
            if ($transaction->transaction_batch_id !== null) {
                DB::table('transaction_batches')->where('id', $transaction->transaction_batch_id)->lockForUpdate()->first();
            }
            $transaction = FranchiseTransaction::query()->lockForUpdate()->findOrFail($transaction->id);

            if ($status === 'for_payment' && $transaction->status === 'endorsed' && ! $transaction->releasesSticker()) {
                $transaction->update(['status' => 'for_payment']);
                $this->notifications->notifyFiler($transaction, $actor, 'Transaction ready for payment');

                return 'Transaction moved to For Payment.';
            }

            if ($status === 'released' && $transaction->workflowStatus() === 'ready_to_release') {
                $this->release($transaction, $franchise, $actor);

                return 'Transaction released.';
            }

            if (! in_array($status, $transaction->nextStatuses(), true)) {
                throw ValidationException::withMessages(['status' => 'This transaction cannot move to the selected status. Refresh its details and try again.']);
            }

            if (in_array($status, ['approved', 'rejected'], true) && ($restriction = $transaction->reviewRestriction($actor)) !== null) {
                throw ValidationException::withMessages(['status' => $restriction]);
            }

            if ($status === 'rejected') {
                if (blank($reason)) {
                    throw ValidationException::withMessages(['reason' => 'Enter what the filer needs to correct.']);
                }
                app(TransactionCorrectionService::class)->record($transaction, $actor, $reason, $attachmentIds);
            }

            if ($status === 'approved' && $transaction->first_approved_at === null) {
                $transaction->first_approved_by = $actor->id;
                $transaction->first_approved_at = now();
                if ($transaction->releasesSticker()) {
                    $transaction->transaction_batch_id = null;
                    $transaction->status = 'ready_to_release';
                    $transaction->save();
                    $this->notifications->notifyFiler($transaction, $actor, 'Sticker approved. Ready to release');
                    $this->notifications->notifyReviewers($transaction, $actor, 'Sticker ready to release');

                    return 'Sticker approved. Transaction is ready to release.';
                }

                $transaction->status = 'first_approved';
                $transaction->save();
                $this->notifications->notifyFiler($transaction, $actor, 'First approval recorded');
                $this->notifications->notifyReviewers($transaction, $actor, 'Ready for second approval');

                return 'First approval recorded. Awaiting a second staff reviewer.';
            }

            if ($status === 'approved') {
                return $this->recordSecondApproval($transaction, $actor);
            }

            $transaction->processed_by = $actor->id;
            $transaction->status = $status;
            $transaction->save();
            $this->notifications->notifyFiler($transaction, $actor, match ($status) {
                'rejected' => 'Returned for correction',
                'cancelled' => 'Transaction cancelled',
                'under_review' => 'Transaction under review',
            });

            return $status === 'rejected' ? 'Transaction returned to the filer for correction.' : 'Transaction status updated.';
        }, attempts: 3);
    }

    private function recordSecondApproval(FranchiseTransaction $transaction, User $actor): string
    {
        $reviewedAt = now();
        $transaction->second_approved_by = $actor->id;
        $transaction->second_approved_at = $reviewedAt;

        if ($transaction->transaction_batch_id === null) {
            $this->endorseTransaction($transaction, $actor, $reviewedAt);

            return 'Transaction endorsed. ready for payment.';
        }

        $transaction->status = 'ready_to_endorse';
        $transaction->save();
        $this->notifications->notifyFiler($transaction, $actor, 'Second approval recorded');

        return 'Second approval recorded. Transaction is ready to endorse.';
    }

    public function endorseBatch(string $type, int $number, int $expectedCount, User $actor): void
    {
        DB::transaction(function () use ($type, $number, $expectedCount, $actor): void {
            $series = DB::table('transaction_batches')->where('transaction_type', $type);
            (clone $series)->where('number', 1)->lockForUpdate()->first();
            $batch = $series->where('number', $number)->lockForUpdate()->first();
            abort_if($batch === null, 404, 'This transaction batch does not exist.');

            if ($batch->endorsed_at !== null) {
                return;
            }

            $transactions = FranchiseTransaction::query()->where('transaction_batch_id', $batch->id)
                ->orderBy('id')->lockForUpdate()->get();

            if ($transactions->count() !== $expectedCount) {
                throw ValidationException::withMessages(['transaction_count' => 'The batch has changed. Review it before endorsing.']);
            }
            if (! TransactionReport::canEndorse($transactions)) {
                throw ValidationException::withMessages(['transaction_count' => 'At least one transaction needs two staff approvals before the batch can be endorsed.']);
            }

            $endorsedAt = now();
            foreach ($transactions->filter(TransactionReport::readyForEndorsement(...)) as $transaction) {
                $this->endorseTransaction($transaction, $actor, $endorsedAt);
            }

            DB::table('transaction_batches')->where('id', $batch->id)->update([
                'endorsed_at' => $endorsedAt,
                'updated_at' => $endorsedAt,
            ]);

            $unfinished = $transactions->whereNotIn('status', [...FranchiseTransaction::ENDORSED_STATUSES, 'cancelled']);
            app(TransactionReport::class)->rollForward($type, $number, $unfinished->modelKeys());
        }, attempts: 3);
    }

    private function endorseTransaction(FranchiseTransaction $transaction, User $actor, Carbon $endorsedAt): void
    {
        $transaction->status = 'endorsed';
        $transaction->endorsed_by = $actor->id;
        $transaction->endorsed_at = $endorsedAt;
        $transaction->save();
        $this->notifications->notifyFiler($transaction, $actor, 'Transaction endorsed');
        $this->notifications->notifyReviewers($transaction, $actor, 'Ready for payment');
    }

    private function release(FranchiseTransaction $transaction, Franchise $franchise, User $actor): void
    {
        if ($transaction->releasesSticker()) {
            $releasedAt = now();
            $this->assignReleaseAttachments($transaction);
            $this->releaseSticker($franchise, $releasedAt, $actor);
            $transaction->transaction_batch_id = null;
            $this->recordRelease($transaction, $actor, $releasedAt);

            return;
        }

        $details = $transaction->certificate_details;
        $certificate = $transaction->attachments()->where('document_type', Attachment::GENERATED_CERTIFICATE)->first();
        if ($details === null || $certificate === null || ! Storage::disk($certificate->disk)->exists($certificate->path)) {
            throw ValidationException::withMessages(['status' => 'Generate and save the franchise certificate before release.']);
        }

        $this->validateCertificateDates($transaction, $franchise, $details);

        $this->assignReleaseAttachments($transaction);

        $franchise->update(Arr::only($details, ['ttfo_number', 'date_issued', 'expiration_date']));
        $transfer = $transaction->transfer_details === null
            ? $transaction->amendment?->transfer
            : $this->transferFromFiling($franchise, $transaction);
        if ($transfer !== null) {
            $upcomingOwnership = $franchise->ownerships()->where('pending_transfer_id', $transaction->id)->lockForUpdate()->first();
            $ownership = app(OwnerService::class)->transfer($franchise, $transfer, $upcomingOwnership);
            $transaction->attachments()->where('reuses_saved_file', false)->toBase()->update(['franchise_ownership_id' => $ownership->id]);
        }
        if ($transaction->substitution) {
            app(VehicleService::class)->substitute($franchise, $transaction->substitution);
        } elseif ($transaction->substitution_details !== null) {
            app(VehicleService::class)->substituteFromFiling($franchise, $transaction);
        }

        $transaction->approval_details = Arr::except($details, ['franchise', 'or_number']);

        Attachment::query()->updateOrCreate([
            'library_franchise_id' => $franchise->id,
            'library_document_key' => 'original_franchise_certificate',
        ], [
            ...$certificate->only(['original_name', 'disk', 'path', 'mime_type', 'size']),
            'document_name' => 'Franchise Certificate',
            'document_type' => 'PDF',
        ]);
        $this->recordRelease($transaction, $actor, now());
    }

    private function assignReleaseAttachments(FranchiseTransaction $transaction): void
    {
        $unassigned = $transaction->attachments()->where('reuses_saved_file', false)->whereNull('franchise_ownership_id');
        $ownershipId = $transaction->attachmentOwnershipId(FranchiseOwnership::query()->onTimeline());
        if ($ownershipId === null && $transaction->requirements_only && $transaction->transfer_details === null
            && (clone $unassigned)->whereNotIn('document_type', [Attachment::GENERATED_PA, Attachment::GENERATED_CERTIFICATE])->exists()) {
            throw ValidationException::withMessages(['status' => 'Assign exactly one franchise owner for the filing date before releasing its attachments.']);
        }
        if ($ownershipId !== null) {
            $unassigned->toBase()->update(['franchise_ownership_id' => $ownershipId]);
        }
    }

    private function recordRelease(FranchiseTransaction $transaction, User $actor, Carbon $releasedAt): void
    {
        $transaction->approved_at = $releasedAt;
        $transaction->approved_by = $actor->id;
        $transaction->status = 'released';
        $transaction->save();
        $this->notifications->notifyFiler($transaction, $actor, 'Transaction released');
    }

    /** @param array{date_issued: string, expiration_date: string} $details */
    public function validateCertificateDates(FranchiseTransaction $transaction, Franchise $franchise, array $details): void
    {
        if ($franchise->date_issued && $details['date_issued'] < $franchise->date_issued->toDateString()) {
            throw ValidationException::withMessages(['date_issued' => 'The issued date precedes the current certificate.']);
        }

        if (in_array($transaction->transaction_type, TransactionType::RENEWAL_FILING_TYPES, true)
            && $franchise->expiration_date && $details['expiration_date'] <= $franchise->expiration_date->toDateString()) {
            throw ValidationException::withMessages(['expiration_date' => 'The renewal must extend the current expiration date.']);
        }
    }

    private function releaseSticker(Franchise $franchise, Carbon $approvedAt, User $actor): void
    {
        $year = $approvedAt->copy()->setTimezone('Asia/Manila')->year;
        $stickers = DB::table('franchise_stickers')->where('franchise_id', $franchise->id)->where('year', $year);

        if ((clone $stickers)->where('status', 'released')->exists()) {
            return;
        }

        $number = Franchise::stickerNumberFrom($franchise->franchise_number);
        if ($number === null) {
            throw ValidationException::withMessages(['status' => 'The franchise number must end in digits before a sticker can be released.']);
        }

        $latestSticker = $stickers->latest('id')->lockForUpdate()->first(['id', 'status']);
        $release = [
            'sticker_number' => $number,
            'status' => 'released',
            'released_at' => $approvedAt,
            'released_by' => $actor->id,
            'updated_at' => $approvedAt,
        ];

        if ($latestSticker?->status === 'pending_release') {
            DB::table('franchise_stickers')->where('id', $latestSticker->id)->update($release);

            return;
        }

        DB::table('franchise_stickers')->insert($release + [
            'franchise_id' => $franchise->id,
            'year' => $year,
            'replaces_sticker_id' => $latestSticker?->id,
            'created_at' => $approvedAt,
        ]);
    }

    public function paginate(string $search = '', string $status = '', ?int $correctionFiler = null, string $type = '', ?int $batch = null): LengthAwarePaginator
    {
        $waiting = app(TransactionCorrectionService::class)->waiting()->selectRaw('1');
        $batches = DB::table('transaction_batches');

        return FranchiseTransaction::query()->with(['franchise:id,franchise_number', 'creator:id,name', 'approver:id,name'])->withCount('attachments')
            ->addSelect([
                'needs_correction' => (clone $waiting)->limit(1),
                'batch_number' => (clone $batches)->select('number')->whereColumn('id', 'franchise_transactions.transaction_batch_id'),
            ])
            ->when($correctionFiler !== null, fn (Builder $query) => $query->where('created_by', $correctionFiler)->whereExists($waiting))
            ->when($search !== '', fn (Builder $query) => $query->whereHas('franchise', fn (Builder $query) => $query->where('franchise_number', 'like', '%'.$search.'%')))
            ->when($status !== '', function (Builder $query) use ($status, $type): void {
                $statuses = $type === TransactionType::Sticker->value && $status === 'ready_to_release'
                    ? FranchiseTransaction::STICKER_RELEASE_STATUSES : [$status];
                $query->whereIn('status', $statuses);
            })
            ->when($type !== '',
                fn (Builder $query) => $query->where('transaction_type', $type),
                fn (Builder $query) => $query->where('transaction_type', '!=', TransactionType::Sticker->value),
            )
            ->when($batch !== null, fn (Builder $query) => $query->whereIn('transaction_batch_id', $batches->select('id')->where('number', $batch)))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(10)->withQueryString();
    }

    /**
     * @param list<array{
     *     transaction_type: string,
     *     remarks?: ?string,
     *     renewal_details?: array{ttfo_number?: ?string, plate_number?: ?string, mv_file_no?: ?string, vehicle_id?: ?string},
     *     substitution_details?: array{previous_vehicle_id?: ?string, make_type: string, plate_number: string, motor_number: string, chassis_number: string, mv_file_no?: ?string, conveyance?: ?string},
     *     transfer_details?: array{first_name: string, last_name: string, middle_name?: ?string, address?: ?string, contact_number?: ?string, liner_id?: ?string, conveyance?: ?string},
     *     amendment_details?: array{owner_id?: string, owner?: array<string, string>, vehicle_id?: string, vehicle?: array<string, string>},
     *     attachments?: list<array{document_name: string, file: UploadedFile}>,
     *     reused_attachments?: list<string>
     * }> $filings
     */
    public function file(int $franchiseId, array $filings, User $creator): void
    {
        $storedPaths = [];
        try {
            DB::transaction(function () use ($franchiseId, $filings, $creator, &$storedPaths): void {
                $franchise = Franchise::query()->lockForUpdate()->findOrFail($franchiseId);
                $report = app(TransactionReport::class);
                $batchIds = collect($filings)->pluck('transaction_type')->reject(fn (string $type): bool => $type === TransactionType::Sticker->value)
                    ->sort()->values()->mapWithKeys(fn (string $type): array => [$type => $report->allocateBatch($type)]);
                $filingGroupId = Str::uuid()->toString();

                $transactions = [];
                foreach ($filings as $index => $filing) {
                    $type = $filing['transaction_type'];
                    $transaction = $franchise->transactions()->create([
                        'filing_group_id' => $filingGroupId,
                        'transaction_type' => $type,
                        'transaction_batch_id' => $batchIds[$type] ?? null,
                        'remarks' => $filing['remarks'] ?? null,
                        'date_filed' => today()->toDateString(),
                        'status' => 'pending',
                        'created_by' => $creator->id,
                        'requirements_only' => true,
                        ...(! empty($filing['substitution_details']) ? [
                            'substitution_details' => $this->substitutionDetails(
                                $franchise, $filing['substitution_details'], "filings.{$index}.substitution_details.previous_vehicle_id",
                            ),
                        ] : []),
                        ...(! empty($filing['transfer_details']) ? [
                            'transfer_details' => $this->transferDetails($franchise, $filing['transfer_details'], "filings.{$index}.transfer_details"),
                        ] : []),
                    ]);

                    if (isset($filing['amendment_details'])) {
                        $this->recordFiledAmendment($franchise, $transaction, $filing['amendment_details'], "filings.{$index}.amendment_details");
                    }
                    if ($transaction->transfer_details !== null) {
                        $franchise->ownerships()->create(['pending_transfer_id' => $transaction->id]);
                    }
                    if (in_array($type, TransactionType::RENEWAL_FILING_TYPES, true) && ! empty($filing['renewal_details'])) {
                        $this->completeRenewalDetails($franchise, $filing['renewal_details'], $creator, "filings.{$index}.renewal_details");
                    }

                    $uploads = $filing['attachments'] ?? [];
                    if (! empty($filing['reused_attachments'])) {
                        app(FranchiseDocuments::class)->reuse($transaction, $franchise, $creator, $filing['reused_attachments'], $uploads, "filings.{$index}.reused_attachments");
                    }
                    $attachmentOwner = $uploads !== [] && $type === TransactionType::Sticker->value
                        ? $transaction->attachmentOwnershipId(FranchiseOwnership::query()->onTimeline())
                        : null;
                    app(AttachmentService::class)->store($transaction->attachments(), $uploads, 'transaction-attachments/'.$transaction->id, $storedPaths, $attachmentOwner);
                    $transactions[] = $transaction;
                }

                foreach ($transactions as $transaction) {
                    $this->saveProvisionalAuthority($transaction, $storedPaths);
                    $this->notifications->notifyReviewers($transaction, $creator, 'New transaction filed');
                }
            });
        } catch (\Throwable $exception) {
            if ($storedPaths) {
                Storage::disk('local')->delete($storedPaths);
            }
            throw $exception;
        }
    }

    /** @param array{owner_id?: string, owner?: array<string, string>, vehicle_id?: string, vehicle?: array<string, string>} $details */
    private function recordFiledAmendment(Franchise $franchise, FranchiseTransaction $transaction, array $details, string $field): void
    {
        $references = app(RecordReference::class);
        $owner = null;
        $vehicle = null;

        if (isset($details['owner_id'])) {
            $ownerId = $references->validatedId('franchise_owners', $details['owner_id'], "{$field}.owner_id");
            $owner = $franchise->ownerships()->current()->onTimeline()->where('franchise_owner_id', $ownerId)
                ->with('owner')->first()?->owner;
            if ($owner === null) {
                throw ValidationException::withMessages(["{$field}.owner_id" => 'Select a current owner of this franchise.']);
            }
        }

        if (isset($details['vehicle_id'])) {
            $vehicleId = $references->validatedId('vehicles', $details['vehicle_id'], "{$field}.vehicle_id");
            $vehicle = $franchise->vehicleAssignments()->current()->where('vehicle_id', $vehicleId)
                ->with('vehicle')->first()?->vehicle;
            if ($vehicle === null) {
                throw ValidationException::withMessages(["{$field}.vehicle_id" => 'Select a vehicle currently assigned to this franchise.']);
            }
        }

        $amendment = $transaction->amendment()->create([
            'amendment_type' => 'change_details',
            'franchise_owner_id' => $owner?->id,
            'vehicle_id' => $vehicle?->id,
        ]);

        foreach (['owner' => $owner, 'vehicle' => $vehicle] as $group => $record) {
            foreach ($details[$group] ?? [] as $attribute => $value) {
                $amendment->changes()->create([
                    'field_name' => "{$group}.{$attribute}",
                    'old_value' => $record->getRawOriginal($attribute),
                    'new_value' => $value,
                ]);
            }
        }
    }

    /**
     * @param  array{previous_vehicle_id?: ?string, make_type: string, plate_number: string, motor_number: string, chassis_number: string, mv_file_no?: ?string, conveyance?: ?string}  $details
     * @return array{previous_vehicle_id: ?int, previous_vehicle: ?array<string, mixed>, new_vehicle: array<string, string|null>}
     */
    private function substitutionDetails(Franchise $franchise, array $details, string $field): array
    {
        $vehicleId = app(RecordReference::class)->validatedId('vehicles', Arr::pull($details, 'previous_vehicle_id'), $field);
        $vehicles = $franchise->vehicleAssignments()->current()->with('vehicle')->get()->pluck('vehicle')->filter();
        $previous = $vehicles->firstWhere('id', $vehicleId);

        if ($previous === null && ($vehicleId !== null || $vehicles->isNotEmpty())) {
            throw ValidationException::withMessages([$field => 'Select a vehicle currently assigned to this franchise.']);
        }

        return [
            'previous_vehicle_id' => $vehicleId,
            'previous_vehicle' => $previous?->only(['make_type', 'plate_number', 'mv_file_no', 'motor_number', 'chassis_number']),
            'new_vehicle' => $details,
        ];
    }

    /**
     * @param  array{first_name: string, last_name: string, middle_name?: ?string, address?: ?string, contact_number?: ?string, liner_id?: ?string, conveyance?: ?string}  $details
     * @return array{previous_owner_id: int, new_owner: array<string, string|null>, liner_id: ?int, liner: ?array<string, string>, conveyance: ?string}
     */
    private function transferDetails(Franchise $franchise, array $details, string $field): array
    {
        $ownerships = $franchise->ownerships()->onTimeline()->current()->lockForUpdate()->get();
        if ($ownerships->count() !== 1) {
            throw ValidationException::withMessages([$field => 'This franchise must have exactly one current owner before a transfer can be filed.']);
        }

        $linerId = app(RecordReference::class)->validatedId('liners', $details['liner_id'] ?? null, "{$field}.liner_id");
        $liner = $linerId === null ? $franchise->liner : Liner::find($linerId);
        if ($linerId !== null && $liner === null) {
            throw ValidationException::withMessages(["{$field}.liner_id" => 'Select an available liner and route.']);
        }

        return [
            'previous_owner_id' => $ownerships->sole()->franchise_owner_id,
            'new_owner' => Arr::only($details, ['first_name', 'middle_name', 'last_name', 'address', 'contact_number']),
            'liner_id' => $linerId,
            'liner' => $liner?->only(['name', 'route']),
            'conveyance' => $details['conveyance'] ?? null,
        ];
    }

    private function transferFromFiling(Franchise $franchise, FranchiseTransaction $transaction): FranchiseTransfer
    {
        $details = $transaction->transfer_details;
        $linerId = $details['liner_id'];
        if ($linerId !== null) {
            $liner = Liner::query()->lockForUpdate()->find($linerId);
            if ($liner === null) {
                throw ValidationException::withMessages(['status' => 'The liner selected for this transfer is no longer available.']);
            }

            $franchise->liner()->associate($liner);
            $franchise->save();
        }

        $owner = app(OwnerService::class)->create($details['new_owner']);

        $amendment = $transaction->amendment()->first() ?? $transaction->amendment()->create(['amendment_type' => 'transfer_ownership']);

        return $amendment->transfer()->create([
            'previous_owner_id' => $details['previous_owner_id'],
            'new_owner_id' => $owner->id,
            'transfer_date' => today()->toDateString(),
        ]);
    }

    /** @param array{ttfo_number?: ?string, plate_number?: ?string, mv_file_no?: ?string, vehicle_id?: ?string} $details */
    private function completeRenewalDetails(Franchise $franchise, array $details, User $creator, string $field): void
    {
        $ttfoNumber = $details['ttfo_number'] ?? null;
        $vehicleFields = array_filter(Arr::only($details, ['plate_number', 'mv_file_no']), filled(...));
        if (blank($ttfoNumber) && $vehicleFields === []) {
            return;
        }

        abort_unless($creator->can('view franchise'), 403);

        if (filled($ttfoNumber) && $franchise->ttfo_number !== $ttfoNumber) {
            abort_unless($creator->can('edit franchise'), 403);

            if (filled($franchise->ttfo_number)) {
                throw ValidationException::withMessages(["{$field}.ttfo_number" => 'A TTFO number is already recorded. Refresh the renewal details.']);
            }

            $franchise->update(['ttfo_number' => $ttfoNumber]);
        }

        if ($vehicleFields !== []) {
            abort_unless($creator->can('update vehicle'), 403);

            $vehicleId = app(RecordReference::class)->validatedId('vehicles', $details['vehicle_id'] ?? null, "{$field}.vehicle_id");
            app(VehicleService::class)->fillMissingForRenewal($franchise, $vehicleId, $vehicleFields, $field);
        }
    }

    /** @param list<string> $storedPaths */
    private function saveProvisionalAuthority(FranchiseTransaction $transaction, array &$storedPaths): void
    {
        app(AttachmentService::class)->storeGeneratedPdf(
            $transaction->attachments(),
            'Provisional Authority',
            Attachment::GENERATED_PA,
            app(PA::class)->renderForTransaction($transaction)->getContent(),
            $storedPaths,
        );
    }

    public function create(Franchise $franchise, array $data, User $creator): FranchiseTransaction
    {
        $storedPaths = [];
        try {
            return DB::transaction(function () use ($franchise, $data, $creator, &$storedPaths) {
                $typeValue = $data['transaction_type'];
                $type = TransactionType::tryFrom($typeValue);
                $franchise = Franchise::query()->lockForUpdate()->findOrFail($franchise->id);
                $batchId = $type === TransactionType::Sticker ? null : app(TransactionReport::class)->allocateBatch($typeValue);
                $vehicle = null;
                if (! empty($data['vehicle'])) {
                    $vehicle = app(VehicleService::class)->resolve($data['vehicle']);
                    $transferReplacement = $type === TransactionType::Amendment
                        && $data['details']['amendment_type'] === 'transfer_ownership'
                        && ! empty($data['details']['change_vehicle']);
                    if ($type === TransactionType::Substitution || $transferReplacement) {
                        if ($vehicle->id === (int) ($data['details']['previous_vehicle_id'] ?? 0)) {
                            throw ValidationException::withMessages(['vehicle.id' => 'The replacement vehicle must differ from the previous vehicle.']);
                        }
                        $data['details']['new_vehicle_id'] = $vehicle->id;
                    }
                }
                $transaction = $franchise->transactions()->create([
                    'transaction_type' => $typeValue,
                    'transaction_batch_id' => $batchId,
                    // Legacy required DATE column; created_at is the authoritative filing timestamp.
                    'date_filed' => today()->toDateString(),
                    'certificate_issue_date' => $data['certificate_issue_date'] ?? null,
                    'remarks' => $data['remarks'] ?? null,
                    'status' => 'pending',
                    'created_by' => $creator->id,
                ]);
                $details = $data['details'] ?? [];
                if ($type === TransactionType::Renewal) {
                    $transaction->renewal()->create(Arr::only($details, ['franchise_owner_id', 'renewal_date', 'previous_expiration_date', 'new_expiration_date']));
                } elseif ($type === TransactionType::Substitution) {
                    $transaction->substitution()->create(Arr::only($details, ['previous_vehicle_id', 'new_vehicle_id', 'substitution_date', 'reason']));
                } elseif ($type === TransactionType::Amendment) {
                    $amendment = $transaction->amendment()->create(Arr::only($details, ['amendment_type', 'reason']));
                    if ($details['amendment_type'] === 'transfer_ownership') {
                        $amendment->transfer()->create(Arr::only($details, ['previous_owner_id', 'new_owner_id', 'transfer_date']));
                        if (! empty($details['change_vehicle'])) {
                            $transaction->substitution()->create([
                                ...Arr::only($details, ['previous_vehicle_id', 'new_vehicle_id', 'reason']),
                                'substitution_date' => $details['transfer_date'],
                            ]);
                        }
                    } else {
                        foreach ($details['changes'] as $change) {
                            $old = $change['field_name'] === 'route' ? null : $franchise->getRawOriginal($change['field_name']);
                            $amendment->changes()->create([
                                'field_name' => $change['field_name'], 'old_value' => $old, 'new_value' => $change['new_value'],
                            ]);
                        }
                    }
                }

                if ($vehicle) {
                    $snapshot = array_replace($vehicle->only(['make_type', 'plate_number', 'motor_number', 'chassis_number']), Arr::only($data['vehicle'], ['make_type', 'plate_number', 'motor_number', 'chassis_number']));
                    $transaction->vehicleDetails()->create([
                        'vehicle_id' => $vehicle->id,
                        'franchise_owner_id' => $type === TransactionType::Application ? ($details['franchise_owner_id'] ?? null) : null,
                        'vehicle_details' => $snapshot,
                    ]);
                }
                if (! empty($data['attachments'])) {
                    app(AttachmentService::class)->store(
                        $transaction->attachments(),
                        $data['attachments'],
                        'transaction-attachments/'.$transaction->id,
                        $storedPaths,
                        $transaction->attachmentOwnershipId(FranchiseOwnership::query()->onTimeline()),
                    );
                }

                $this->saveProvisionalAuthority($transaction, $storedPaths);
                $this->notifications->notifyReviewers($transaction, $creator, 'New transaction filed');

                return $transaction;
            });
        } catch (\Throwable $exception) {
            if ($storedPaths) {
                Storage::disk('local')->delete($storedPaths);
            }
            throw $exception;
        }
    }
}
