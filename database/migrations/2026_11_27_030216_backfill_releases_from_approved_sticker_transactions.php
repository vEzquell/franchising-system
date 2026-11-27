<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::transaction(function (): void {
            $approvals = DB::table('franchise_transactions as transaction')
                ->join('transaction_types as type', 'type.code', '=', 'transaction.transaction_type')
                ->join('franchises as franchise', 'franchise.id', '=', 'transaction.franchise_id')
                ->whereRaw('LOWER(type.name) = ?', ['sticker'])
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
