<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('transaction_batches')) {
            Schema::create('transaction_batches', function (Blueprint $table): void {
                $table->engine('InnoDB');
                $table->id();
                $table->foreignId('transaction_type_id')->constrained()->restrictOnDelete();
                $table->unsignedInteger('number');
                $table->timestamp('submitted_at')->nullable();
                $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->unique(['transaction_type_id', 'number']);
            });
        }

        if (! Schema::hasColumn('franchise_transactions', 'transaction_batch_id')) {
            Schema::table('franchise_transactions', function (Blueprint $table): void {
                $table->foreignId('transaction_batch_id')->nullable()->constrained()->restrictOnDelete();
            });
        }

        foreach (DB::table('transaction_types')->orderBy('id')->pluck('id') as $typeId) {
            DB::transaction(function () use ($typeId): void {
                DB::table('transaction_types')->where('id', $typeId)->lockForUpdate()->first();
                $number = (int) DB::table('transaction_batches')->where('transaction_type_id', $typeId)->max('number');
                DB::table('franchise_transactions')->select('id')
                    ->where('transaction_type_id', $typeId)->whereNull('transaction_batch_id')
                    ->chunkById(50, function (Collection $transactions) use ($typeId, &$number): void {
                        $batchId = DB::table('transaction_batches')->insertGetId([
                            'transaction_type_id' => $typeId,
                            'number' => ++$number,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);

                        DB::table('franchise_transactions')->whereIn('id', $transactions->pluck('id'))
                            ->update(['transaction_batch_id' => $batchId]);
                    });
            });
        }
    }

    public function down(): void
    {
        Schema::table('franchise_transactions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('transaction_batch_id');
        });

        Schema::dropIfExists('transaction_batches');
    }
};
