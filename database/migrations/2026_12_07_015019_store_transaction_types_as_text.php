<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array TABLES = ['franchise_transactions', 'transaction_batches'];

    private const array DEFAULT_LABELS = [
        'application' => 'Application',
        'renewal' => 'Renewal',
        'substitution' => 'Substitution',
        'amendment' => 'Amendment',
    ];

    public function up(): void
    {
        $this->changeSchema(function (): void {
            foreach (self::TABLES as $table) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->string('transaction_type', 24)->nullable();
                    $blueprint->string('transaction_type_name', 120)->nullable();
                });
            }

            foreach (DB::table('transaction_types')->orderBy('id')->cursor() as $type) {
                $value = strcasecmp($type->name, 'Sticker') === 0 && ! isset(self::DEFAULT_LABELS[$type->code])
                    ? 'sticker'
                    : $type->code;

                foreach (self::TABLES as $table) {
                    DB::table($table)->where('transaction_type_id', $type->id)->update([
                        'transaction_type' => $value,
                        'transaction_type_name' => $type->name,
                    ]);
                }
            }

            foreach (self::TABLES as $table) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->string('transaction_type', 24)->change();
                    $blueprint->dropForeign(['transaction_type_id']);
                });
                $this->replaceIndexes($table, 'transaction_type_id', 'transaction_type');

                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->dropColumn('transaction_type_id');
                });
            }

            Schema::drop('transaction_types');
        });
    }

    public function down(): void
    {
        $this->changeSchema(function (): void {
            Schema::create('transaction_types', function (Blueprint $table): void {
                $table->engine('InnoDB');
                $table->id();
                $table->string('code', 24)->unique();
                $table->string('name', 120)->unique();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });

            $labels = self::DEFAULT_LABELS;
            foreach (self::TABLES as $table) {
                $stored = DB::table($table)->groupBy('transaction_type')
                    ->selectRaw('transaction_type, MAX(transaction_type_name) AS label')->pluck('label', 'transaction_type');
                foreach ($stored as $value => $label) {
                    $labels[$value] = $label ?? $labels[$value] ?? ucfirst($value);
                }
            }

            foreach ($labels as $value => $label) {
                DB::table('transaction_types')->insert([
                    'code' => $value,
                    'name' => $label,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            foreach (self::TABLES as $table) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->unsignedBigInteger('transaction_type_id')->nullable();
                });
                DB::table($table)->update([
                    'transaction_type_id' => DB::table('transaction_types')->select('id')->whereColumn('code', "{$table}.transaction_type"),
                ]);
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->unsignedBigInteger('transaction_type_id')->change();
                    $blueprint->foreign('transaction_type_id')->references('id')->on('transaction_types')->restrictOnDelete();
                });
                $this->replaceIndexes($table, 'transaction_type', 'transaction_type_id');
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->dropColumn(['transaction_type', 'transaction_type_name']);
                });
            }
        });
    }

    private function changeSchema(Closure $change): void
    {
        if (DB::getDriverName() === 'sqlite') {
            Schema::withoutForeignKeyConstraints(fn () => DB::transaction($change));

            return;
        }

        $change();
    }

    private function replaceIndexes(string $table, string $oldColumn, string $newColumn): void
    {
        if ($table === 'transaction_batches') {
            Schema::table($table, function (Blueprint $blueprint) use ($oldColumn, $newColumn): void {
                $blueprint->dropUnique([$oldColumn, 'number']);
                $blueprint->unique([$newColumn, 'number']);
            });

            return;
        }

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->dropIndex('franchise_transaction_lookup_idx');
            $blueprint->dropIndex('franchise_transactions_report_index');
        });
        Schema::table($table, function (Blueprint $blueprint) use ($newColumn): void {
            $blueprint->index(['franchise_id', $newColumn, 'status'], 'franchise_transaction_lookup_idx');
            $blueprint->index([$newColumn, 'created_at', 'id'], 'franchise_transactions_report_index');
        });
    }
};
