<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transaction_corrections', function (Blueprint $table): void {
            $table->engine('InnoDB');
            $table->id();
            $table->foreignId('franchise_transaction_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reviewer_name');
            $table->text('reason');
            $table->json('attachment_ids');
            $table->timestamp('created_at');
            $table->timestamp('resubmitted_at')->nullable();
            $table->index(['franchise_transaction_id', 'resubmitted_at'], 'transaction_corrections_open_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_corrections');
    }
};
