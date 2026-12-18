<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class FranchiseAmendment extends Model
{
    public const array OWNER_FIELDS = [
        'first_name' => 50,
        'middle_name' => 50,
        'last_name' => 50,
        'suffix' => 20,
        'address' => 255,
        'contact_number' => 20,
    ];

    public const array VEHICLE_FIELDS = [
        'make_type' => 50,
        'plate_number' => 20,
        'motor_number' => 100,
        'chassis_number' => 100,
        'mv_file_no' => 50,
    ];

    protected $fillable = [
        'franchise_transaction_id',
        'franchise_owner_id',
        'vehicle_id',
        'amendment_type',
        'reason',
        'remarks',
    ];

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(FranchiseTransaction::class, 'franchise_transaction_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(FranchiseOwner::class, 'franchise_owner_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function changes(): HasMany
    {
        return $this->hasMany(FranchiseAmendmentChange::class, 'franchise_amendment_id');
    }

    public function transfer(): HasOne
    {
        return $this->hasOne(FranchiseTransfer::class, 'franchise_amendment_id');
    }
}
