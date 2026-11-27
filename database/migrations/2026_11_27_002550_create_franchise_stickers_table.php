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
        Schema::create('franchise_stickers', function (Blueprint $table): void {
            $table->engine('InnoDB');
            $table->id();
            $table->foreignId('franchise_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('year');
            $table->string('sticker_number', 50)->nullable();
            $table->enum('status', ['pending_release', 'released', 'voided'])->default('pending_release');
            $table->timestamp('released_at')->nullable();
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('replaces_sticker_id')->nullable()->constrained('franchise_stickers')->restrictOnDelete();
            $table->text('replacement_reason')->nullable();
            $table->unsignedSmallInteger('released_year')->nullable()->virtualAs("CASE WHEN status = 'released' THEN year ELSE NULL END");
            $table->timestamps();

            $table->index(['franchise_id', 'year']);
            $table->unique(['franchise_id', 'released_year']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('franchise_stickers');
    }
};
