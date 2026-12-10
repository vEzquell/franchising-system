<?php

use App\Models\FranchiseTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            FranchiseTransaction::query()
                ->when(Schema::hasColumn('franchise_transactions', 'transaction_type_id'),
                    fn (Builder $query) => $query->whereIn('transaction_type_id', DB::table('transaction_types')->where('code', 'amendment')->select('id')),
                    fn (Builder $query) => $query->where('transaction_type', 'amendment'),
                )
                ->whereHas('amendment.transfer')
                ->whereHas('attachments')
                ->with('amendment.transfer')
                ->chunkById(200, function ($transactions) {
                    foreach ($transactions as $transaction) {
                        $transaction->attachments()->update([
                            'franchise_ownership_id' => $transaction->attachmentOwnershipId(),
                        ]);
                    }
                });
        });
    }

    public function down(): void
    {
        // Keep corrected document links on rollback.
    }
};
