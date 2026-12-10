<?php

namespace App\Services\Admin;

use App\Models\Attachment;
use App\Models\FranchiseTransaction;
use App\Models\User;
use App\Services\RecordReference;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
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
        if ($transaction->attachments()->whereKey($attachmentIds)->count() !== count($attachmentIds)) {
            throw ValidationException::withMessages(['flagged_attachments' => 'Select attachments from this transaction.']);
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

    /** @param array<int, UploadedFile> $replacements */
    public function resubmit(FranchiseTransaction $transaction, User $filer, int $correctionId, array $replacements, ?string $remarks): void
    {
        $storedPaths = [];
        try {
            $oldFiles = DB::transaction(function () use ($transaction, $filer, $correctionId, $replacements, $remarks, &$storedPaths): array {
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

                $oldFiles = [];
                foreach ($attachments as $attachment) {
                    $oldFiles[] = $attachment->only(['disk', 'path']);
                    $this->attachments->replace($attachment, $replacements[$attachment->id], 'transaction-attachments/'.$transaction->id, $storedPaths);
                }

                $transaction->forceFill([
                    'status' => 'pending',
                    'remarks' => $remarks,
                    'processed_by' => null,
                    'first_approved_by' => null,
                    'first_approved_at' => null,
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
}
