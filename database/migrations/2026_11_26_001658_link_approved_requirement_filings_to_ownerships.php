<?php

use App\Models\FranchiseTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        FranchiseTransaction::query()
            ->where('requirements_only', true)
            ->where('status', 'approved')
            ->with(['vehicleDetails', 'renewal', 'amendment.transfer'])
            ->whereHas('attachments', fn (Builder $query) => $query->whereNull('franchise_ownership_id'))
            ->chunkById(200, function (Collection $transactions): void {
                foreach ($transactions as $transaction) {
                    $ownershipId = $transaction->attachmentOwnershipId();
                    if ($ownershipId !== null) {
                        $transaction->attachments()->whereNull('franchise_ownership_id')
                            ->update(['franchise_ownership_id' => $ownershipId]);
                    }
                }
            });
    }

    /** Keep ownership links because they are also created by normal approvals. */
    public function down(): void {}
};
