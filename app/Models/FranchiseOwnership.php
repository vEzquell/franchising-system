<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FranchiseOwnership extends Model
{
    protected $fillable = [
        'franchise_id',
        'franchise_owner_id',
        'started_at',
        'ended_at',
        'reference_only',
        'pending_transfer_id',
    ];

    protected $hidden = ['pending_transfer_id', 'pendingTransfer'];

    protected function casts(): array
    {
        return [
            'started_at' => 'date',
            'ended_at' => 'date',
            'reference_only' => 'boolean',
        ];
    }

    #[Scope]
    protected function onTimeline(Builder $query): Builder
    {
        return $query->where('reference_only', false)->whereNotNull('started_at');
    }

    #[Scope]
    protected function current(Builder $query): Builder
    {
        $date = today();

        return $query->whereDate('started_at', '<=', $date)
            ->where(fn (Builder $period) => $period->whereNull('ended_at')->orWhereDate('ended_at', '>', $date));
    }

    public function franchise(): BelongsTo
    {
        return $this->belongsTo(Franchise::class, 'franchise_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(FranchiseOwner::class, 'franchise_owner_id');
    }

    public function pendingTransfer(): BelongsTo
    {
        return $this->belongsTo(FranchiseTransaction::class, 'pending_transfer_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }
}
