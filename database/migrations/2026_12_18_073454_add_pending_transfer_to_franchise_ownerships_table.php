<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('franchise_ownerships', function (Blueprint $table) {
            $table->unsignedBigInteger('franchise_owner_id')->nullable()->change();
            $table->date('started_at')->nullable()->change();
            $table->foreignId('pending_transfer_id')->nullable()->unique()
                ->constrained('franchise_transactions')->cascadeOnDelete();
        });

        DB::table('franchise_ownerships')->insertUsing(
            ['franchise_id', 'pending_transfer_id', 'created_at', 'updated_at'],
            DB::table('franchise_transactions')->select('franchise_id', 'id', 'created_at', 'updated_at')
                ->whereNotNull('transfer_details')->whereNotIn('status', ['approved', 'cancelled']),
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('franchise_ownerships')->whereNotNull('pending_transfer_id')->delete();
        Schema::table('franchise_ownerships', function (Blueprint $table) {
            $table->dropUnique(['pending_transfer_id']);
            $table->dropConstrainedForeignId('pending_transfer_id');
            $table->unsignedBigInteger('franchise_owner_id')->nullable(false)->change();
            $table->date('started_at')->nullable(false)->change();
        });
    }
};
