<?php

use App\Models\Franchise;
use App\Models\FranchiseOwner;
use App\Models\Liner;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->reviewer = transactionReviewer();
    $this->reviewer->givePermissionTo(
        Permission::findOrCreate('view franchise', 'web'),
        Permission::findOrCreate('view owners', 'web'),
    );
    $this->franchise = Franchise::create([
        'franchise_number' => 'SC-3418',
        'ttfo_number' => 'OLD-418',
        'date_issued' => '2023-04-01',
        'expiration_date' => '2026-04-01',
    ]);
    $this->franchise->liner()->associate(Liner::create(['name' => 'City Liner', 'route' => 'City Hall to San Juan']))->save();
    $owner = FranchiseOwner::create(['first_name' => 'Maria', 'last_name' => 'Reyes', 'address' => 'San Juan, Surigao City']);
    $this->franchise->ownerships()->create(['franchise_owner_id' => $owner->id, 'started_at' => '2023-04-01']);
    $vehicle = Vehicle::create(['make_type' => 'Honda', 'motor_number' => 'ENGINE-418', 'chassis_number' => 'CHASSIS-418', 'plate_number' => 'PLATE-418']);
    $this->franchise->vehicleAssignments()->create(['vehicle_id' => $vehicle->id, 'started_at' => '2023-04-01']);
    $this->transaction = $this->franchise->transactions()->create([
        'transaction_type' => 'renewal',
        'status' => 'endorsed',
        'date_filed' => '2026-04-01',
        'certificate_issue_date' => '2026-04-02',
    ]);
    $this->details = [
        'ttfo_number' => 'NEW-418',
        'date_issued' => '2026-04-02',
        'expiration_date' => '2029-04-02',
        'sp_resolution_number' => 'No. 418-2026',
        'sp_resolution_approved_date' => '2026-04-02',
        'entered_and_controlled_date' => '2026-04-03',
        'or_number' => '13331911 (3,000.00)',
    ];
});

test('an endorsed transaction can save, preview, and correct its own franchise certificate', function () {
    $detailsUrl = protectedRecordRoute('transactions.certificate.details', $this->transaction);
    $updateUrl = protectedRecordRoute('transactions.certificate.update', $this->transaction);
    $previewUrl = protectedRecordRoute('transactions.certificate.preview', $this->transaction);

    $this->actingAs($this->reviewer)->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('details.ttfo_number', 'OLD-418')
        ->assertJsonPath('details.date_issued', '2026-04-02')
        ->assertJsonPath('has_certificate', false);
    $this->get($previewUrl)->assertNotFound();

    $this->patchJson($updateUrl, $this->details)->assertOk()->assertJsonPath('details.or_number', $this->details['or_number']);
    $this->getJson($detailsUrl)->assertOk()->assertJsonPath('has_certificate', true)->assertJsonPath('details.ttfo_number', 'NEW-418');
    expect($this->transaction->fresh()->status)->toBe('endorsed')
        ->and($this->franchise->fresh()->ttfo_number)->toBe('OLD-418');

    $this->getJson(protectedRecordRoute('transactions.show', $this->transaction))->assertOk()
        ->assertJsonPath('certificate_approval_defaults.ttfo_number', 'NEW-418');
    $approval = Arr::except($this->details, 'or_number');
    $approval['ttfo_number'] = 'FINAL-418';
    $this->patchJson(protectedRecordRoute('transactions.approve', $this->transaction), $approval)->assertOk();
    $this->getJson($detailsUrl)->assertOk()->assertJsonPath('details.ttfo_number', 'FINAL-418');

    $this->details['ttfo_number'] = 'FINAL-418';
    $this->details['or_number'] = '13331912';
    $this->patchJson($updateUrl, $this->details)->assertOk();
    $this->getJson($detailsUrl)->assertOk()->assertJsonPath('details.or_number', '13331912');

    $pdf = $this->get($previewUrl)->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
    expect($pdf)->toStartWith('%PDF-')->toMatch('~/Type /Pages\s+/Kids \[[^\]]+\]\s+/Count 1~');
    preg_match('~/Filter /FlateDecode\s+/Length (\d+)>>\s+stream\r?\n~', $pdf, $stream, PREG_OFFSET_CAPTURE);
    $page = gzuncompress(substr($pdf, $stream[0][1] + strlen($stream[0][0]), (int) $stream[1][0]));
    expect($page)->toContain('SC-3418', 'MARIA REYES', 'City Hall to San Juan', 'PLATE-418', 'FINAL-418', 'APRIL 2, 2029', 'APRIL 3, 2026', 'No. 418-2026', '13331912')
        ->not->toContain('13331911');
});

test('certificate routes require permission and an eligible transaction and validate the form', function () {
    $detailsUrl = protectedRecordRoute('transactions.certificate.details', $this->transaction);
    $updateUrl = protectedRecordRoute('transactions.certificate.update', $this->transaction);
    $previewUrl = protectedRecordRoute('transactions.certificate.preview', $this->transaction);

    $this->getJson($detailsUrl)->assertUnauthorized();
    $this->actingAs(transactionReviewer())->getJson($detailsUrl)->assertForbidden();
    $this->patchJson($updateUrl, $this->details)->assertForbidden();
    $this->get($previewUrl)->assertForbidden();

    $this->actingAs($this->reviewer)->patchJson($updateUrl, [
        ...$this->details,
        'expiration_date' => '2025-04-02',
        'entered_and_controlled_date' => '2026-04-01',
        'or_number' => '',
    ])->assertUnprocessable()->assertJsonValidationErrors(['expiration_date', 'entered_and_controlled_date', 'or_number']);
    expect($this->transaction->fresh()->certificate_details)->toBeNull();

    $this->transaction->update(['status' => 'ready_to_endorse']);
    $this->getJson($detailsUrl)->assertNotFound();
    $this->patchJson($updateUrl, $this->details)->assertNotFound();
    $this->get($previewUrl)->assertNotFound();
});

test('a certificate prepared before final approval uses the filed transferee and replacement unit', function () {
    $this->transaction->update([
        'transaction_type' => 'transfer_substitution',
        'transfer_details' => [
            'new_owner' => ['first_name' => 'Juan', 'last_name' => 'Santos', 'address' => 'Taft, Surigao City'],
            'liner' => ['route' => 'City Hall to Taft'],
        ],
        'substitution_details' => [
            'new_vehicle' => ['make_type' => 'Yamaha', 'plate_number' => 'UPDATED-418'],
        ],
    ]);

    $this->actingAs($this->reviewer)->patchJson(
        protectedRecordRoute('transactions.certificate.update', $this->transaction),
        $this->details,
    )->assertOk();

    $franchise = $this->transaction->fresh()->certificate_details['franchise'];
    expect($franchise['name'])->toBe('Juan Santos')
        ->and($franchise['address'])->toBe('Taft, Surigao City')
        ->and($franchise['route'])->toBe('City Hall to Taft')
        ->and($franchise['vehicle']['plate_number'])->toBe('UPDATED-418');
});
