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
        Schema::table('franchise_amendments', function (Blueprint $table) {
            $table->foreignId('franchise_owner_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('franchise_amendments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('franchise_owner_id');
            $table->dropConstrainedForeignId('vehicle_id');
        });
    }
};
