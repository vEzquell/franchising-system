<?php

use App\Models\Franchise;
use App\Models\FranchiseTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('the transaction type migration preserves existing filing and requirement associations', function () {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    $textTypes = require database_path('migrations/2026_12_07_015019_store_transaction_types_as_text.php');
    $textTypes->down();

    $removeRequirements = require database_path('migrations/2026_12_07_011523_drop_requirements_from_transaction_filings.php');
    $removeRequirements->down();

    $migration = require database_path('migrations/2026_12_07_005744_use_ids_for_transaction_types.php');
    $migration->down();

    $customCode = 'type_1rvcp6l5544dhg5vjhs';
    $customName = 'SUBSTITUTION OF UNIT & TRANSFER OF FRANCHISE';
    DB::table('transaction_types')->insert(['code' => $customCode, 'name' => $customName, 'is_active' => false]);
    $franchise = Franchise::create(['franchise_number' => 'MIGRATION-001']);
    $filingId = DB::table('franchise_transactions')->insertGetId([
        'franchise_id' => $franchise->id,
        'transaction_type' => $customCode,
        'date_filed' => '2026-11-20',
    ]);
    $renewalId = DB::table('franchise_transactions')->insertGetId([
        'franchise_id' => $franchise->id,
        'transaction_type' => 'renewal',
        'date_filed' => '2026-11-20',
    ]);
    $requirementId = DB::table('requirements')->insertGetId([
        'transaction_type' => $customCode,
        'name' => 'Valid ID',
    ]);

    $migration->up();

    $customType = DB::table('transaction_types')->where('code', $customCode)->sole();

    expect(Schema::hasColumn('franchise_transactions', 'transaction_type'))->toBeFalse();
    expect($customType->id)->toBeInt();
    expect($customType->name)->toBe($customName);
    expect((bool) $customType->is_active)->toBeFalse();
    $this->assertDatabaseHas('franchise_transactions', ['id' => $filingId, 'transaction_type_id' => $customType->id]);
    $this->assertDatabaseHas('requirements', ['id' => $requirementId, 'transaction_type_id' => $customType->id]);
    $this->assertDatabaseHas('franchise_transactions', ['id' => $renewalId, 'transaction_type_id' => legacyTransactionTypeId('renewal')]);
    expect(fn () => DB::table('transaction_types')->where('id', $customType->id)->delete())->toThrow(QueryException::class);

    $migration->down();

    $this->assertDatabaseHas('franchise_transactions', ['id' => $filingId, 'transaction_type' => $customCode]);
    $this->assertDatabaseHas('franchise_transactions', ['id' => $renewalId, 'transaction_type' => 'renewal']);
    $this->assertDatabaseHas('requirements', ['id' => $requirementId, 'transaction_type' => $customCode]);
});

test('the batch migration groups existing transactions by type without changing filing statuses', function () {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    $textTypes = require database_path('migrations/2026_12_07_015019_store_transaction_types_as_text.php');
    $textTypes->down();
    $migration = require database_path('migrations/2026_12_07_013517_create_transaction_batches_table.php');
    $migration->down();

    $renewal = legacyTransactionTypeId('renewal');
    $application = legacyTransactionTypeId('application');
    $filing = ['transaction_type_id' => $renewal, 'date_filed' => '2026-11-20', 'status' => 'approved'];
    DB::table('franchise_transactions')->insert(array_fill(0, 50, $filing));
    $otherId = DB::table('franchise_transactions')->insertGetId([...$filing, 'transaction_type_id' => $application]);
    $lastRenewalId = DB::table('franchise_transactions')->insertGetId($filing);

    $migration->up();

    $batches = DB::table('transaction_batches')->where('transaction_type_id', $renewal)->orderBy('number')->pluck('id');
    expect($batches)->toHaveCount(2);
    $this->assertDatabaseCount('transaction_batches', 3);
    expect(DB::table('franchise_transactions')->where('transaction_batch_id', $batches[0])->count())->toBe(50);
    $this->assertDatabaseHas('franchise_transactions', [
        'id' => $lastRenewalId,
        'transaction_batch_id' => $batches[1],
        'status' => 'approved',
    ]);
    expect(DB::table('franchise_transactions')->where('id', $otherId)->value('transaction_batch_id'))
        ->not->toBeNull()->not->toBeIn($batches->all());
});

test('switching to text preserves filing labels and submitted batch membership', function () {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    $migration = require database_path('migrations/2026_12_07_015019_store_transaction_types_as_text.php');
    $migration->down();

    $label = 'SUBSTITUTION OF UNIT & TRANSFER OF FRANCHISE';
    $legacy = 'type_1rvcp6l5544dhg5vjhs';
    $typeId = DB::table('transaction_types')->insertGetId(['code' => $legacy, 'name' => $label]);
    $batchId = DB::table('transaction_batches')->insertGetId([
        'transaction_type_id' => $typeId, 'number' => 1, 'submitted_at' => '2026-12-01 10:00:00',
    ]);
    $filingId = DB::table('franchise_transactions')->insertGetId([
        'transaction_type_id' => $typeId, 'transaction_batch_id' => $batchId, 'date_filed' => '2026-11-20',
    ]);
    $renewalId = DB::table('franchise_transactions')->insertGetId([
        'transaction_type_id' => legacyTransactionTypeId('renewal'), 'date_filed' => '2026-11-21',
    ]);

    $migration->up();

    expect(Schema::hasTable('transaction_types'))->toBeFalse();
    expect(Schema::hasColumn('franchise_transactions', 'transaction_type_id'))->toBeFalse();
    expect(Schema::hasColumn('transaction_batches', 'transaction_type_id'))->toBeFalse();
    expect(FranchiseTransaction::findOrFail($filingId)->transaction_type_name)->toBe($label);
    $this->assertDatabaseHas('franchise_transactions', ['id' => $filingId, 'transaction_batch_id' => $batchId, 'transaction_type' => $legacy]);
    $this->assertDatabaseHas('franchise_transactions', ['id' => $renewalId, 'transaction_type' => 'renewal']);
    $this->assertDatabaseHas('transaction_batches', ['id' => $batchId, 'transaction_type_name' => $label, 'submitted_at' => '2026-12-01 10:00:00']);

    $migration->down();

    $this->assertDatabaseHas('franchise_transactions', ['id' => $filingId, 'transaction_type_id' => legacyTransactionTypeId($legacy)]);
});
