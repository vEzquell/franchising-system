<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('franchise_transactions', function (Blueprint $table): void {
            $table->foreignId('second_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('second_approved_at')->nullable();
        });

        Schema::table('transaction_batches', function (Blueprint $table): void {
            $table->timestamp('endorsed_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transaction_batches', function (Blueprint $table): void {
            $table->dropColumn('endorsed_at');
        });

        Schema::table('franchise_transactions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('second_approved_by');
            $table->dropColumn('second_approved_at');
        });
    }
};
