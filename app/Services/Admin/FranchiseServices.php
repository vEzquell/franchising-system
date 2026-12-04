<?php

namespace App\Services\Admin;

use App\Models\Attachment;
use App\Models\Franchise;
use App\Models\FranchiseOwnership;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FranchiseServices
{
    public function paginate(string $search = '', string $status = ''): LengthAwarePaginator
    {
        return Franchise::query()
            ->when($search !== '', function (Builder $query) use ($search) {
                $query->where(function (Builder $query) use ($search) {
                    $query->where('franchise_number', 'like', '%'.$search.'%')
                        ->orWhereHas('ownerships', function (Builder $ownership) use ($search) {
                            $ownership->current()->whereHas('owner', function (Builder $owner) use ($search) {
                                $owner->where('first_name', 'like', '%'.$search.'%')
                                    ->orWhere('last_name', 'like', '%'.$search.'%')
                                    ->orWhere('middle_name', 'like', '%'.$search.'%')
                                    ->orWhere('suffix', 'like', '%'.$search.'%');
                            });
                        });
                });
            })
            ->when($status !== '', fn (Builder $query) => $query->whereEffectiveStatus($status))
            ->with('liner:id,name,route')
            ->with(['ownerships' => fn (HasMany $query) => $query->current()
                ->with('owner:id,first_name,middle_name,last_name,suffix')->orderByDesc('started_at')->orderByDesc('id')])
            ->withCount('transactions')
            ->orderBy('franchise_number')
            ->orderBy('id')
            ->paginate(10)
            ->withQueryString()
            ->through(fn (Franchise $franchise) => $franchise->append('recorded_status'));
    }

    public function currentOwnerships(Franchise $franchise, bool $showContacts, bool $showDocuments, bool $showTransactionDocuments): Collection
    {
        $ownerColumns = 'owner:id,first_name,middle_name,last_name,suffix';
        if ($showContacts) {
            $ownerColumns .= ',address,contact_number';
        }

        return $franchise->ownerships()->current()->onTimeline()
            ->with($ownerColumns)
            ->when($showDocuments, fn (Builder $query) => $query->with([
                'attachments' => fn (HasMany $attachments) => $attachments
                    ->select(['id', 'franchise_ownership_id', 'document_type', 'document_name', 'original_name', 'mime_type', 'created_at'])
                    ->when(! $showTransactionDocuments, fn (Builder $query) => $query->whereNull('franchise_transaction_id'))
                    ->latest()->orderByDesc('id'),
            ]))
            ->orderByDesc('started_at')->orderByDesc('id')
            ->get(['id', 'franchise_owner_id', 'started_at', 'ended_at']);
    }

    /** @param Collection<int, FranchiseOwnership> $ownerships */
    public function defaultAttachment(Collection $ownerships): ?Attachment
    {
        $attachments = $ownerships->flatMap(fn (FranchiseOwnership $ownership) => $ownership->attachments)
            ->filter(fn (Attachment $attachment) => in_array($attachment->mime_type, ['application/pdf', 'image/jpeg', 'image/png'], true))
            ->sortBy([['created_at', 'desc'], ['id', 'desc']]);

        $label = '/\bfranchise[\s_-]+certificate\b/i';
        $certificate = $attachments->first(fn (Attachment $attachment) => preg_match($label, $attachment->document_name ?? '') === 1
            || preg_match($label, $attachment->document_type ?? '') === 1);

        return $certificate ?? $attachments->first();
    }

    public function ownerCount(Franchise $franchise): int
    {
        return $franchise->ownerships()->where('started_at', '<', today()->addDay()->toDateString())
            ->distinct()->count('franchise_owner_id');
    }

    public function previousOwnerships(Franchise $franchise): Paginator
    {
        return $franchise->ownerships()
            ->where('ended_at', '<', today()->addDay()->toDateString())
            ->with('owner:id,first_name,middle_name,last_name,suffix')
            ->orderByDesc('ended_at')->orderByDesc('id')
            ->simplePaginate(10, ['id', 'franchise_owner_id', 'started_at', 'ended_at', 'reference_only']);
    }

    public function transactions(Franchise $franchise): LengthAwarePaginator
    {
        return $franchise->transactions()
            ->with('type:code,name')
            ->select(['id', 'franchise_id', 'transaction_type', 'status', 'created_at', 'approved_at'])
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(10)->withQueryString();
    }

    public function create(array $data): Franchise
    {
        return Franchise::create($data);
    }

    public function update(Franchise $franchise, array $data): Franchise
    {
        $franchise->update($data);

        return $franchise;
    }
}
