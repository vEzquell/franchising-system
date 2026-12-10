<?php

use App\Models\Franchise;
use App\Models\FranchiseTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;

test('requirements routes and checklist data are removed', function () {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();

    expect(Route::has('requirements.index'))->toBeFalse()
        ->and(Route::has('requirements.store'))->toBeFalse()
        ->and(Route::has('requirements.update'))->toBeFalse()
        ->and(Route::has('requirements.destroy'))->toBeFalse()
        ->and(Schema::hasTable('requirements'))->toBeFalse()
        ->and(Schema::hasColumn('attachments', 'requirement_id'))->toBeFalse();
});

test('removing requirements preserves previously uploaded transaction attachments', function () {
    Storage::fake('local');
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    $textTypes = require database_path('migrations/2026_12_07_015019_store_transaction_types_as_text.php');
    $textTypes->down();

    $migration = require database_path('migrations/2026_12_07_011523_drop_requirements_from_transaction_filings.php');
    $migration->down();

    $staff = User::create(['name' => 'Staff', 'username' => 'requirements-retirement', 'password' => 'password']);
    $staff->givePermissionTo(Permission::create(['name' => 'view transactions', 'guard_name' => 'web']));
    $franchise = Franchise::create(['franchise_number' => 'F-LEGACY-ATTACHMENTS']);
    $typeId = legacyTransactionTypeId('renewal');
    $transactionId = DB::table('franchise_transactions')->insertGetId([
        'franchise_id' => $franchise->id, 'transaction_type_id' => $typeId, 'date_filed' => today(),
    ]);
    $transaction = FranchiseTransaction::findOrFail($transactionId);
    $requirementId = DB::table('requirements')->insertGetId(['transaction_type_id' => $typeId, 'name' => 'Valid ID']);
    $path = 'transaction-attachments/id.pdf';
    Storage::disk('local')->put($path, '%PDF');
    $attachment = $transaction->attachments()->create([
        'document_type' => 'Requirement',
        'document_name' => 'Valid ID',
        'original_name' => 'id.pdf',
        'disk' => 'local',
        'path' => $path,
        'mime_type' => 'application/pdf',
        'size' => 4,
    ]);
    DB::table('attachments')->where('id', $attachment->id)->update(['requirement_id' => $requirementId]);

    $migration->up();

    $this->assertModelExists($transaction);
    $this->assertDatabaseHas('attachments', [
        'id' => $attachment->id,
        'franchise_transaction_id' => $transaction->id,
        'document_name' => 'Valid ID',
        'path' => $path,
    ]);
    $this->actingAs($staff)->get(protectedRecordRoute('transactions.attachments.download', [$transaction, $attachment]))
        ->assertDownload('id.pdf');
});
