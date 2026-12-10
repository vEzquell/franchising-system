<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->engine('InnoDB');
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['notifiable_type', 'notifiable_id', 'type', 'read_at'], 'notifications_recipient_unread_index');
        });

        DB::table('transaction_corrections as corrections')
            ->join('franchise_transactions as transactions', 'transactions.id', '=', 'corrections.franchise_transaction_id')
            ->join('franchises', 'franchises.id', '=', 'transactions.franchise_id')
            ->join('users', 'users.id', '=', 'transactions.created_by')
            ->whereNull('corrections.resubmitted_at')
            ->where('transactions.status', 'rejected')
            ->where('users.status', 'active')
            ->select('corrections.id', 'corrections.reviewer_name', 'corrections.created_at', 'transactions.created_by',
                'transactions.transaction_type', 'transactions.transaction_type_name', 'franchises.franchise_number',
                'transactions.id as transaction_id')
            ->chunkById(200, function ($corrections): void {
                DB::table('notifications')->insert($corrections->map(fn ($correction): array => [
                    'id' => (string) Str::uuid(),
                    'type' => 'transaction-activity',
                    'notifiable_type' => 'App\\Models\\User',
                    'notifiable_id' => $correction->created_by,
                    'data' => json_encode([
                        'transaction_id' => $correction->transaction_id,
                        'title' => 'Returned for correction',
                        'transaction_label' => ($correction->transaction_type_name ?? Str::headline($correction->transaction_type)).' · '.$correction->franchise_number,
                        'actor' => $correction->reviewer_name,
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => $correction->created_at,
                    'updated_at' => $correction->created_at,
                ])->all());
            }, 'corrections.id', 'id');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
