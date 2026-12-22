<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const string VEHICLE_DETAILS = "make_type, (COALESCE(plate_number, '')), (COALESCE(motor_number, '')), (COALESCE(chassis_number, ''))";

    private const string MISSING_IDENTIFIERS = '(plate_number IS NULL) + 2 * (motor_number IS NULL) + 4 * (chassis_number IS NULL)';

    public function up(): void
    {
        $this->replaceIndex(self::VEHICLE_DETAILS.", (COALESCE(mv_file_no, '')), (".self::MISSING_IDENTIFIERS.' + 8 * (mv_file_no IS NULL))');
    }

    public function down(): void
    {
        $this->replaceIndex(self::VEHICLE_DETAILS.', ('.self::MISSING_IDENTIFIERS.')');
    }

    private function replaceIndex(string $details): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::transaction(function () use ($details): void {
                DB::statement('DROP INDEX vehicles_details_unique');
                DB::statement("CREATE UNIQUE INDEX vehicles_details_unique ON vehicles ($details)");
            });

            return;
        }

        DB::statement(<<<SQL
            ALTER TABLE vehicles
                DROP INDEX vehicles_details_unique,
                ADD UNIQUE INDEX vehicles_details_unique ($details)
            SQL);
    }
};
