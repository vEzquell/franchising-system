<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array STATUSES = ['pending', 'under_review', 'approved', 'rejected', 'cancelled'];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('franchise_transactions', function (Blueprint $table) {
            $table->enum('status', [...self::STATUSES, 'endorsed'])->default('pending')->change();
            $table->foreignId('endorsed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('endorsed_at')->nullable();
            $table->json('approval_details')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('franchise_transactions')->where('status', 'endorsed')->update(['status' => 'under_review']);

        Schema::table('franchise_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('endorsed_by');
            $table->dropColumn(['endorsed_at', 'approval_details']);
            $table->enum('status', self::STATUSES)->default('pending')->change();
        });
    }
};
