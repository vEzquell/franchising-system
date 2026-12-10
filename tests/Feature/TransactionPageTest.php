<?php

use App\Models\Franchise;
use App\Models\FranchiseOwner;
use App\Models\FranchiseTransaction;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Admin\FranchiseTransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->staff = User::create(['name' => 'Transaction Staff', 'username' => 'tx-page', 'password' => 'password']);
    $this->staff->givePermissionTo(Permission::create(['name' => 'view transactions', 'guard_name' => 'web']));
});

test('standalone transaction page lists and filters franchise transactions', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-0001']);
    foreach (range(1, 12) as $index) {
        $franchise->transactions()->create(['transaction_type' => 'renewal', 'date_filed' => today()]);
    }
    $other = Franchise::create(['franchise_number' => 'SC-0002']);
    $other->transactions()->create(['transaction_type' => 'application', 'status' => 'approved', 'date_filed' => today()]);
    $this->actingAs($this->staff)->get(route('transactions.index'))->assertInertia(fn (Assert $page) => $page->component('Admin/Transactions/Index')->has('transactions.data', 10)->where('transactions.total', 13));
    $this->getJson(route('transactions.index', ['search' => 'SC-0001', 'status' => 'pending', 'page' => 2]))->assertOk()->assertJsonPath('transactions.total', 12)->assertJsonCount(2, 'transactions.data');
    $this->getJson(route('transactions.index', ['status' => 'approved']))->assertOk()->assertJsonPath('transactions.total', 1)->assertJsonPath('transactions.data.0.franchise.franchise_number', 'SC-0002');
});

test('transaction details show the franchise TTFO number and vehicle assigned on the filing date', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-VEHICLE-DETAILS', 'ttfo_number' => '24-0214']);
    $filingVehicle = Vehicle::create([
        'make_type' => 'Honda',
        'plate_number' => 'OLD-123',
        'mv_file_no' => '000001501',
        'motor_number' => 'MOTOR-01',
        'chassis_number' => 'CHASSIS-01',
    ]);
    $currentVehicle = Vehicle::create(['make_type' => 'Yamaha', 'plate_number' => 'NEW-123']);
    $franchise->vehicleAssignments()->create([
        'vehicle_id' => $filingVehicle->id, 'started_at' => today()->subMonth(), 'ended_at' => today()->subDay(),
    ]);
    $franchise->vehicleAssignments()->create([
        'vehicle_id' => $currentVehicle->id, 'started_at' => today()->subDay(),
    ]);
    $transaction = $franchise->transactions()->create(['transaction_type' => 'renewal', 'date_filed' => today()->subDays(3)]);

    $this->actingAs($this->staff)->getJson(protectedRecordRoute('transactions.show', $transaction))->assertOk()
        ->assertJsonPath('transaction.franchise.ttfo_number', '24-0214')
        ->assertJsonPath('transaction.filing_vehicle.id', referenceMatches($filingVehicle))
        ->assertJsonPath('transaction.filing_vehicle.plate_number', 'OLD-123')
        ->assertJsonPath('transaction.filing_vehicle.mv_file_no', '000001501')
        ->assertJsonPath('transaction.filing_vehicle.motor_number', 'MOTOR-01')
        ->assertJsonPath('transaction.filing_vehicle.chassis_number', 'CHASSIS-01')
        ->assertJsonMissingPath('transaction.filing_vehicle_id');
});

