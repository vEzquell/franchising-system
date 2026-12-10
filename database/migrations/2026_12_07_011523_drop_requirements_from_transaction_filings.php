<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('attachments', 'requirement_id')) {
            $hasForeignKey = collect(Schema::getForeignKeys('attachments'))
                ->contains(fn (array $key): bool => $key['columns'] === ['requirement_id']);

            Schema::table('attachments', function (Blueprint $table) use ($hasForeignKey): void {
                if ($hasForeignKey) {
                    $table->dropForeign(['requirement_id']);
                }
                $table->dropColumn('requirement_id');
            });
        }

        Schema::dropIfExists('requirements');
    }

    public function down(): void
    {
        Schema::create('requirements', function (Blueprint $table): void {
            $table->engine('InnoDB');
            $table->id();
            $table->foreignId('transaction_type_id')->constrained()->restrictOnDelete();
            $table->string('name', 191);
            $table->text('description')->nullable();
            $table->timestamps();
            $table->unique(['transaction_type_id', 'name']);
        });

        Schema::table('attachments', function (Blueprint $table): void {
            $table->foreignId('requirement_id')->nullable()->constrained()->nullOnDelete();
        });
    }
};
