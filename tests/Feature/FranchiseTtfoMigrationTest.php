<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('the latest nonblank transaction TTFO number moves to its franchise', function () {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    $migration = require database_path('migrations/2026_12_07_025955_move_ttfo_number_to_franchises.php');
    $migration->down();

    $franchiseId = DB::table('franchises')->insertGetId(['franchise_number' => 'F-TTFO']);
    $otherId = DB::table('franchises')->insertGetId(['franchise_number' => 'F-NO-TTFO']);
    $snapshot = [
        'franchise_id' => $franchiseId,
        'transaction_type' => 'renewal',
        'date_filed' => '2026-11-20',
        'created_at' => '2026-11-20 11:00:00',
    ];
    DB::table('franchise_transactions')->insert([
        [...$snapshot, 'ttfo_number' => 'OLD-017'],
        [...$snapshot, 'ttfo_number' => ' 000-019 '],
        [...$snapshot, 'ttfo_number' => ' ', 'created_at' => '2026-11-21 11:00:00'],
    ]);

    $migration->up();

    $this->assertDatabaseHas('franchises', ['id' => $franchiseId, 'ttfo_number' => '000-019']);
    $this->assertDatabaseHas('franchises', ['id' => $otherId, 'ttfo_number' => null]);
    $this->assertDatabaseCount('franchise_transactions', 3);
    expect(Schema::hasColumn('franchise_transactions', 'ttfo_number'))->toBeFalse();

    $migration->down();

    expect(DB::table('franchise_transactions')->where('franchise_id', $franchiseId)->pluck('ttfo_number')->all())
        ->toBe(['000-019', '000-019', '000-019']);
});

test('the migration preserves an unassigned transaction TTFO number for review', function () {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    $migration = require database_path('migrations/2026_12_07_025955_move_ttfo_number_to_franchises.php');
    $migration->down();

    $id = DB::table('franchise_transactions')->insertGetId([
        'transaction_type' => 'renewal', 'date_filed' => '2026-11-20', 'ttfo_number' => '000-001',
    ]);

    expect(fn () => $migration->up())->toThrow(RuntimeException::class);
    $this->assertDatabaseHas('franchise_transactions', ['id' => $id, 'ttfo_number' => '000-001']);
});
