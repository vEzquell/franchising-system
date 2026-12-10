<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array REFERENCING_TABLES = ['franchise_transactions', 'requirements'];

    public function up(): void
    {
        $this->changeReferences(toIds: true);
    }

    public function down(): void
    {
        $this->changeReferences(toIds: false);
    }

    private function changeReferences(bool $toIds): void
    {
        if (DB::getDriverName() === 'sqlite') {
            Schema::withoutForeignKeyConstraints(fn () => DB::transaction(fn () => $this->convert($toIds)));

            return;
        }

        $this->convert($toIds);
    }

    private function convert(bool $toIds): void
    {
        $oldColumn = $toIds ? 'transaction_type' : 'transaction_type_id';
        $newColumn = $toIds ? 'transaction_type_id' : 'transaction_type';
        $oldKey = $toIds ? 'code' : 'id';
        $newKey = $toIds ? 'id' : 'code';

        if ($toIds && DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE transaction_types ADD id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT UNIQUE');
        }

        if ($toIds && DB::getDriverName() === 'sqlite') {
            $this->rebuildSqliteTypes(toIds: true);
        }

        foreach (self::REFERENCING_TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($newColumn, $toIds): void {
                $column = $toIds ? $blueprint->unsignedBigInteger($newColumn) : $blueprint->string($newColumn, 24);
                $column->nullable();
            });

            DB::table($table)->update([
                $newColumn => DB::table('transaction_types')->select($newKey)
                    ->whereColumn($oldKey, "{$table}.{$oldColumn}"),
            ]);

            Schema::table($table, function (Blueprint $blueprint) use ($newColumn, $toIds): void {
                $column = $toIds ? $blueprint->unsignedBigInteger($newColumn) : $blueprint->string($newColumn, 24);
                $column->change();
            });
        }

        foreach (self::REFERENCING_TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($oldColumn): void {
                $blueprint->dropForeign([$oldColumn]);
            });
        }

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement($toIds
                ? 'ALTER TABLE transaction_types DROP PRIMARY KEY, ADD PRIMARY KEY (id), DROP INDEX id, ADD UNIQUE transaction_types_code_unique (code)'
                : 'ALTER TABLE transaction_types DROP PRIMARY KEY, DROP COLUMN id, DROP INDEX transaction_types_code_unique, ADD PRIMARY KEY (code)');
        } elseif (! $toIds) {
            $this->rebuildSqliteTypes(toIds: false);
        }

        foreach (self::REFERENCING_TABLES as $table) {
            $this->replaceIndexes($table, $oldColumn, $newColumn);

            Schema::table($table, function (Blueprint $blueprint) use ($oldColumn, $newColumn, $newKey): void {
                $blueprint->foreign($newColumn)->references($newKey)->on('transaction_types')->restrictOnDelete();
                $blueprint->dropColumn($oldColumn);
            });
        }
    }

    private function replaceIndexes(string $table, string $oldColumn, string $newColumn): void
    {
        if ($table === 'requirements') {
            Schema::table($table, function (Blueprint $blueprint) use ($oldColumn, $newColumn): void {
                $blueprint->dropUnique([$oldColumn, 'name']);
                $blueprint->unique([$newColumn, 'name']);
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

    private function rebuildSqliteTypes(bool $toIds): void
    {
        Schema::create('transaction_types_rebuilt', function (Blueprint $table) use ($toIds): void {
            if ($toIds) {
                $table->id();
            }

            $code = $table->string('code', 24);
            if (! $toIds) {
                $code->primary();
            }

            $table->string('name', 120);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $columns = ['code', 'name', 'is_active', 'created_at', 'updated_at'];
        DB::table('transaction_types_rebuilt')->insertUsing($columns, DB::table('transaction_types')->select($columns)->orderBy('code'));

        Schema::drop('transaction_types');
        Schema::rename('transaction_types_rebuilt', 'transaction_types');
        Schema::table('transaction_types', function (Blueprint $table) use ($toIds): void {
            $table->unique('name');
            if ($toIds) {
                $table->unique('code');
            }
        });
    }
};
