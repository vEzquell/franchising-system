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
        Schema::table('attachments', function (Blueprint $table): void {
            $table->foreignId('library_franchise_id')->nullable()->constrained('franchises')->restrictOnDelete();
            $table->string('library_document_key', 64)->nullable();
            $table->unique(['library_franchise_id', 'library_document_key'], 'attachments_franchise_library_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('attachments', function (Blueprint $table): void {
            $table->dropForeign(['library_franchise_id']);
            $table->dropUnique('attachments_franchise_library_unique');
            $table->dropColumn(['library_franchise_id', 'library_document_key']);
        });
    }
};
