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
        Schema::table('franchise_transactions', function (Blueprint $table) {
            $table->string('ttfo_number', 50)->nullable();
            $table->string('mv_file_number', 50)->nullable();
            $table->index(['transaction_type', 'created_at', 'id'], 'franchise_transactions_report_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('franchise_transactions', function (Blueprint $table) {
            $table->dropIndex('franchise_transactions_report_index');
            $table->dropColumn(['ttfo_number', 'mv_file_number']);
        });
    }
};
