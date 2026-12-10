<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $orphanedNumbers = DB::table('franchise_transactions')
            ->whereRaw("TRIM(ttfo_number) <> ''")
            ->whereNotExists(DB::table('franchises')->select('id')->whereColumn('franchises.id', 'franchise_transactions.franchise_id'));
        if ($orphanedNumbers->exists()) {
            throw new RuntimeException('A transaction with a TTFO number has no franchise. Assign it to a franchise before moving the field.');
        }

        if (! Schema::hasColumn('franchises', 'ttfo_number')) {
            Schema::table('franchises', function (Blueprint $table): void {
                $table->string('ttfo_number', 50)->nullable();
            });
        }

        $latestNumber = DB::table('franchise_transactions')
            ->selectRaw('TRIM(ttfo_number)')
            ->whereColumn('franchise_transactions.franchise_id', 'franchises.id')
            ->whereRaw("TRIM(ttfo_number) <> ''")
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(1);

        DB::table('franchises')->whereNull('ttfo_number')->whereExists(clone $latestNumber)
            ->update(['ttfo_number' => $latestNumber]);

        Schema::table('franchise_transactions', function (Blueprint $table): void {
            $table->dropColumn('ttfo_number');
        });
    }

    public function down(): void
    {
        Schema::table('franchise_transactions', function (Blueprint $table): void {
            $table->string('ttfo_number', 50)->nullable();
        });

        DB::table('franchise_transactions')->update([
            'ttfo_number' => DB::table('franchises')->select('ttfo_number')->whereColumn('franchises.id', 'franchise_transactions.franchise_id'),
        ]);

        Schema::table('franchises', function (Blueprint $table): void {
            $table->dropColumn('ttfo_number');
        });
    }
};