test('transaction reports split each type into stable batches of 50 and export only the selected batch', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-0004', 'ttfo_number' => '00-0790']);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'middle_name' => 'M', 'last_name' => 'Cruz', 'suffix' => 'Jr.. ']);
    $franchise->ownerships()->create(['franchise_owner_id' => $owner->id, 'started_at' => '2025-01-01', 'ended_at' => '2026-12-20']);
    $vehicle = Vehicle::create(['make_type' => 'Yamaha', 'plate_number' => '139ZGL', 'mv_file_no' => '00100000350229']);
    $franchise->vehicleAssignments()->create(['vehicle_id' => $vehicle->id, 'started_at' => '2025-01-01', 'ended_at' => '2026-12-20']);

    $file = function (string $timestamp, string $type = 'renewal', string $status = 'pending', string $remarks = '=2+2') use ($franchise): FranchiseTransaction {
        app(FranchiseTransactionService::class)->file($franchise->id, [[
            'transaction_type' => $type,
            'remarks' => $remarks,
        ]], $this->staff);
        $transaction = $franchise->transactions()->latest('id')->firstOrFail();
        $transaction->forceFill(['date_filed' => '2026-12-01', 'status' => $status, 'created_at' => $timestamp])->save();

        return $transaction;
    };
    $first = $file('2026-11-01 10:00:00', status: 'approved', remarks: 'Previous batch');
    $recordedVehicle = Vehicle::create(['make_type' => 'Honda', 'plate_number' => '139ABC', 'mv_file_no' => '000005']);
    $first->vehicleDetails()->create(['vehicle_id' => $recordedVehicle->id, 'vehicle_details' => ['plate_number' => '139OLD']]);
    $file('2026-11-01 11:00:00', 'application', 'approved', 'Other type');
    foreach (range(2, 50) as $index) {
        $file('2026-11-02 10:00:00', remarks: "Renewal $index");
    }
    $approved = $file('2026-12-02 01:00:00', status: 'approved');
    $last = $file('2026-12-02 02:00:00', remarks: 'Last pending renewal');
    $filters = ['type' => 'renewal'];

    $this->getJson(route('transactions.report.index', $filters))->assertUnauthorized();
    $this->actingAs($this->staff)->getJson(route('transactions.report.index', $filters))->assertOk()
        ->assertJsonPath('report.total', 52)
        ->assertJsonPath('report.last_page', 2)
        ->assertJsonCount(50, 'report.data')
        ->assertJsonPath('report.data.0.id', referenceMatches($first))
        ->assertJsonPath('report.data.0.name', 'Ana M. Cruz Jr.')
        ->assertJsonPath('report.data.0.sc_number', 'SC-0004')
        ->assertJsonPath('report.data.0.ttfo_number', '00-0790')
        ->assertJsonPath('report.data.0.mv_file_number', '000005')
        ->assertJsonPath('report.data.0.plate_number', '139OLD')
        ->assertJsonPath('report.data.1.mv_file_number', '00100000350229');
    $secondBatch = [...$filters, 'batch' => 2];
    $this->getJson(route('transactions.report.index', $secondBatch))->assertOk()
        ->assertJsonCount(2, 'report.data')
        ->assertJsonPath('report.data.0.id', referenceMatches($approved))
        ->assertJsonPath('report.data.1.id', referenceMatches($last));
    $approvedBatch = [...$secondBatch, 'status' => 'approved'];
    $this->getJson(route('transactions.report.index', $approvedBatch))->assertOk()
        ->assertJsonPath('report.last_page', 2)->assertJsonCount(1, 'report.data')
        ->assertJsonPath('report.data.0.id', referenceMatches($approved));
    $this->getJson(route('transactions.report.index', [...$filters, 'batch' => 0]))
        ->assertUnprocessable()->assertJsonValidationErrors('batch');
    $this->getJson(route('transactions.report.index', [...$filters, 'batch' => 3]))->assertNotFound();

    $excel = $this->get(route('transactions.report.export', ['format' => 'xlsx', ...$approvedBatch]))
        ->assertOk()->assertDownload('renewal-batch-2.xlsx');
    $path = $excel->baseResponse->getFile()->getPathname();
    try {
        $archive = new ZipArchive;
        expect($archive->open($path))->toBeTrue();
        $sheet = $archive->getFromName('xl/worksheets/sheet1.xml');
        $archive->close();
        expect($sheet)->toContain('Ana M. Cruz Jr.', 'SC-0004', '00-0790', '00100000350229', '139ZGL', '=2+2')
            ->not->toContain('<f>', 'Previous batch', 'Other type', 'Last pending renewal');
        expect(substr_count($sheet, '<row>'))->toBe(2);
    } finally {
        unlink($path);
    }

    $pdf = $this->get(route('transactions.report.export', ['format' => 'pdf', ...$secondBatch]))
        ->assertOk()->assertDownload('renewal-batch-2.pdf')->assertHeader('Content-Type', 'application/pdf')->getContent();
    expect($pdf)->toStartWith('%PDF');
    expect(preg_match('/<<\/Filter \/FlateDecode \/Length (\d+)>>\nstream\n/', $pdf, $stream, PREG_OFFSET_CAPTURE))->toBe(1);
    $page = gzuncompress(substr($pdf, $stream[0][1] + strlen($stream[0][0]), (int) $stream[1][0]));
    expect($page)->toContain('(Ana M. Cruz Jr.)', '(SC-0004)', '(00-0790)', '(00100000350229)', '(TTFO No.)', 'Batch 2 of 2', '(Last pending renewal)')
        ->not->toContain('Previous batch', 'Other type');
});

test('processors can submit a partial batch and later filings use the next batch', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-BATCH-SUBMIT']);
    $type = 'renewal';
    $filters = ['type' => $type, 'batch' => 1];
    $payload = ['franchise_id' => recordReference($franchise), 'filings' => [['transaction_type' => $type]]];
    $submitUrl = route('transactions.report.submit');

    $this->actingAs($this->staff)->postJson(route('transactions.file'), $payload)->assertCreated();
    $first = $franchise->transactions()->sole();
    $this->getJson(route('transactions.report.index', $filters))->assertOk()
        ->assertJsonPath('report.batch_status', 'open')->assertJsonPath('report.transaction_count', 1);
    $this->patchJson($submitUrl, [...$filters, 'transaction_count' => 1])->assertForbidden();

    $this->staff->givePermissionTo(Permission::create(['name' => 'process transactions', 'guard_name' => 'web']));
    $this->postJson(route('transactions.file'), $payload)->assertCreated();
    $this->patchJson($submitUrl, [...$filters, 'transaction_count' => 1])
        ->assertUnprocessable()->assertJsonValidationErrors('transaction_count');
    $this->patchJson($submitUrl, [...$filters, 'batch' => 2, 'transaction_count' => 1])->assertNotFound();

    $this->patchJson($submitUrl, [...$filters, 'transaction_count' => 2])->assertOk();
    $submitted = $this->getJson(route('transactions.report.index', $filters))->assertOk()
        ->assertJsonPath('report.batch_status', 'submitted')
        ->assertJsonPath('report.submitted_by', $this->staff->name)
        ->assertJsonPath('report.data.0.id', referenceMatches($first))
        ->assertJsonCount(2, 'report.data')->json('report.submitted_at');
    expect($submitted)->not->toBeNull();
    expect($franchise->transactions()->pluck('status')->all())->toBe(['pending', 'pending']);

    $this->travel(1)->minutes();
    $this->patchJson($submitUrl, [...$filters, 'transaction_count' => 2])->assertOk();
    $this->postJson(route('transactions.file'), $payload)->assertCreated();

    $this->getJson(route('transactions.report.index', $filters))->assertOk()
        ->assertJsonPath('report.submitted_at', $submitted)
        ->assertJsonPath('report.last_page', 2)
        ->assertJsonCount(2, 'report.data');
    $this->getJson(route('transactions.report.index', [...$filters, 'batch' => 2]))->assertOk()
        ->assertJsonPath('report.batch_status', 'open')
        ->assertJsonPath('report.data.0.id', referenceMatches($franchise->transactions()->latest('id')->firstOrFail()))
        ->assertJsonCount(1, 'report.data');
});

