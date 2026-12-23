<?php

use App\Models\Attachment;
use App\Models\Franchise;
use App\Models\FranchiseOwner;
use App\Models\Liner;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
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

test('payment generates a saved certificate and release updates the franchise document library', function () {
    $detailsUrl = protectedRecordRoute('transactions.certificate.details', $this->transaction);
    $updateUrl = protectedRecordRoute('transactions.certificate.update', $this->transaction);
    $previewUrl = protectedRecordRoute('transactions.certificate.preview', $this->transaction);

    $statusUrl = protectedRecordRoute('transactions.status.update', $this->transaction);
    $this->actingAs($this->reviewer)->getJson($detailsUrl)->assertNotFound();
    $this->patchJson($statusUrl, ['status' => 'released'])->assertUnprocessable();
    $this->patchJson($statusUrl, ['status' => 'for_payment'])->assertOk();
    $this->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('details.ttfo_number', 'OLD-418')
        ->assertJsonPath('details.date_issued', '2026-04-02')
        ->assertJsonPath('has_certificate', false)
        ->assertJsonPath('details_complete', false);
    $this->get($previewUrl)->assertNotFound();

    $this->patchJson($updateUrl, $this->details)->assertOk()->assertJsonPath('details.or_number', $this->details['or_number']);
    $this->getJson($detailsUrl)->assertOk()->assertJsonPath('has_certificate', true)->assertJsonPath('details.ttfo_number', 'NEW-418');
    $certificate = $this->transaction->attachments()->where('document_type', Attachment::GENERATED_CERTIFICATE)->sole();
    $pdf = Storage::disk('local')->get($certificate->path);
    expect($this->transaction->fresh()->status)->toBe('ready_to_release')
        ->and($this->franchise->fresh()->ttfo_number)->toBe('OLD-418');
    $this->assertDatabaseMissing('attachments', ['library_franchise_id' => $this->franchise->id]);
    expect($this->get($previewUrl)->assertOk()->assertHeader('Content-Type', 'application/pdf')->streamedContent())->toBe($pdf);
    $this->patchJson($updateUrl, $this->details)->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->patchJson($statusUrl, ['status' => 'released'])->assertOk();
    $this->assertDatabaseHas('attachments', [
        'library_franchise_id' => $this->franchise->id,
        'library_document_key' => 'original_franchise_certificate',
        'path' => $certificate->path,
    ]);
    expect($this->transaction->fresh()->status)->toBe('released')
        ->and($this->franchise->fresh()->ttfo_number)->toBe('NEW-418')
        ->and($pdf)->toStartWith('%PDF-')->toMatch('~/Type /Pages\s+/Kids \[[^\]]+\]\s+/Count 1~');
    preg_match('~/Filter /FlateDecode\s+/Length (\d+)>>\s+stream\r?\n~', $pdf, $stream, PREG_OFFSET_CAPTURE);
    $page = gzuncompress(substr($pdf, $stream[0][1] + strlen($stream[0][0]), (int) $stream[1][0]));
    expect($page)->toContain('SC-3418', 'MARIA REYES', 'City Hall to San Juan', 'PLATE-418', 'NEW-418', 'APRIL 2, 2029', 'APRIL 3, 2026', 'No. 418-2026', '13331911');
});

test('certificate routes require permission and an eligible transaction and validate the form', function () {
    $detailsUrl = protectedRecordRoute('transactions.certificate.details', $this->transaction);
    $updateUrl = protectedRecordRoute('transactions.certificate.update', $this->transaction);
    $previewUrl = protectedRecordRoute('transactions.certificate.preview', $this->transaction);

    $this->getJson($detailsUrl)->assertUnauthorized();
    $this->actingAs(transactionReviewer())->getJson($detailsUrl)->assertForbidden();
    $this->patchJson($updateUrl, $this->details)->assertForbidden();
    $this->get($previewUrl)->assertForbidden();

    $this->transaction->update(['status' => 'for_payment']);
    $this->actingAs($this->reviewer)->patchJson($updateUrl, [
        ...$this->details,
        'expiration_date' => '2025-04-02',
        'entered_and_controlled_date' => '2026-04-01',
        'or_number' => '',
    ])->assertUnprocessable()->assertJsonValidationErrors(['expiration_date', 'entered_and_controlled_date']);
    expect($this->transaction->fresh()->certificate_details)->toBeNull();

    $this->transaction->update(['status' => 'ready_to_endorse']);
    $this->getJson($detailsUrl)->assertNotFound();
    $this->patchJson($updateUrl, $this->details)->assertNotFound();
    $this->get($previewUrl)->assertNotFound();
});

test('complete saved details generate a certificate with the filed transferee and replacement unit', function () {
    $this->transaction->update([
        'transaction_type' => 'transfer_substitution',
        'status' => 'for_payment',
        'transfer_details' => [
            'new_owner' => ['first_name' => 'Juan', 'last_name' => 'Santos', 'address' => 'Taft, Surigao City'],
            'liner' => ['route' => 'City Hall to Taft'],
        ],
        'substitution_details' => [
            'new_vehicle' => ['make_type' => 'Yamaha', 'plate_number' => 'UPDATED-418'],
        ],
    ]);

    $this->transaction->forceFill(['certificate_details' => $this->details])->save();
    $this->actingAs($this->reviewer)->getJson(protectedRecordRoute('transactions.certificate.details', $this->transaction))
        ->assertOk()->assertJsonPath('details_complete', true)->assertJsonPath('has_certificate', false);
    $this->patchJson(protectedRecordRoute('transactions.certificate.update', $this->transaction), [])->assertOk();

    $franchise = $this->transaction->fresh()->certificate_details['franchise'];
    expect($franchise['name'])->toBe('Juan Santos')
        ->and($franchise['address'])->toBe('Taft, Surigao City')
        ->and($franchise['route'])->toBe('City Hall to Taft')
        ->and($franchise['vehicle']['plate_number'])->toBe('UPDATED-418');
});

test('a legacy approved transaction can save its missing certificate and keep its recorded status', function () {
    $this->transaction->forceFill(['status' => 'approved', 'approval_details' => $this->details])->save();
    $detailsUrl = protectedRecordRoute('transactions.certificate.details', $this->transaction);
    $this->actingAs($this->reviewer)->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('can_generate', true)->assertJsonPath('details_complete', true);

    $this->patchJson(protectedRecordRoute('transactions.certificate.update', $this->transaction), [])->assertOk();
    $this->getJson($detailsUrl)->assertOk()->assertJsonPath('can_generate', false)
        ->assertJsonPath('has_certificate', true);
    expect($this->transaction->fresh()->status)->toBe('approved');
});
