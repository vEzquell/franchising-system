<?php

namespace App\Models;

use App\Enums\TransactionType;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class FranchiseTransaction extends Model
{
    public const array STICKER_RELEASE_STATUSES = ['first_approved', 'ready_to_endorse', 'endorsed', 'for_payment', 'ready_to_release'];

    public const array COMPLETED_STATUSES = ['approved', 'released'];

    public const array ENDORSED_STATUSES = ['endorsed', 'for_payment', 'ready_to_release', ...self::COMPLETED_STATUSES];

    protected $fillable = [
        'franchise_id',
        'filing_group_id',
        'transaction_type',
        'transaction_batch_id',
        'status',
        'date_filed',
        'certificate_issue_date',
        'approved_at',
        'created_by',
        'processed_by',
        'approved_by',
        'remarks',
        'requirements_only',
        'substitution_details',
        'transfer_details',
    ];

    protected $hidden = ['filing_group_id', 'transaction_batch_id', 'filing_vehicle_id', 'substitution_details', 'transfer_details', 'certificate_details'];

    protected function casts(): array
    {
        return [
            'date_filed' => 'date',
            'certificate_issue_date' => 'date:Y-m-d',
            'approved_at' => 'datetime',
            'first_approved_at' => 'datetime',
            'first_approved_by' => 'integer',
            'second_approved_at' => 'datetime',
            'endorsed_at' => 'datetime',
            'approval_details' => 'array',
            'certificate_details' => 'array',
            'created_by' => 'integer',
            'requirements_only' => 'boolean',
            'substitution_details' => 'array',
            'transfer_details' => 'array',
            'needs_correction' => 'boolean',
        ];
    }

    /** @return list<string> */
    public function nextStatuses(?User $reviewer = null): array
    {
        $statuses = match ($this->status) {
            'pending' => ['under_review', 'approved', 'rejected', 'cancelled'],
            'under_review' => ['approved', 'rejected', 'cancelled'],
            'first_approved' => $this->releasesSticker() ? ['rejected', 'cancelled'] : ['approved', 'rejected', 'cancelled'],
            default => [],
        };

        return $reviewer !== null && $this->reviewRestriction($reviewer) !== null
            ? array_values(array_diff($statuses, ['approved', 'rejected']))
            : $statuses;
    }

    public function reviewRestriction(User $reviewer): ?string
    {
        return match ($reviewer->id) {
            $this->created_by => 'The filer cannot approve or reject their own transaction.',
            $this->first_approved_by => 'A different staff account must complete this review.',
            default => null,
        };
    }

    /** @param Builder<FranchiseOwnership>|null $ownerships Older attachment backfills use the schema that predates reference-only ownerships. */
    public function attachmentOwnershipId(?Builder $ownerships = null): ?int
    {
        $ownerships ??= FranchiseOwnership::query();

        $typeCode = $this->transaction_type;

        $transfer = $typeCode === 'amendment' || $this->transfer_details !== null ? $this->amendment?->transfer : null;
        if ($transfer !== null || $this->transfer_details !== null) {
            if (! in_array($this->status, self::COMPLETED_STATUSES, true) || $transfer?->transfer_date === null) {
                return null;
            }

            $ownershipIds = $ownerships
                ->where('franchise_id', $this->franchise_id)
                ->where('franchise_owner_id', $transfer->new_owner_id)
                ->whereDate('started_at', $transfer->transfer_date)
                ->limit(2)->pluck('id');

            return $ownershipIds->count() === 1 ? (int) $ownershipIds->sole() : null;
        }

        $filingDate = $this->date_filed->toDateString();
        $ownerId = match ($typeCode) {
            'application' => $this->vehicleDetails?->franchise_owner_id,
            'renewal' => $this->renewal?->franchise_owner_id,
            default => null,
        };

        $ownershipIds = $ownerships
            ->where('franchise_id', $this->franchise_id)
            ->when($ownerId !== null, fn ($query) => $query->where('franchise_owner_id', $ownerId))
            ->whereDate('started_at', '<=', $filingDate)
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhereDate('ended_at', '>', $filingDate))
            ->limit(2)->pluck('id');

        return $ownershipIds->count() === 1 ? (int) $ownershipIds->sole() : null;
    }

    public function franchise(): BelongsTo
    {
        return $this->belongsTo(Franchise::class, 'franchise_id');
    }

    protected function transactionTypeName(): Attribute
    {
        return Attribute::get(fn (?string $label): string => $label
            ?? TransactionType::tryFrom($this->transaction_type)?->label()
            ?? Str::headline($this->transaction_type));
    }

    public function releasesSticker(): bool
    {
        return $this->transaction_type === TransactionType::Sticker->value
            || strcasecmp($this->transaction_type_name, TransactionType::Sticker->label()) === 0;
    }

    public function workflowStatus(): string
    {
        return $this->releasesSticker() && in_array($this->status, self::STICKER_RELEASE_STATUSES, true)
            ? 'ready_to_release'
            : $this->status;
    }

    public function canIssueCertificate(): bool
    {
        return ! $this->releasesSticker() && $this->franchise_id !== null
            && in_array($this->status, ['for_payment', 'ready_to_release', ...self::COMPLETED_STATUSES], true);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function processor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function firstApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'first_approved_by');
    }

    public function secondApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'second_approved_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function endorser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'endorsed_by');
    }

    public function renewal(): HasOne
    {
        return $this->hasOne(FranchiseRenewal::class, 'franchise_transaction_id');
    }

    public function amendment(): HasOne
    {
        return $this->hasOne(FranchiseAmendment::class, 'franchise_transaction_id');
    }

    public function substitution(): HasOne
    {
        return $this->hasOne(FranchiseSubstitution::class, 'franchise_transaction_id');
    }

    public function vehicleDetails(): HasOne
    {
        return $this->hasOne(FranchiseTransactionVehicle::class);
    }

    public function filingOwner(): BelongsTo
    {
        return $this->belongsTo(FranchiseOwner::class, 'filing_owner_id');
    }

    #[Scope]
    protected function withFilingVehicleId(Builder $query): Builder
    {
        return $query->addSelect([
            'filing_vehicle_id' => FranchiseVehicleAssignment::query()
                ->select('vehicle_id')
                ->whereColumn('franchise_id', 'franchise_transactions.franchise_id')
                ->whereColumn('started_at', '<=', 'franchise_transactions.date_filed')
                ->where(fn (Builder $period) => $period->whereNull('ended_at')->orWhereColumn('ended_at', '>', 'franchise_transactions.date_filed'))
                ->orderByDesc('started_at')->orderByDesc('id')->limit(1),
        ]);
    }

    public function filingVehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'filing_vehicle_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }
}
