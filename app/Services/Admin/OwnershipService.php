<?php

namespace App\Services\Admin;

use App\Models\Attachment;
use App\Models\Franchise;
use App\Models\FranchiseOwnership;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class OwnershipService
{
    public function __construct(private readonly OwnerService $owners) {}

    public function paginate(string $search = '', string $period = '', bool $includeTransactionAttachments = false): LengthAwarePaginator
    {
        $query = FranchiseOwnership::query()->with(['franchise:id,franchise_number', 'owner:id,first_name,middle_name,last_name,suffix', 'pendingTransfer:id,transfer_details'])
            ->withCount(['attachments' => fn (Builder $query) => $query->when(! $includeTransactionAttachments, fn (Builder $query) => $query->whereNull('franchise_transaction_id'))])
            ->where(fn (Builder $query) => $query->whereNull('pending_transfer_id')
                ->orWhereHas('pendingTransfer', fn (Builder $transfer) => $transfer->whereNotIn('status', ['approved', 'released', 'rejected', 'cancelled'])));
        foreach (preg_split('/\s+/', $search, -1, PREG_SPLIT_NO_EMPTY) as $term) {
            $pattern = '%'.$term.'%';
            $query->where(fn (Builder $query) => $query->whereHas('franchise', fn (Builder $query) => $query->where('franchise_number', 'like', $pattern))
                ->orWhereHas('owner', fn (Builder $query) => $query->where('first_name', 'like', $pattern)->orWhere('middle_name', 'like', $pattern)->orWhere('last_name', 'like', $pattern)->orWhere('suffix', 'like', $pattern))
                ->orWhereHas('pendingTransfer', fn (Builder $query) => $query
                    ->where('transfer_details->new_owner->first_name', 'like', $pattern)
                    ->orWhere('transfer_details->new_owner->middle_name', 'like', $pattern)
                    ->orWhere('transfer_details->new_owner->last_name', 'like', $pattern)));
        }
        if ($period === 'current') {
            $query->current();
        }
        if ($period === 'previous') {
            $query->whereDate('ended_at', '<=', today());
        }
        if ($period === 'upcoming') {
            $query->where(fn (Builder $query) => $query->whereDate('started_at', '>', today())->orWhereNotNull('pending_transfer_id'));
        }

        return $query->orderByRaw('COALESCE(started_at, DATE(created_at)) DESC')->orderByDesc('id')->paginate(10)->withQueryString()
            ->through(function (FranchiseOwnership $ownership): array {
                $data = $ownership->toArray();
                $data['awaiting_transfer_approval'] = $ownership->pending_transfer_id !== null;
                if ($data['awaiting_transfer_approval']) {
                    $data['owner'] = Arr::only($ownership->pendingTransfer?->transfer_details['new_owner'] ?? [], ['first_name', 'middle_name', 'last_name', 'suffix']);
                }

                return $data;
            });
    }

    public function attach(FranchiseOwnership $ownership, array $uploads): void
    {
        $paths = [];
        try {
            DB::transaction(function () use ($ownership, $uploads, &$paths) {
                $ownership = FranchiseOwnership::whereKey($ownership->id)->lockForUpdate()->firstOrFail();
                app(AttachmentService::class)->store($ownership->attachments(), $uploads, 'ownership-attachments/'.$ownership->id, $paths);
            });
        } catch (\Throwable $exception) {
            if ($paths) {
                Storage::disk('local')->delete($paths);
            }
            throw $exception;
        }
    }

    public function createPrevious(array $data): void
    {
        $paths = [];
        try {
            DB::transaction(function () use ($data, &$paths): void {
                $franchise = Franchise::query()->lockForUpdate()->findOrFail($data['franchise_id']);
                $ownerId = $data['franchise_owner_id'] ?? null;
                if ($ownerId === null) {
                    if (! ($data['confirm_distinct_owner'] ?? false) && $this->owners->hasMatchingName($data['owner'])) {
                        throw ValidationException::withMessages([
                            'confirm_distinct_owner' => 'An owner with this name already exists. Select the existing owner or confirm this is a different person.',
                        ]);
                    }

                    $ownerId = $this->owners->create($data['owner'])->id;
                }

                $overlappingPeriods = $franchise->ownerships()->whereDate('started_at', '<', $data['ended_at'])
                    ->where(fn (Builder $period) => $period->whereNull('ended_at')->orWhereDate('ended_at', '>', $data['started_at']));

                if ((clone $overlappingPeriods)->where('franchise_owner_id', $ownerId)->exists()) {
                    throw ValidationException::withMessages([
                        'franchise_owner_id' => 'This owner is already linked to this franchise during the selected dates.',
                    ]);
                }

                $ownership = $franchise->ownerships()->create([
                    'franchise_owner_id' => $ownerId,
                    'started_at' => $data['started_at'],
                    'ended_at' => $data['ended_at'],
                    'reference_only' => $overlappingPeriods->onTimeline()->exists(),
                ]);

                app(AttachmentService::class)->store($ownership->attachments(), $data['attachments'] ?? [], 'ownership-attachments/'.$ownership->id, $paths);
            });
        } catch (\Throwable $exception) {
            if ($paths) {
                Storage::disk('local')->delete($paths);
            }
            throw $exception;
        }
    }

    public function deleteAttachment(FranchiseOwnership $ownership, int $attachmentId, bool $canDeleteTransactionAttachments): void
    {
        DB::transaction(function () use ($ownership, $attachmentId, $canDeleteTransactionAttachments) {
            Franchise::query()->lockForUpdate()->findOrFail($ownership->franchise_id);
            $attachment = $ownership->attachments()->lockForUpdate()->findOrFail($attachmentId);
            abort_if($attachment->franchise_transaction_id !== null && ! $canDeleteTransactionAttachments, 403);

            if (! $attachment->delete()) {
                throw new \RuntimeException('Unable to delete attachment.');
            }

            if (Attachment::query()->where('disk', $attachment->disk)->where('path', $attachment->path)->doesntExist()
                && ! Storage::disk($attachment->disk)->delete($attachment->path)) {
                throw new \RuntimeException('Unable to delete attachment file.');
            }
        });
    }
}
