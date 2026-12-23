<?php

use App\Models\Franchise;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->staff = User::create(['name' => 'Staff', 'username' => 'transaction-types-staff', 'password' => 'password']);
    $this->staff->givePermissionTo(Permission::create(['name' => 'view transactions', 'guard_name' => 'web']));
    $this->processPermission = Permission::create(['name' => 'process transactions', 'guard_name' => 'web']);
});

test('the transaction type administration routes are unavailable', function () {
    $this->staff->givePermissionTo($this->processPermission);
    $this->actingAs($this->staff);

    $this->get('/transaction-types')->assertNotFound();
    $this->postJson('/transaction-types', ['name' => 'New type', 'is_active' => true])->assertNotFound();
    $this->postJson('/transaction-types/1', ['name' => 'Renamed', 'is_active' => false])->assertNotFound();
    $this->deleteJson('/transaction-types/1')->assertNotFound();

    expect(Schema::hasTable('transaction_types'))->toBeFalse();
});

test('transaction creation accepts custom type text and rejects invalid values', function () {
    Storage::fake('local');
    $this->staff->givePermissionTo($this->processPermission);
    $this->actingAs($this->staff);
    $franchise = Franchise::create(['franchise_number' => 'F-TYPE-0001', 'date_issued' => '2025-01-10', 'expiration_date' => '2026-01-10']);

    $payload = ['franchise_id' => recordReference($franchise), 'transaction_type' => 'certified_copy', 'remarks' => 'For filing'];
    $this->postJson(route('transactions.store'), [...$payload, 'certificate_issue_date' => '2026-01-01'])
        ->assertUnprocessable()->assertJsonValidationErrors('certificate_issue_date');
    $this->postJson(route('transactions.store'), [...$payload, 'attachments' => [[
        'document_name' => 'ID', 'file' => UploadedFile::fake()->create('id.pdf', 1, 'application/pdf'),
    ]]])->assertCreated();
    $transaction = $franchise->transactions()->sole();
    Storage::disk('local')->assertExists($transaction->attachments()->where('document_name', 'ID')->sole()->path);
    expect($transaction->transaction_type)->toBe('certified_copy');

    foreach (['bad type', 1, str_repeat('a', 25)] as $invalidType) {
        $this->postJson(route('transactions.store'), [...$payload, 'transaction_type' => $invalidType])
            ->assertUnprocessable()->assertJsonValidationErrors('transaction_type');
    }
    $this->getJson(route('transactions.index'))->assertOk()
        ->assertJsonMissingPath('transactionTypes')
        ->assertJsonFragment(['value' => 'certified_copy', 'label' => 'Certified Copy', 'workflow' => 'general'])
        ->assertJsonPath('transactions.data.0.transaction_type_name', 'Certified Copy');
    $this->getJson(protectedRecordRoute('transactions.show', $transaction))->assertOk()
        ->assertJsonPath('transaction.transaction_type_name', 'Certified Copy')->assertJsonPath('transaction.remarks', 'For filing');

    approveTransaction($this, $transaction);
    expect($transaction->fresh()->status)->toBe('released');
    expect($franchise->fresh()->date_issued->toDateString())->toBe('2025-01-10');
    expect($franchise->fresh()->expiration_date->toDateString())->toBe('2026-01-10');
});

test('a combined transaction type with no filings has an empty batch report', function () {
    $this->actingAs($this->staff)
        ->getJson(route('transactions.report.index', ['type' => 'renewal_subst_transfer']))
        ->assertOk()
        ->assertJsonPath('report.transaction_count', 0)
        ->assertJsonCount(0, 'report.data');
});

test('the filing form can submit a new dropdown value and report it', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-CUSTOM-FILING']);
    $payload = [
        'franchise_id' => recordReference($franchise),
        'filings' => [['transaction_type' => 'extension_request']],
    ];

    $this->actingAs($this->staff)->postJson(route('transactions.file'), $payload)->assertCreated();
    $this->assertDatabaseHas('franchise_transactions', [
        'franchise_id' => $franchise->id,
        'transaction_type' => 'extension_request',
    ]);
    $this->getJson(route('transactions.report.index', ['type' => 'extension_request']))
        ->assertOk()->assertJsonPath('report.type_label', 'Extension Request')->assertJsonCount(1, 'report.data');
});
