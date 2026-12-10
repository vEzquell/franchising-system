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
            $table->dropColumn('mv_file_number');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('franchise_transactions', function (Blueprint $table): void {
            $table->string('mv_file_number', 50)->nullable();
        });
    }
};
