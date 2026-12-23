<?php

namespace App\Services\Admin;

use App\Enums\TransactionType;
use App\Models\FranchiseOwnership;
use App\Models\FranchiseTransaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TransactionReport
{
    public const HEADINGS = ['No.', 'Name', 'SC No.', 'TTFO No.', 'Plate No.', 'MV File No.', 'Remarks'];

    public const BATCH_SIZE = 100;

    private const array FILING_TYPE_LABELS = [
        'transfer' => 'Transfer',
        'renewal_transfer' => 'Renewal & Transfer',
        'renewal_amendment' => 'Renewal & Amendment',
        'renewal_substitution' => 'Renewal & Substitution',
        'transfer_amendment' => 'Transfer & Amendment',
        'transfer_substitution' => 'Transfer & Substitution',
        'substitution_amendment' => 'Substitution & Amendment',
        'renewal_subst_transfer' => 'Renewal, Substitution & Transfer',
        'renewal_subst_amendment' => 'Renewal, Substitution & Amendment',
    ];

    /** The caller keeps the first batch locked until its filings have been saved. */
    public function allocateBatch(string $type): int
    {
        // The first batch serializes allocation and submission for this transaction type.
        DB::table('transaction_batches')->upsert([[
            'transaction_type' => $type,
            'number' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]], ['transaction_type', 'number'], ['number']);

        $latest = DB::table('transaction_batches')->where('transaction_type', $type)
            ->orderByDesc('number')->lockForUpdate()->first();

        if ($latest->submitted_at === null && $latest->endorsed_at === null && $this->lockedFilingCount($latest->id) < self::BATCH_SIZE) {
            return $latest->id;
        }

        return DB::table('transaction_batches')->insertGetId([
            'transaction_type' => $type,
            'number' => $latest->number + 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @param list<int> $transactionIds */
    public function rollForward(string $type, int $number, array $transactionIds): void
    {
        if ($transactionIds === []) {
            return;
        }

        $series = DB::table('transaction_batches')->where('transaction_type', $type);
        $nextBatches = (clone $series)->where('number', '>', $number)
            ->whereNull('submitted_at')->whereNull('endorsed_at')
            ->orderBy('number')->lockForUpdate()->get();

        foreach ($nextBatches as $nextBatch) {
            $space = max(0, self::BATCH_SIZE - $this->lockedFilingCount($nextBatch->id));
            if ($space > 0) {
                FranchiseTransaction::query()->whereKey(array_splice($transactionIds, 0, $space))
                    ->update(['transaction_batch_id' => $nextBatch->id]);
            }
            if ($transactionIds === []) {
                return;
            }
        }

        $batchId = $this->allocateBatch($type);
        FranchiseTransaction::query()->whereKey($transactionIds)->update(['transaction_batch_id' => $batchId]);
    }

    public static function readyForEndorsement(FranchiseTransaction $transaction): bool
    {
        return $transaction->status === 'ready_to_endorse'
            && $transaction->first_approved_at !== null
            && $transaction->second_approved_at !== null;
    }

    private function lockedFilingCount(int $batchId): int
    {
        return FranchiseTransaction::query()->where('transaction_batch_id', $batchId)->lockForUpdate()->pluck('id')->count();
    }

    /** @return list<int> */
    public function batchNumbers(string $type): array
    {
        return DB::table('transaction_batches')
            ->where('transaction_type', '!=', TransactionType::Sticker->value)
            ->when($type !== '', fn ($query) => $query->where('transaction_type', $type))
            ->distinct()->orderBy('number')->pluck('number')
            ->map(fn ($number): int => (int) $number)->all();
    }

    /** @return list<array{value: string, label: string, workflow: string}> */
    public function types(): array
    {
        $options = array_column(TransactionType::options(), null, 'value');
        foreach (self::FILING_TYPE_LABELS as $value => $label) {
            $options[$value] = ['value' => $value, 'label' => $label, 'workflow' => 'general'];
        }
        $historical = DB::table('transaction_batches')->groupBy('transaction_type')
            ->selectRaw('transaction_type, MAX(transaction_type_name) as label')->get();
        foreach ($historical as $type) {
            $options[$type->transaction_type] ??= [
                'value' => $type->transaction_type,
                'label' => $type->label ?? Str::headline($type->transaction_type),
                'workflow' => 'general',
            ];
        }

        unset($options[TransactionType::Sticker->value]);
        usort($options, fn (array $first, array $second): int => strcmp($first['label'], $second['label']));

        return $options;
    }

    public function submit(string $type, int $number, int $expectedCount, User $actor): void
    {
        DB::transaction(function () use ($type, $number, $expectedCount, $actor): void {
            $series = DB::table('transaction_batches')->where('transaction_type', $type);
            (clone $series)->where('number', 1)->lockForUpdate()->first();
            $batch = $series->where('number', $number)->lockForUpdate()->first();
            abort_if($batch === null, 404, 'This transaction batch does not exist.');

            if ($batch->submitted_at !== null) {
                return;
            }

            $count = $this->lockedFilingCount($batch->id);
            if ($count === 0 || $count !== $expectedCount) {
                throw ValidationException::withMessages(['transaction_count' => 'The batch has changed. Review it before submitting.']);
            }

            DB::table('transaction_batches')->where('id', $batch->id)->update([
                'submitted_at' => now(),
                'submitted_by' => $actor->id,
                'updated_at' => now(),
            ]);
        }, attempts: 3);
    }

    /**
     * @return array{current_page: int, last_page: int, total: int, transaction_count: int, type_label: string, batch_status: ?string, endorsed_at: ?string, can_endorse: bool, ready_count: int, submitted_at: ?string, submitted_by: ?string, transactions: Collection<int, FranchiseTransaction>}
     */
    public function batch(string $type, int $number, string $status): array
    {
        $batches = DB::table('transaction_batches')->where('transaction_type', $type);
        $batch = (clone $batches)->where('number', $number)->first();
        abort_if($batch === null && $number > 1, 404, 'This transaction batch does not exist.');

        $transactions = $batch === null ? new Collection : $this->query()->where('transaction_batch_id', $batch->id)->get();
        $submitted = $batch?->submitted_at !== null;
        $endorsed = $batch?->endorsed_at !== null;
        if ($endorsed) {
            $transactions = $transactions->whereIn('status', FranchiseTransaction::ENDORSED_STATUSES)->values();
        }

        return [
            'current_page' => $number,
            'last_page' => max(1, (int) $batches->max('number')),
            'total' => FranchiseTransaction::query()->where('transaction_type', $type)->whereNotNull('transaction_batch_id')->count(),
            'transaction_count' => $transactions->count(),
            'type_label' => $batch?->transaction_type_name ?? TransactionType::tryFrom($type)?->label() ?? Str::headline($type),
            'batch_status' => match (true) {
                $batch === null => null,
                $submitted => 'submitted',
                $endorsed => 'endorsed',
                default => 'open',
            },
            'endorsed_at' => $endorsed ? Carbon::parse($batch->endorsed_at)->toISOString() : null,
            'can_endorse' => ! $endorsed && self::canEndorse($transactions),
            'ready_count' => $endorsed ? 0 : $transactions->filter(self::readyForEndorsement(...))->count(),
            'submitted_at' => $submitted ? Carbon::parse($batch->submitted_at)->toISOString() : null,
            'submitted_by' => $batch?->submitted_by === null ? null : DB::table('users')->where('id', $batch->submitted_by)->value('name'),
            'transactions' => $status === '' ? $transactions : $transactions->where('status', $status)->values(),
        ];
    }

    /** @param Collection<int, FranchiseTransaction> $transactions */
    public static function canEndorse(Collection $transactions): bool
    {
        return $transactions->contains(self::readyForEndorsement(...));
    }

    /** @return Builder<FranchiseTransaction> */
    private function query(): Builder
    {
        $owner = FranchiseOwnership::query()->onTimeline()
            ->select('franchise_owner_id')
            ->whereColumn('franchise_id', 'franchise_transactions.franchise_id')
            ->whereColumn('started_at', '<=', 'franchise_transactions.date_filed')
            ->where(fn (Builder $period) => $period->whereNull('ended_at')->orWhereColumn('ended_at', '>', 'franchise_transactions.date_filed'))
            ->orderByDesc('started_at')->orderByDesc('id')->limit(1);

        return FranchiseTransaction::query()
            ->select(['franchise_transactions.id', 'franchise_id', 'status', 'remarks', 'substitution_details', 'first_approved_at', 'second_approved_at'])
            ->addSelect(['filing_owner_id' => $owner])->withFilingVehicleId()
            ->with([
                'franchise:id,franchise_number,ttfo_number',
                'filingOwner:id,first_name,middle_name,last_name,suffix',
                'filingVehicle:id,plate_number,mv_file_no',
                'renewal:franchise_transaction_id,franchise_owner_id',
                'renewal.owner:id,first_name,middle_name,last_name,suffix',
                'vehicleDetails:franchise_transaction_id,franchise_owner_id,vehicle_id,vehicle_details',
                'vehicleDetails.owner:id,first_name,middle_name,last_name,suffix',
                'vehicleDetails.vehicle:id,plate_number,mv_file_no',
            ])
            ->orderBy('franchise_transactions.id');
    }

    /** @return iterable<list<int|string>> */
    public function workbookRows(string $type, string $status): iterable
    {
        $transactions = $this->query()
            ->join('transaction_batches', 'transaction_batches.id', '=', 'franchise_transactions.transaction_batch_id')
            ->where('transaction_batches.transaction_type', $type)
            ->when($status !== '', fn (Builder $query) => $query->where('franchise_transactions.status', $status))
            ->lazyById(250, 'franchise_transactions.id', 'id');

        return $this->exportRows($transactions);
    }

    /** @return array{name: string, sc_number: string, ttfo_number: string, plate_number: string, mv_file_number: string, remarks: string} */
    public function row(FranchiseTransaction $transaction): array
    {
        $owner = $transaction->renewal?->owner ?? $transaction->vehicleDetails?->owner ?? $transaction->filingOwner;
        $vehicle = $transaction->vehicleDetails?->vehicle ?? $transaction->filingVehicle;
        $plate = $transaction->vehicleDetails?->vehicle_details['plate_number']
            ?? $transaction->vehicleDetails?->vehicle?->plate_number
            ?? $transaction->filingVehicle?->plate_number;

        return [
            'name' => implode(' ', array_filter([
                $owner?->first_name,
                $this->punctuateNamePart($owner?->middle_name),
                $owner?->last_name,
                $this->punctuateNamePart($owner?->suffix),
            ])),
            'sc_number' => $transaction->franchise?->franchise_number ?? '',
            'ttfo_number' => $transaction->franchise?->ttfo_number ?? '',
            'plate_number' => $plate ?? '',
            'mv_file_number' => $transaction->substitution_details['new_vehicle']['mv_file_no'] ?? $vehicle?->mv_file_no ?? '',
            'remarks' => $transaction->remarks ?? '',
        ];
    }

    private function punctuateNamePart(?string $value): ?string
    {
        $value = rtrim(trim($value ?? ''), ". \t\n\r\0\x0B");

        return $value === '' ? null : $value.'.';
    }

    /**
     * @param  iterable<FranchiseTransaction>  $transactions
     * @return iterable<list<int|string>>
     */
    public function exportRows(iterable $transactions): iterable
    {
        $number = 1;
        foreach ($transactions as $transaction) {
            yield [$number++, ...array_values($this->row($transaction))];
        }
    }
}
