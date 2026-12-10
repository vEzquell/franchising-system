<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::transaction(function (): void {
            $usesSnapshot = Schema::hasColumn('franchise_transactions', 'transaction_type_name');
            $usesIds = Schema::hasColumn('franchise_transactions', 'transaction_type_id');
            $approvals = DB::table('franchise_transactions as transaction')
                ->when($usesSnapshot,
                    fn ($query) => $query->where(fn ($type) => $type->where('transaction.transaction_type', 'sticker')
                        ->orWhereRaw('LOWER(transaction_type_name) = ?', ['sticker'])),
                    fn ($query) => $query->join('transaction_types as type', $usesIds ? 'type.id' : 'type.code', '=', $usesIds ? 'transaction.transaction_type_id' : 'transaction.transaction_type')
                        ->whereRaw('LOWER(type.name) = ?', ['sticker']),
                )
                ->join('franchises as franchise', 'franchise.id', '=', 'transaction.franchise_id')
                ->where('transaction.status', 'approved')
                ->whereNotNull('transaction.approved_at')
                ->select('transaction.franchise_id', 'franchise.franchise_number', 'transaction.approved_at', 'transaction.approved_by')
                ->orderBy('transaction.approved_at')->orderBy('transaction.id')
                ->lazy();

            foreach ($approvals as $approval) {
                if (preg_match('/[0-9]+$/', $approval->franchise_number, $matches) !== 1) {
                    continue;
                }

                $year = Carbon::parse($approval->approved_at, 'UTC')->setTimezone('Asia/Manila')->year;
                $identity = ['franchise_id' => $approval->franchise_id, 'year' => $year];

                if (DB::table('franchise_stickers')->where($identity)->exists()) {
                    continue;
                }

                DB::table('franchise_stickers')->insert($identity + [
                    'sticker_number' => $matches[0],
                    'status' => 'released',
                    'released_at' => $approval->approved_at,
                    'released_by' => $approval->approved_by,
                    'created_at' => $approval->approved_at,
                    'updated_at' => $approval->approved_at,
                ]);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Preserve sticker releases as historical records on rollback.
    }
};
