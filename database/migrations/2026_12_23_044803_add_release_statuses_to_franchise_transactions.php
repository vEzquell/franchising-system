<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array PREVIOUS_STATUSES = ['pending', 'under_review', 'approved', 'rejected', 'cancelled', 'endorsed', 'first_approved', 'ready_to_endorse'];

    public function up(): void
    {
        Schema::table('franchise_transactions', function (Blueprint $table): void {
            $table->enum('status', [...self::PREVIOUS_STATUSES, 'for_payment', 'ready_to_release', 'released'])->default('pending')->change();
        });
    }

    public function down(): void
    {
        DB::table('franchise_transactions')->whereIn('status', ['for_payment', 'ready_to_release'])->update(['status' => 'endorsed']);
        DB::table('franchise_transactions')->where('status', 'released')->update(['status' => 'approved']);

        Schema::table('franchise_transactions', function (Blueprint $table): void {
            $table->enum('status', self::PREVIOUS_STATUSES)->default('pending')->change();
        });
    }
};
