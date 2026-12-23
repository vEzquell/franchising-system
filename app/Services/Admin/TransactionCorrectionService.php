<?php

namespace App\Services\Admin;

use App\Models\Attachment;
use App\Models\FranchiseOwnership;
use App\Models\FranchiseTransaction;
use App\Models\Liner;
use App\Models\User;
use App\Services\RecordReference;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class TransactionCorrectionService
{
    public function __construct(
        private readonly AttachmentService $attachments,
        private readonly TransactionNotificationService $notifications,
    ) {}

    public function waiting(): Builder
    {
        return DB::table('transaction_corrections')->whereNull('resubmitted_at')
            ->whereColumn('franchise_transaction_id', 'franchise_transactions.id');
    }

    /** @param list<int> $attachmentIds */
    public function record(FranchiseTransaction $transaction, User $reviewer, string $reason, array $attachmentIds): void
    {
        $scans = $transaction->attachments()->whereKey($attachmentIds)
            ->where('document_type', '!=', Attachment::GENERATED_PA)->count();
        if ($scans !== count($attachmentIds)) {
            throw ValidationException::withMessages(['flagged_attachments' => 'Select scanned attachments from this transaction.']);
        }

        DB::table('transaction_corrections')->insert([
            'franchise_transaction_id' => $transaction->id,
            'reviewed_by' => $reviewer->id,
            'reviewer_name' => $reviewer->name,
            'reason' => $reason,
            'attachment_ids' => json_encode($attachmentIds, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    /** @return array{id: string, reviewer: string, reason: string, flagged_attachments: list<string>, created_at: string, open: bool}|null */
    public function latest(FranchiseTransaction $transaction, RecordReference $references): ?array
    {
        $correction = DB::table('transaction_corrections')
            ->where('franchise_transaction_id', $transaction->id)->orderByDesc('id')->first();
        if ($correction === null) {
            return null;
        }

        return [
            'id' => $references->encrypt('transaction_corrections', $correction->id),
            'reviewer' => $correction->reviewer_name,
            'reason' => $correction->reason,
            'flagged_attachments' => array_map(
                fn (int $id): string => $references->encrypt('attachments', $id),
                json_decode($correction->attachment_ids, associative: true, flags: JSON_THROW_ON_ERROR),
            ),
            'created_at' => Carbon::parse($correction->created_at)->toISOString(),
            'open' => $correction->resubmitted_at === null,
        ];
    }

    /**
     * @param  array<int, UploadedFile>  $replacements
     * @param  array{transfer?: array<string, string|null>, substitution?: array<string, string|null>, vehicle?: array<string, string|null>, renewal?: array{renewal_date?: string, new_expiration_date?: string}, certificate_issue_date?: string}  $details
     * @param  list<array{document_name: string, file: UploadedFile}>  $additions
     */
    public function resubmit(FranchiseTransaction $transaction, User $filer, int $correctionId, array $replacements, ?string $remarks, array $details = [], array $additions = []): void
    {
        $storedPaths = [];
        try {
            $oldFiles = DB::transaction(function () use ($transaction, $filer, $correctionId, $replacements, $remarks, $details, $additions, &$storedPaths): array {
                $transaction = FranchiseTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
                abort_unless($transaction->created_by === $filer->id, 403);
                $correction = DB::table('transaction_corrections')->where('franchise_transaction_id', $transaction->id)
                    ->whereNull('resubmitted_at')->orderByDesc('id')->first();

                if ($transaction->status !== 'rejected' || (int) ($correction->id ?? 0) !== $correctionId) {
                    throw ValidationException::withMessages(['correction_id' => 'This correction is no longer open. Refresh the transaction.']);
                }

                $flaggedIds = json_decode($correction->attachment_ids, associative: true, flags: JSON_THROW_ON_ERROR);
                $replacementIds = array_keys($replacements);
                sort($flaggedIds);
                sort($replacementIds);

                if ($flaggedIds !== $replacementIds) {
                    throw ValidationException::withMessages(['attachments' => 'Replace each flagged attachment before resubmitting.']);
                }

                $attachments = $transaction->attachments()->whereKey($flaggedIds)->lockForUpdate()->get();
                if ($attachments->count() !== count($flaggedIds)) {
                    throw ValidationException::withMessages(['attachments' => 'A flagged attachment is no longer available.']);
                }

                $this->correctDetails($transaction, $details);
                $oldFiles = [];
                $directory = 'transaction-attachments/'.$transaction->id;
                foreach ($attachments as $attachment) {
                    $oldFiles[] = $attachment->only(['disk', 'path']);
                    $this->attachments->replace($attachment, $replacements[$attachment->id], $directory, $storedPaths);
                }
                if ($additions !== []) {
                    $ownershipId = $transaction->requirements_only ? null : $transaction->attachmentOwnershipId(FranchiseOwnership::query()->onTimeline());
                    $this->attachments->store($transaction->attachments(), $additions, $directory, $storedPaths, $ownershipId);
                }

                $transaction->forceFill([
                    'status' => 'pending',
                    'remarks' => $remarks,
                    'processed_by' => null,
                    'first_approved_by' => null,
                    'first_approved_at' => null,
                    'second_approved_by' => null,
                    'second_approved_at' => null,
                ])->save();
                DB::table('transaction_corrections')->where('id', $correctionId)->update(['resubmitted_at' => now()]);

                $this->notifications->notifyReviewers($transaction, $filer, 'Transaction resubmitted');

                return $oldFiles;
            });
        } catch (Throwable $exception) {
            if ($storedPaths !== []) {
                Storage::disk('local')->delete($storedPaths);
            }
            throw $exception;
        }

        foreach ($oldFiles as $file) {
            if (Attachment::query()->where('disk', $file['disk'])->where('path', $file['path'])->doesntExist()) {
                Storage::disk($file['disk'])->delete($file['path']);
            }
        }
    }

    /** @param array{transfer?: array<string, string|null>, substitution?: array<string, string|null>, vehicle?: array<string, string|null>, renewal?: array{renewal_date?: string, new_expiration_date?: string}, certificate_issue_date?: string} $details */
    private function correctDetails(FranchiseTransaction $transaction, array $details): void
    {
        if (isset($details['transfer'])) {
            $transfer = $transaction->transfer_details
                ?? throw ValidationException::withMessages(['details.transfer' => 'This filing has no proposed transfer details to correct.']);
            $changes = $details['transfer'];
            $transfer['new_owner'] = array_replace($transfer['new_owner'], Arr::except($changes, ['liner_id', 'conveyance']));
            if (array_key_exists('conveyance', $changes)) {
                $transfer['conveyance'] = $changes['conveyance'];
            }
            if (array_key_exists('liner_id', $changes)) {
                $linerId = app(RecordReference::class)->validatedId('liners', $changes['liner_id'], 'details.transfer.liner_id');
                $liner = $linerId === null ? $transaction->franchise?->liner : Liner::find($linerId);
                if ($linerId !== null && $liner === null) {
                    throw ValidationException::withMessages(['details.transfer.liner_id' => 'Select an available liner and route.']);
                }
                $transfer['liner_id'] = $linerId;
                $transfer['liner'] = $liner?->only(['name', 'route']);
            }
            $transaction->transfer_details = $transfer;
        }

        if (isset($details['substitution'])) {
            $substitution = $transaction->substitution_details
                ?? throw ValidationException::withMessages(['details.substitution' => 'This filing has no requested replacement details to correct.']);
            $substitution['new_vehicle'] = array_replace($substitution['new_vehicle'], $details['substitution']);
            $transaction->substitution_details = $substitution;
        }

        if (isset($details['vehicle'])) {
            $vehicle = $transaction->substitution === null ? $transaction->vehicleDetails : null;
            if ($vehicle === null) {
                throw ValidationException::withMessages(['details.vehicle' => 'This filing has no editable requested vehicle details.']);
            }
            $vehicle->update(['vehicle_details' => array_replace($vehicle->vehicle_details ?? [], $details['vehicle'])]);
        }

        if (isset($details['renewal'])) {
            $renewal = $transaction->renewal
                ?? throw ValidationException::withMessages(['details.renewal' => 'This filing has no requested renewal dates to correct.']);
            if (isset($details['renewal']['new_expiration_date']) && $renewal->previous_expiration_date !== null
                && $details['renewal']['new_expiration_date'] <= $renewal->previous_expiration_date->toDateString()) {
                throw ValidationException::withMessages(['details.renewal.new_expiration_date' => 'The new expiration date must follow the previous expiration date.']);
            }
            $renewal->update($details['renewal']);
        }

        if (isset($details['certificate_issue_date'])) {
            if ($transaction->certificate_issue_date === null) {
                throw ValidationException::withMessages(['details.certificate_issue_date' => 'This filing has no requested issue date to correct.']);
            }
            $transaction->certificate_issue_date = $details['certificate_issue_date'];
        }
    }
}
