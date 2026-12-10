<?php

namespace App\Services\Admin;

use App\Enums\TransactionType;
use App\Models\Franchise;
use App\Models\FranchiseOwnership;
use App\Models\FranchiseTransaction;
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
            $transaction = FranchiseTransaction::query()->lockForUpdate()->findOrFail($transaction->id);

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
                $transaction->status = 'under_review';
                $transaction->save();
                $this->notifications->notifyFiler($transaction, $actor, 'First approval recorded');
                $this->notifications->notifyReviewers($transaction, $actor, 'Ready for second approval');

                return 'First approval recorded. Awaiting a second staff reviewer.';
            }

            if ($status === 'approved') {
                if ($transaction->requirements_only && $transaction->attachments()->whereNull('franchise_ownership_id')->exists()) {
                    $ownershipId = $transaction->attachmentOwnershipId(FranchiseOwnership::query()->onTimeline());
                    if ($ownershipId === null) {
                        throw ValidationException::withMessages(['status' => 'Assign exactly one franchise owner for the filing date before approving its attachments.']);
                    }

                    $transaction->attachments()->whereNull('franchise_ownership_id')
                        ->update(['franchise_ownership_id' => $ownershipId]);
                }
                if (! $transaction->requirements_only && TransactionType::workflowFor($transaction->transaction_type) !== 'general') {
                    $this->applyCertificateDates($franchise, $transaction);
                }
                if ($transfer = $transaction->amendment?->transfer) {
                    $ownership = app(OwnerService::class)->transfer($franchise, $transfer);
                    $transaction->attachments()->update(['franchise_ownership_id' => $ownership->id]);
                }
                if ($transaction->substitution) {
                    app(VehicleService::class)->substitute($franchise, $transaction->substitution);
                }
                $approvedAt = now();
                if ($transaction->releasesSticker()) {
                    $this->releaseSticker($franchise, $approvedAt, $actor);
                }
                $transaction->approved_at = $approvedAt;
                $transaction->approved_by = $actor->id;
            } else {
                $transaction->processed_by = $actor->id;
            }

            $transaction->status = $status;
            $transaction->save();
            $this->notifications->notifyFiler($transaction, $actor, match ($status) {
                'approved' => 'Transaction approved',
                'rejected' => 'Returned for correction',
                'cancelled' => 'Transaction cancelled',
                'under_review' => 'Transaction under review',
            });

            return $status === 'rejected' ? 'Transaction returned to the filer for correction.' : 'Transaction status updated.';
        });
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

    private function applyCertificateDates(Franchise $franchise, FranchiseTransaction $transaction): void
    {
        $renewal = $transaction->renewal;
        $issueDate = $transaction->certificate_issue_date
            ?? $renewal?->renewal_date
            ?? $transaction->substitution?->substitution_date
            ?? today();
        $expiration = $renewal?->new_expiration_date ?? $franchise->expiration_date;

        if ($franchise->date_issued && $issueDate->lt($franchise->date_issued)) {
            throw ValidationException::withMessages(['status' => 'The certificate issue date precedes the current certificate.']);
        }

        if ($expiration && $expiration->lt($issueDate)) {
            throw ValidationException::withMessages(['status' => 'The certificate issue date is after its expiration.']);
        }

        if ($renewal && $franchise->expiration_date && $expiration->lte($franchise->expiration_date)) {
            throw ValidationException::withMessages(['status' => 'The requested renewal must extend the current expiration date.']);
        }

        $franchise->update(['date_issued' => $issueDate, 'expiration_date' => $expiration]);
    }

    public function paginate(string $search = '', string $status = '', ?int $correctionFiler = null): LengthAwarePaginator
    {
        $waiting = app(TransactionCorrectionService::class)->waiting()->selectRaw('1');

        return FranchiseTransaction::query()->with(['franchise:id,franchise_number', 'creator:id,name', 'approver:id,name'])->withCount('attachments')
            ->addSelect(['needs_correction' => (clone $waiting)->limit(1)])
            ->when($correctionFiler !== null, fn (Builder $query) => $query->where('created_by', $correctionFiler)->whereExists($waiting))
            ->when($search !== '', fn (Builder $query) => $query->whereHas('franchise', fn (Builder $query) => $query->where('franchise_number', 'like', '%'.$search.'%')))
            ->when($status !== '', fn (Builder $query) => $query->where('status', $status))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(10)->withQueryString();
    }

    /** @param list<array{transaction_type: string, remarks?: ?string, renewal_details?: array{ttfo_number?: ?string, plate_number?: ?string, mv_file_no?: ?string, vehicle_id?: ?string}, attachments?: list<array{document_name: string, file: UploadedFile}>}> $filings */
    public function file(int $franchiseId, array $filings, User $creator): void
    {
        $storedPaths = [];
        try {
            DB::transaction(function () use ($franchiseId, $filings, $creator, &$storedPaths): void {
                $franchise = Franchise::query()->lockForUpdate()->findOrFail($franchiseId);
                $report = app(TransactionReport::class);
                $batchIds = collect($filings)->pluck('transaction_type')->sort()->values()
                    ->mapWithKeys(fn (string $type): array => [$type => $report->allocateBatch($type)]);
                $filingGroupId = Str::uuid()->toString();

                foreach ($filings as $index => $filing) {
                    $type = $filing['transaction_type'];
                    if ($type === TransactionType::Renewal->value && ! empty($filing['renewal_details'])) {
                        $this->completeRenewalDetails($franchise, $filing['renewal_details'], $creator, "filings.{$index}.renewal_details");
                    }

                    $transaction = $franchise->transactions()->create([
                        'filing_group_id' => $filingGroupId,
                        'transaction_type' => $type,
                        'transaction_batch_id' => $batchIds[$type],
                        'remarks' => $filing['remarks'] ?? null,
                        'date_filed' => today()->toDateString(),
                        'status' => 'pending',
                        'created_by' => $creator->id,
                        'requirements_only' => true,
                    ]);

                    app(AttachmentService::class)->store($transaction->attachments(), $filing['attachments'] ?? [], 'transaction-attachments/'.$transaction->id, $storedPaths);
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
            if (filled($franchise->ttfo_number)) {
                throw ValidationException::withMessages(["{$field}.ttfo_number" => 'A TTFO number is already recorded. Refresh the renewal details.']);
            }

            $franchise->update(['ttfo_number' => $ttfoNumber]);
        }

        if ($vehicleFields !== []) {
            $vehicleId = app(RecordReference::class)->validatedId('vehicles', $details['vehicle_id'] ?? null, "{$field}.vehicle_id");
            app(VehicleService::class)->fillMissingForRenewal($franchise, $vehicleId, $vehicleFields, $field);
        }
    }

    public function create(Franchise $franchise, array $data, User $creator): FranchiseTransaction
    {
        $storedPaths = [];
        try {
            return DB::transaction(function () use ($franchise, $data, $creator, &$storedPaths) {
                $typeValue = $data['transaction_type'];
                $type = TransactionType::tryFrom($typeValue);
                $franchise = Franchise::query()->lockForUpdate()->findOrFail($franchise->id);
                $batchId = app(TransactionReport::class)->allocateBatch($typeValue);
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
