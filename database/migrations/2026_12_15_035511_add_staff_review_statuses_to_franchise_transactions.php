<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array STATUSES = ['pending', 'under_review', 'approved', 'rejected', 'cancelled', 'endorsed'];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('franchise_transactions', function (Blueprint $table): void {
            $table->enum('status', [...self::STATUSES, 'first_approved', 'ready_to_endorse'])->default('pending')->change();
        });

        DB::table('franchise_transactions')->where('status', 'under_review')
            ->whereNotNull('first_approved_at')->whereNotNull('second_approved_at')->update(['status' => 'ready_to_endorse']);
        DB::table('franchise_transactions')->where('status', 'under_review')
            ->whereNotNull('first_approved_at')->update(['status' => 'first_approved']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('franchise_transactions')->whereIn('status', ['first_approved', 'ready_to_endorse'])
            ->update(['status' => 'under_review']);

        Schema::table('franchise_transactions', function (Blueprint $table): void {
            $table->enum('status', self::STATUSES)->default('pending')->change();
        });
    }
};