test('report fields are stored per filing and only processors can correct earlier transactions', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-0042', 'ttfo_number' => '00-17']);
    $data = [
        'franchise_id' => recordReference($franchise),
        'filings' => [
            ['transaction_type' => 'renewal', 'remarks' => 'Extension of MTOP Validity'],
            ['transaction_type' => 'application'],
        ],
    ];
    $this->actingAs($this->staff)->postJson(route('transactions.file'), $data)->assertCreated()->assertJsonPath('count', 2);
    $renewal = $franchise->transactions()->where('transaction_type', 'renewal')->sole();
    expect($renewal->remarks)->toBe('Extension of MTOP Validity');
    expect($franchise->transactions()->where('transaction_type', 'application')->sole()->remarks)->toBeNull();

    $url = protectedRecordRoute('transactions.report-fields.update', $renewal);
    $this->patchJson($url, ['remarks' => 'Corrected'])->assertForbidden();
    $this->staff->givePermissionTo(Permission::create(['name' => 'process transactions', 'guard_name' => 'web']));
    $this->patchJson($url, ['remarks' => str_repeat('1', 5001)])->assertUnprocessable()->assertJsonValidationErrors('remarks');
    $this->patchJson($url, ['ttfo_number' => '00-22', 'mv_file_number' => '000018', 'remarks' => null, 'status' => 'approved'])->assertOk()
        ->assertJsonMissingPath('fields.ttfo_number')->assertJsonMissingPath('fields.mv_file_number')->assertJsonPath('fields.remarks', null);
    expect($franchise->fresh()->ttfo_number)->toBe('00-17');
    expect($renewal->fresh()->status)->toBe('pending');
});

test('searching franchise dropdown and opening options never saves a transaction', function () {
    foreach (range(1, 25) as $index) {
        Franchise::create(['franchise_number' => sprintf('SC-%04d', $index)]);
    }
    $franchise = Franchise::where('franchise_number', 'SC-0023')->firstOrFail();
    $this->staff->givePermissionTo(Permission::create(['name' => 'view franchise', 'guard_name' => 'web']));
    $this->actingAs($this->staff)->getJson(route('transactions.franchises'))->assertOk()->assertJsonCount(20, 'franchises');
    $this->getJson(route('transactions.franchises', ['search' => '0023']))->assertOk()->assertJsonCount(1, 'franchises')->assertJsonPath('franchises.0.id', referenceMatches($franchise));
    $shortcut = $this->getJson(route('franchise.index', ['search' => 'SC-0023']))
        ->assertOk()->json('franchises.data.0.transaction_reference');
    $this->getJson(route('transactions.franchises', ['id' => $shortcut]))->assertOk()->assertJsonPath('franchises.0.franchise_number', 'SC-0023');
    $this->getJson(protectedRecordRoute('transactions.options', $franchise))->assertOk();
    $this->assertDatabaseCount('franchise_transactions', 0);
});

test('final standalone submission validates the franchise and all detail fields', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-0001']);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $franchise->ownerships()->create(['franchise_owner_id' => $owner->id, 'started_at' => today()->subYear()]);
    $data = ['transaction_type' => 'renewal', 'franchise_id' => recordReference($franchise)];
    $this->actingAs($this->staff)->postJson(route('transactions.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('details');
    $this->assertDatabaseCount('franchise_transactions', 0);
    $vehicle = Vehicle::create(['make_type' => 'Motorcycle', 'plate_number' => 'PAGE-001']);
    $franchise->vehicleAssignments()->create(['vehicle_id' => $vehicle->id, 'started_at' => today()->subYear()]);
    $data['vehicle'] = ['mode' => 'existing', 'id' => recordReference($vehicle)];
    $data['details'] = ['franchise_owner_id' => recordReference($owner), 'renewal_date' => '2026-11-17', 'previous_expiration_date' => '2026-11-17', 'new_expiration_date' => '2027-11-17'];
    $this->postJson(route('transactions.store'), [...$data, 'franchise_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('franchise_id');
    $this->postJson(route('transactions.store'), [...$data, 'created_by' => 999999])->assertCreated();
    $transaction = $franchise->transactions()->sole();
    expect($transaction->status)->toBe('pending')
        ->and($transaction->renewal->franchise_owner_id)->toBe($owner->id)
        ->and($transaction->created_by)->toBe($this->staff->id);
    $this->getJson(protectedRecordRoute('transactions.show', $transaction))->assertOk()
        ->assertJsonPath('transaction.creator.name', $this->staff->name)
        ->assertJsonPath('transaction.processor', null)
        ->assertJsonPath('transaction.approver', null);
});

test('a renewal requires two separate approvals from staff other than the filer', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-0001', 'expiration_date' => '2026-11-17']);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $transaction = $franchise->transactions()->create([
        'transaction_type' => 'renewal', 'date_filed' => today(), 'certificate_issue_date' => '2026-11-18',
        'created_by' => $this->staff->id,
    ]);
    $transaction->renewal()->create([
        'franchise_owner_id' => $owner->id, 'renewal_date' => '2026-11-18',
        'previous_expiration_date' => '2026-11-17', 'new_expiration_date' => '2027-11-17',
    ]);
    $url = protectedRecordRoute('transactions.status.update', $transaction);
    $detailsUrl = protectedRecordRoute('transactions.show', $transaction);

    $this->actingAs($this->staff)->patchJson($url, ['status' => 'approved'])->assertForbidden();
    $processPermission = Permission::create(['name' => 'process transactions', 'guard_name' => 'web']);
    $this->staff->givePermissionTo($processPermission);
    $firstReviewer = transactionReviewer();
    $approver = transactionReviewer();

    foreach (['approved', 'rejected'] as $decision) {
        $this->patchJson($url, ['status' => $decision])->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    $this->patchJson($url, ['status' => 'under_review'])->assertOk();
    $this->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('transaction.processor.name', $this->staff->name)
        ->assertJsonPath('transaction.approver', null);
    $this->actingAs($firstReviewer)->patchJson($url, ['status' => 'approved'])->assertOk()
        ->assertJsonPath('message', 'First approval recorded. Awaiting a second staff reviewer.');
    $this->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('transaction.status', 'under_review')
        ->assertJsonPath('transaction.first_approver.id', referenceMatches($firstReviewer))
        ->assertJsonPath('transaction.approved_at', null)
        ->assertJsonPath('next_statuses', ['cancelled']);
    expect($franchise->fresh()->date_issued)->toBeNull();
    foreach (['approved', 'rejected'] as $decision) {
        $this->patchJson($url, ['status' => $decision])->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    $this->actingAs($approver)->patchJson($url, ['status' => 'approved'])->assertOk();
    $this->patchJson($url, ['status' => 'cancelled'])->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('transaction.creator.name', $this->staff->name)
        ->assertJsonPath('transaction.processor.name', $this->staff->name)
        ->assertJsonPath('transaction.approver.name', $approver->name);
    $this->getJson(route('transactions.index', ['status' => 'approved']))->assertOk()
        ->assertJsonPath('transactions.data.0.creator.name', $this->staff->name)
        ->assertJsonPath('transactions.data.0.approver.name', $approver->name);

    $transaction->refresh();
    expect($transaction->status)->toBe('approved')
        ->and($transaction->processed_by)->toBe($this->staff->id)
        ->and($transaction->first_approved_by)->toBe($firstReviewer->id)
        ->and($transaction->first_approved_at)->not->toBeNull()
        ->and($transaction->approved_by)->toBe($approver->id)
        ->and($transaction->approved_at)->not->toBeNull();
    $franchise->refresh();
    expect($franchise->date_issued->toDateString())->toBe('2026-11-18')
        ->and($franchise->expiration_date->toDateString())->toBe('2027-11-17');
});

test('an independent reviewer can reject a transaction after its first approval', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-REJECT-0001']);
    $transaction = $franchise->transactions()->create([
        'transaction_type' => 'sticker',
        'created_by' => $this->staff->id,
        'date_filed' => today(),
    ]);
    $url = protectedRecordRoute('transactions.status.update', $transaction);
    $firstReviewer = transactionReviewer();
    $secondReviewer = transactionReviewer();

    $this->actingAs($firstReviewer)->patchJson($url, ['status' => 'approved'])->assertOk();
    $this->actingAs($secondReviewer)->patchJson($url, ['status' => 'rejected', 'reason' => 'Please correct the remarks.'])->assertOk();

    $transaction->refresh();
    expect($transaction->status)->toBe('rejected')
        ->and($transaction->first_approved_by)->toBe($firstReviewer->id)
        ->and($transaction->processed_by)->toBe($secondReviewer->id)
        ->and($transaction->approved_at)->toBeNull();
    $this->assertDatabaseCount('franchise_stickers', 0);
});

test('a returned filing tells its filer which scan to replace and starts review again', function () {
    Storage::fake('local');
    $franchise = Franchise::create(['franchise_number' => 'SC-CORRECTIONS']);
    $this->actingAs($this->staff)->post(route('transactions.file'), [
        'franchise_id' => recordReference($franchise),
        'filings' => [
            ['transaction_type' => 'renewal', 'attachments' => [
                ['document_name' => 'Franchise Certificate', 'file' => UploadedFile::fake()->create('blurred.pdf', 10, 'application/pdf')],
                ['document_name' => 'OR CR', 'file' => UploadedFile::fake()->create('or-cr.pdf', 10, 'application/pdf')],
            ]],
            ['transaction_type' => 'amendment', 'attachments' => [
                ['document_name' => 'Clearance', 'file' => UploadedFile::fake()->create('clearance.pdf', 10, 'application/pdf')],
            ]],
        ],
    ], ['Accept' => 'application/json'])->assertCreated();

    $transaction = $franchise->transactions()->where('transaction_type', 'renewal')->sole();
    $certificate = $transaction->attachments()->where('document_name', 'Franchise Certificate')->sole();
    $orCr = $transaction->attachments()->where('document_name', 'OR CR')->sole();
    $foreignAttachment = $franchise->transactions()->where('transaction_type', 'amendment')->sole()->attachments()->sole();
    $statusUrl = protectedRecordRoute('transactions.status.update', $transaction);
    $detailsUrl = protectedRecordRoute('transactions.show', $transaction);
    $resubmitUrl = protectedRecordRoute('transactions.corrections.resubmit', $transaction);
    $correctionsUrl = route('transactions.index', ['corrections' => 1]);
    $firstReviewer = transactionReviewer();
    $reviewer = transactionReviewer();
    $reason = 'The franchise certificate is blurry. Please scan it again.';

    $this->actingAs($firstReviewer)->patchJson($statusUrl, ['status' => 'approved'])->assertOk();
    $this->actingAs($reviewer)->patchJson($statusUrl, ['status' => 'rejected'])
        ->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->patchJson($statusUrl, [
        'status' => 'rejected',
        'reason' => $reason,
        'flagged_attachments' => [recordReference($foreignAttachment)],
    ])->assertUnprocessable()->assertJsonValidationErrors('flagged_attachments');
    $this->patchJson($statusUrl, [
        'status' => 'rejected',
        'reason' => $reason,
        'flagged_attachments' => [recordReference($certificate)],
    ])->assertOk();

    $this->getJson($correctionsUrl)->assertOk()
        ->assertJsonPath('myCorrectionsCount', 0)->assertJsonPath('transactions.total', 0);
    $details = $this->actingAs($this->staff)->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('can_resubmit_correction', true)
        ->assertJsonPath('correction.open', true)
        ->assertJsonPath('correction.reason', $reason)
        ->assertJsonPath('correction.reviewer', $reviewer->name)
        ->assertJsonPath('correction.flagged_attachments.0', referenceMatches($certificate));

    $this->getJson($correctionsUrl)->assertOk()
        ->assertJsonPath('myCorrectionsCount', 1)
        ->assertJsonPath('transactions.total', 1)
        ->assertJsonPath('transactions.data.0.needs_correction', true);

    $payload = ['correction_id' => $details->json('correction.id'), 'remarks' => 'Scanned again'];
    $this->actingAs($reviewer)->postJson($resubmitUrl, $payload)->assertForbidden();
    $this->actingAs($this->staff)->postJson($resubmitUrl, $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('attachments');

    $this->post($resubmitUrl, $payload + ['attachments' => [
        ['id' => recordReference($orCr), 'file' => UploadedFile::fake()->create('wrong.pdf', 8, 'application/pdf')],
    ]], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('attachments');

    $this->post($resubmitUrl, $payload + ['attachments' => [
        ['id' => $details->json('correction.flagged_attachments.0'), 'file' => UploadedFile::fake()->create('clear.pdf', 8, 'application/pdf')],
    ]], ['Accept' => 'application/json'])->assertOk();

    $transaction->refresh();
    expect($transaction->status)->toBe('pending')
        ->and($transaction->first_approved_by)->toBeNull()
        ->and($transaction->first_approved_at)->toBeNull()
        ->and($transaction->processed_by)->toBeNull()
        ->and($transaction->remarks)->toBe('Scanned again');
    $replacement = $certificate->fresh();
    expect($replacement->original_name)->toBe('clear.pdf')
        ->and($replacement->document_name)->toBe('Franchise Certificate')
        ->and($orCr->fresh()->path)->toBe($orCr->path);
    Storage::disk('local')->assertExists([$replacement->path, $orCr->path]);
    $this->getJson($correctionsUrl)->assertOk()->assertJsonPath('myCorrectionsCount', 0);
    $this->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('can_resubmit_correction', false)
        ->assertJsonPath('correction.open', false)
        ->assertJsonPath('correction.reviewer', $reviewer->name);
    $this->postJson($resubmitUrl, $payload)->assertUnprocessable()->assertJsonValidationErrors('correction_id');
    $this->actingAs($firstReviewer)->patchJson($statusUrl, ['status' => 'approved'])->assertOk();
    expect($transaction->fresh()->status)->toBe('under_review');
});

test('multiple transaction types can be filed with named or missing attachments', function () {
    Storage::fake('local');
    $this->staff->givePermissionTo(Permission::create(['name' => 'process transactions', 'guard_name' => 'web']));
    $franchise = Franchise::create(['franchise_number' => 'F-FILING', 'date_issued' => today()->subYear(), 'expiration_date' => today()]);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $ownership = $owner->ownerships()->create(['franchise_id' => $franchise->id, 'started_at' => today()->subYear()]);
    $this->actingAs($this->staff);
    $franchiseReference = $this->getJson(route('transactions.franchises', ['search' => 'F-FILING']))
        ->assertOk()->json('franchises.0.id');

    $this->post(route('transactions.file'), ['franchise_id' => $franchiseReference, 'filings' => [
        ['transaction_type' => 'renewal', 'attachments' => [['document_name' => 'NBI Clearance', 'file' => UploadedFile::fake()->create('nbi.pdf', 10, 'application/pdf')]]],
        ['transaction_type' => 'amendment', 'attachments' => [['document_name' => 'Barangay Clearance', 'file' => UploadedFile::fake()->create('barangay.pdf', 10, 'application/pdf')]]],
        ['transaction_type' => 'application'],
    ]], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('count', 3);

    $transactions = $franchise->transactions()->get()->keyBy('transaction_type');
    expect($transactions)->toHaveCount(3);
    expect($transactions['application']->attachments()->count())->toBe(0);
    foreach ($transactions as $transaction) {
        expect($transaction->status)->toBe('pending')
            ->and($transaction->created_by)->toBe($this->staff->id)
            ->and($transaction->requirements_only)->toBeTrue();
    }
    foreach (['renewal' => 'NBI Clearance', 'amendment' => 'Barangay Clearance'] as $type => $documentName) {
        $attachment = $transactions[$type]->attachments()->sole();
        expect($attachment->document_name)->toBe($documentName)
            ->and($attachment->franchise_ownership_id)->toBeNull();
        Storage::disk('local')->assertExists($attachment->path);
        $this->get(protectedRecordRoute('transactions.attachments.download', [$transactions[$type], $attachment]))->assertDownload();
    }
    $this->assertDatabaseCount('franchise_renewals', 0);
    $this->assertDatabaseCount('franchise_amendments', 0);
    expect($ownership->attachments()->count())->toBe(0);
    $renewalFiling = $transactions['renewal'];
    $statusUrl = protectedRecordRoute('transactions.status.update', $renewalFiling);
    $detailsUrl = protectedRecordRoute('transactions.show', $renewalFiling);
    $this->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('next_statuses', ['under_review', 'cancelled']);
    $this->patchJson($statusUrl, ['status' => 'under_review'])->assertOk();

    $superadmin = User::create(['name' => 'Superadmin', 'username' => 'tx-superadmin', 'password' => 'password']);
    $superadmin->assignRole(Role::create(['name' => 'superadmin', 'guard_name' => 'web']));
    $this->actingAs($superadmin)->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('next_statuses', ['approved', 'rejected', 'cancelled']);
    approveTransaction($this, $renewalFiling, $superadmin);
    $this->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('transaction.status', 'approved')
        ->assertJsonPath('transaction.processor.id', referenceMatches($this->staff))
        ->assertJsonPath('transaction.approver.id', referenceMatches($superadmin))
        ->assertJsonPath('next_statuses', []);
    expect($renewalFiling->fresh()->approved_at)->not->toBeNull();
    $renewalAttachment = $renewalFiling->attachments()->sole();
    expect($renewalAttachment->franchise_ownership_id)->toBe($ownership->id)
        ->and($ownership->attachments()->sole()->id)->toBe($renewalAttachment->id)
        ->and($transactions['amendment']->attachments()->sole()->franchise_ownership_id)->toBeNull();
    $this->get(protectedRecordRoute('ownerships.attachments.download', [$ownership, $renewalAttachment]))->assertDownload('nbi.pdf');
    $franchise->refresh();
    expect($franchise->date_issued->toDateString())->toBe(today()->subYear()->toDateString())
        ->and($franchise->expiration_date->toDateString())->toBe(today()->toDateString());
});

test('a transaction filing with attachments needs an identifiable owner before approval', function () {
    Storage::fake('local');
    $this->staff->givePermissionTo(Permission::create(['name' => 'process transactions', 'guard_name' => 'web']));
    $franchise = Franchise::create(['franchise_number' => 'F-NO-OWNER']);
    $this->actingAs($this->staff)->post(route('transactions.file'), ['franchise_id' => recordReference($franchise), 'filings' => [
        ['transaction_type' => 'renewal', 'attachments' => [
            ['document_name' => 'Clearance', 'file' => UploadedFile::fake()->create('clearance.pdf', 10, 'application/pdf')],
        ]],
    ]], ['Accept' => 'application/json'])->assertCreated();

    $transaction = $franchise->transactions()->sole();
    $url = protectedRecordRoute('transactions.status.update', $transaction);
    $this->actingAs(transactionReviewer())->patchJson($url, ['status' => 'approved'])->assertOk();
    $this->actingAs(transactionReviewer())->patchJson($url, ['status' => 'approved'])
        ->assertUnprocessable()->assertJsonValidationErrors('status');
    expect($transaction->fresh()->status)->toBe('under_review')
        ->and($transaction->attachments()->sole()->franchise_ownership_id)->toBeNull();
});

test('a filing is rejected atomically when an attachment has no document name', function () {
    Storage::fake('local');
    $franchise = Franchise::create(['franchise_number' => 'F-FILING']);
    $this->actingAs($this->staff);

    $renewal = fn (): array => ['transaction_type' => 'renewal', 'attachments' => [
        ['document_name' => 'NBI Clearance', 'file' => UploadedFile::fake()->create('nbi.pdf', 10, 'application/pdf')],
    ]];
    $payload = ['franchise_id' => recordReference($franchise), 'filings' => [$renewal(), ['transaction_type' => 'amendment', 'attachments' => [
        ['file' => UploadedFile::fake()->create('id.pdf', 10, 'application/pdf')],
    ]]]];
    $this->post(route('transactions.file'), $payload, ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('filings.1.attachments.0.document_name');

    $this->assertDatabaseCount('franchise_transactions', 0);
    $this->assertDatabaseCount('attachments', 0);
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

test('a filing accepts a full combined checklist and rejects too many scans', function () {
    Storage::fake('local');
    $franchise = Franchise::create(['franchise_number' => 'F-SCANNED-CHECKLIST']);
    $url = route('transactions.file');
    $filingWith = fn (int $count): array => [
        'franchise_id' => recordReference($franchise),
        'filings' => [[
            'transaction_type' => 'renewal_transfer',
            'attachments' => array_map(fn (int $index): array => [
                'document_name' => "Document {$index}",
                'file' => UploadedFile::fake()->create("scan-{$index}.pdf", 250, 'application/pdf'),
            ], range(1, $count)),
        ]],
    ];

    $this->actingAs($this->staff)->post($url, $filingWith(31), ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('filings.0.attachments');
    $this->assertDatabaseCount('franchise_transactions', 0);

    $this->post($url, $filingWith(23), ['Accept' => 'application/json'])->assertCreated();
    $attachments = $franchise->transactions()->sole()->attachments()->orderBy('id')->get();
    expect($attachments)->toHaveCount(23);
    expect($attachments->last()->document_name)->toBe('Document 23');
    Storage::disk('local')->assertExists($attachments->last()->path);
});

test('filings store named attachments for download', function () {
    Storage::fake('local');
    $franchise = Franchise::create(['franchise_number' => 'F-DELETE-REQUIREMENT']);
    $this->actingAs($this->staff)->post(route('transactions.file'), ['franchise_id' => recordReference($franchise), 'filings' => [
        ['transaction_type' => 'renewal', 'attachments' => [
            ['document_name' => 'Clearance', 'file' => UploadedFile::fake()->create('clearance.pdf', 10, 'application/pdf')],
        ]],
    ]], ['Accept' => 'application/json'])->assertCreated();
    $transaction = $franchise->transactions()->sole();
    $attachment = $transaction->attachments()->sole();
    expect($attachment->document_name)->toBe('Clearance');
    $this->get(protectedRecordRoute('transactions.attachments.download', [$transaction, $attachment]))->assertDownload('clearance.pdf');
});

test('the PA purpose includes only the types from the selected filing', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-PA-PURPOSE']);
    $legacy = $franchise->transactions()->create(['transaction_type' => 'application', 'date_filed' => today()]);
    $this->staff->givePermissionTo(Permission::create(['name' => 'view franchise', 'guard_name' => 'web']));

    $this->actingAs($this->staff)->postJson(route('transactions.file'), [
        'franchise_id' => recordReference($franchise),
        'filings' => [['transaction_type' => 'sticker'], ['transaction_type' => 'renewal']],
    ])->assertCreated();
    $this->postJson(route('transactions.file'), [
        'franchise_id' => recordReference($franchise),
        'filings' => [['transaction_type' => 'amendment']],
    ])->assertCreated();

    $filed = $franchise->transactions()->get()->keyBy('transaction_type');
    expect($filed['sticker']->filing_group_id)->not->toBeNull()
        ->toBe($filed['renewal']->filing_group_id)
        ->not->toBe($filed['amendment']->filing_group_id);

    $readPage = function (FranchiseTransaction $transaction): string {
        $response = $this->get(protectedRecordRoute('transactions.pa', $transaction))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $pdf = $response->getContent();
        expect(preg_match('/<<\/Filter \/FlateDecode \/Length (\d+)>>\nstream\n/', $pdf, $stream, PREG_OFFSET_CAPTURE))->toBe(1);

        return gzuncompress(substr($pdf, $stream[0][1] + strlen($stream[0][0]), (int) $stream[1][0]));
    };

    expect($readPage($filed['renewal']))->toContain('(STICKER AND RENEWAL)')
        ->not->toContain('(AMENDMENT)', '(APPLICATION)');
    expect($readPage($legacy))->toContain('(APPLICATION)')->not->toContain('(STICKER AND RENEWAL)');
});

test('all standalone transaction endpoints require transaction page permission', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-0001']);
    $transaction = $franchise->transactions()->create(['transaction_type' => 'application', 'date_filed' => today()]);
    $this->get(route('transactions.index'))->assertRedirect(route('login'));
    $this->staff->revokePermissionTo('view transactions');
    $this->staff->givePermissionTo(Permission::create(['name' => 'view franchise', 'guard_name' => 'web']));
    $this->actingAs($this->staff)->getJson(route('transactions.index'))->assertForbidden();
    $this->getJson(route('transactions.franchises'))->assertForbidden();
    $this->getJson(protectedRecordRoute('transactions.options', $franchise))->assertForbidden();
    $this->postJson(route('transactions.store'), [])->assertForbidden();
    $this->postJson(route('transactions.file'), [])->assertForbidden();
    $this->get(protectedRecordRoute('transactions.pa', $transaction))->assertForbidden();
});

test('transaction routes accept server-issued references and reject raw or altered IDs', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-REFERENCES']);
    $transaction = $franchise->transactions()->create([
        'transaction_type' => 'renewal', 'date_filed' => today(), 'created_by' => $this->staff->id,
        'filing_group_id' => fake()->uuid(),
    ]);
    $row = $this->actingAs($this->staff)->getJson(route('transactions.index'))->assertOk()->json('transactions.data.0');

    expect($row['id'])->toBeString()
        ->and($row['franchise_id'])->toBe($row['franchise']['id'])
        ->and($row['created_by'])->toBe($row['creator']['id']);

    $this->getJson(route('transactions.show', $row['id']))->assertOk()
        ->assertJsonPath('transaction.id', referenceMatches($transaction))
        ->assertJsonPath('transaction.created_by', referenceMatches($this->staff))
        ->assertJsonMissingPath('transaction.filing_group_id');

    $altered = substr_replace($row['id'], $row['id'][20] === 'A' ? 'B' : 'A', 20, 1);
    foreach ([$transaction->id, $row['franchise_id']] as $invalidReference) {
        $this->getJson(route('transactions.show', $invalidReference))->assertNotFound();
    }

    $invalidResponse = $this->getJson(route('transactions.show', $altered))->assertNotFound();
    $transaction->delete();
    $this->getJson(route('transactions.show', $row['id']))->assertNotFound()
        ->assertJsonPath('message', $invalidResponse->json('message'));
});

test('transaction filing rejects a raw franchise ID or a reference for the wrong record type', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-FILING-REFERENCES']);
    $payload = ['franchise_id' => $franchise->id, 'filings' => [['transaction_type' => 'renewal']]];

    $this->actingAs($this->staff)->postJson(route('transactions.file'), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('franchise_id');

    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $payload['franchise_id'] = recordReference($owner);
    $this->postJson(route('transactions.file'), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('franchise_id');

    $this->assertDatabaseCount('franchise_transactions', 0);
});

test('renewal details show the current owner, franchise and assigned vehicle', function () {
    $franchise = Franchise::create([
        'franchise_number' => 'F-RENEWAL-DETAILS',
        'ttfo_number' => '00-024',
        'date_issued' => today()->subYear(),
        'expiration_date' => today()->addMonth(),
    ]);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'middle_name' => 'Maria', 'last_name' => 'Cruz', 'suffix' => 'Jr.']);
    $pastOwner = FranchiseOwner::create(['first_name' => 'Past', 'last_name' => 'Owner']);
    $franchise->ownerships()->create(['franchise_owner_id' => $pastOwner->id, 'started_at' => today()->subYears(2), 'ended_at' => today()->subYear()]);
    $franchise->ownerships()->create(['franchise_owner_id' => $owner->id, 'started_at' => today()->subYear()]);
    $vehicle = Vehicle::create(['make_type' => 'Honda', 'motor_number' => 'M-001', 'chassis_number' => 'C-001', 'mv_file_no' => '0005']);
    $franchise->vehicleAssignments()->create(['vehicle_id' => $vehicle->id, 'started_at' => today()->subMonth()]);
    $url = protectedRecordRoute('transactions.renewal-details', $franchise);

    $this->getJson($url)->assertUnauthorized();
    $this->actingAs($this->staff)->getJson($url)->assertOk()
        ->assertJsonPath('franchise.franchise_number', 'F-RENEWAL-DETAILS')
        ->assertJsonPath('franchise.ttfo_number', '00-024')
        ->assertJsonPath('owners', ['Ana Maria Cruz Jr.'])
        ->assertJsonPath('vehicles.0.id', referenceMatches($vehicle))
        ->assertJsonPath('vehicles.0.motor_number', 'M-001')
        ->assertJsonPath('vehicles.0.mv_file_no', '0005')
        ->assertJsonPath('vehicles.0.plate_number', null)
        ->assertJsonPath('can_edit_missing', false);
    $this->getJson(route('transactions.renewal-details', $franchise->id))->assertNotFound();

    $this->staff->givePermissionTo(Permission::create(['name' => 'view franchise', 'guard_name' => 'web']));
    $this->getJson($url)->assertOk()->assertJsonPath('can_edit_missing', true);
});

test('renewal filing can fill missing TTFO and vehicle numbers without overwriting recorded values', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-RENEWAL-FILL']);
    $vehicle = Vehicle::create(['make_type' => 'Honda', 'plate_number' => ' ']);
    $franchise->vehicleAssignments()->create(['vehicle_id' => $vehicle->id, 'started_at' => today()->subMonth()]);
    $filing = [
        'transaction_type' => 'renewal',
        'renewal_details' => ['ttfo_number' => '00-024', 'plate_number' => 'ABC 123', 'mv_file_no' => '0005', 'vehicle_id' => recordReference($vehicle)],
    ];
    $url = route('transactions.file');
    $payload = ['franchise_id' => recordReference($franchise), 'filings' => [$filing]];
    $this->actingAs($this->staff)->postJson($url, $payload)->assertForbidden();
    $this->assertDatabaseCount('franchise_transactions', 0);

    $this->staff->givePermissionTo(Permission::create(['name' => 'view franchise', 'guard_name' => 'web']));
    $this->postJson($url, ['franchise_id' => $payload['franchise_id'], 'filings' => [[...$filing, 'transaction_type' => 'transfer']]])
        ->assertUnprocessable()->assertJsonValidationErrors('filings.0.renewal_details');

    $stale = $filing;
    $stale['renewal_details']['vehicle_id'] = recordReference(Vehicle::create(['make_type' => 'Yamaha']));
    $this->postJson($url, [...$payload, 'filings' => [$stale]])->assertUnprocessable()
        ->assertJsonValidationErrors('filings.0.renewal_details.vehicle_id');
    $this->assertDatabaseCount('franchise_transactions', 0);
    expect($franchise->fresh()->ttfo_number)->toBeNull();

    $this->postJson($url, $payload)->assertCreated();
    expect($franchise->fresh()->ttfo_number)->toBe('00-024');
    expect($vehicle->fresh()->plate_number)->toBe('ABC 123');
    expect($vehicle->fresh()->mv_file_no)->toBe('0005');

    $filing['renewal_details']['mv_file_no'] = '0006';
    $this->postJson($url, [...$payload, 'filings' => [$filing]])->assertUnprocessable()
        ->assertJsonValidationErrors('filings.0.renewal_details.mv_file_no');
    expect($vehicle->fresh()->mv_file_no)->toBe('0005');
    $this->assertDatabaseCount('franchise_transactions', 1);
});
