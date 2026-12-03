<?php

use App\Models\Franchise;
use App\Models\FranchiseOwner;
use App\Models\FranchiseTransaction;
use App\Models\Requirement;
use App\Models\TransactionType;
use App\Models\User;
use App\Models\Vehicle;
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

test('a renewal records the reviewer and approver separately', function () {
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
    $approver = User::create(['name' => 'Approval Staff', 'username' => 'tx-approver', 'password' => 'password']);
    $approver->givePermissionTo('view transactions', $processPermission);

    $this->patchJson($url, ['status' => 'under_review'])->assertOk();
    $this->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('transaction.processor.name', $this->staff->name)
        ->assertJsonPath('transaction.approver', null);
    expect($franchise->fresh()->date_issued)->toBeNull();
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
        ->and($transaction->approved_by)->toBe($approver->id)
        ->and($transaction->approved_at)->not->toBeNull();
    $franchise->refresh();
    expect($franchise->date_issued->toDateString())->toBe('2026-11-18')
        ->and($franchise->expiration_date->toDateString())->toBe('2027-11-17');
});

test('multiple transaction types can be filed with partial or missing requirement attachments', function () {
    Storage::fake('local');
    $this->staff->givePermissionTo(Permission::create(['name' => 'process transactions', 'guard_name' => 'web']));
    $franchise = Franchise::create(['franchise_number' => 'F-FILING', 'date_issued' => today()->subYear(), 'expiration_date' => today()]);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $ownership = $owner->ownerships()->create(['franchise_id' => $franchise->id, 'started_at' => today()->subYear()]);
    $nbi = Requirement::create(['transaction_type' => 'renewal', 'name' => 'NBI Clearance']);
    Requirement::create(['transaction_type' => 'renewal', 'name' => 'Valid ID']);
    $barangay = Requirement::create(['transaction_type' => 'amendment', 'name' => 'Barangay Clearance']);
    Requirement::create(['transaction_type' => 'application', 'name' => 'Proof of Address']);

    $types = collect($this->actingAs($this->staff)->getJson(route('transactions.index'))->assertOk()->json('transactionTypes'))->keyBy('value');
    $nbiReference = collect($types['renewal']['requirements'])->firstWhere('name', 'NBI Clearance')['id'];
    $barangayReference = collect($types['amendment']['requirements'])->firstWhere('name', 'Barangay Clearance')['id'];
    $franchiseReference = $this->getJson(route('transactions.franchises', ['search' => 'F-FILING']))
        ->assertOk()->json('franchises.0.id');

    $this->post(route('transactions.file'), ['franchise_id' => $franchiseReference, 'filings' => [
        ['transaction_type' => 'renewal', 'attachments' => [['requirement_id' => $nbiReference, 'file' => UploadedFile::fake()->create('nbi.pdf', 10, 'application/pdf')]]],
        ['transaction_type' => 'amendment', 'attachments' => [['requirement_id' => $barangayReference, 'file' => UploadedFile::fake()->create('barangay.pdf', 10, 'application/pdf')]]],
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
    foreach (['renewal' => $nbi, 'amendment' => $barangay] as $type => $requirement) {
        $attachment = $transactions[$type]->attachments()->sole();
        expect($attachment->requirement_id)->toBe($requirement->id)
            ->and($attachment->document_name)->toBe($requirement->name)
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
        ->assertJsonPath('next_statuses', ['under_review', 'approved', 'rejected', 'cancelled']);
    $this->patchJson($statusUrl, ['status' => 'under_review'])->assertOk();

    $superadmin = User::create(['name' => 'Superadmin', 'username' => 'tx-superadmin', 'password' => 'password']);
    $superadmin->assignRole(Role::create(['name' => 'superadmin', 'guard_name' => 'web']));
    $this->actingAs($superadmin)->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('next_statuses', ['approved', 'rejected', 'cancelled']);
    $this->patchJson($statusUrl, ['status' => 'approved'])->assertOk();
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

test('a requirement filing with attachments needs an identifiable owner before approval', function () {
    Storage::fake('local');
    $this->staff->givePermissionTo(Permission::create(['name' => 'process transactions', 'guard_name' => 'web']));
    $franchise = Franchise::create(['franchise_number' => 'F-NO-OWNER']);
    $requirement = Requirement::create(['transaction_type' => 'renewal', 'name' => 'Clearance']);
    $this->actingAs($this->staff)->post(route('transactions.file'), ['franchise_id' => recordReference($franchise), 'filings' => [
        ['transaction_type' => 'renewal', 'attachments' => [
            ['requirement_id' => recordReference($requirement), 'file' => UploadedFile::fake()->create('clearance.pdf', 10, 'application/pdf')],
        ]],
    ]], ['Accept' => 'application/json'])->assertCreated();

    $transaction = $franchise->transactions()->sole();
    $this->patchJson(protectedRecordRoute('transactions.status.update', $transaction), ['status' => 'approved'])
        ->assertUnprocessable()->assertJsonValidationErrors('status');
    expect($transaction->fresh()->status)->toBe('pending')
        ->and($transaction->attachments()->sole()->franchise_ownership_id)->toBeNull();
});

test('a filing is rejected atomically when an attachment belongs to another type', function () {
    Storage::fake('local');
    $franchise = Franchise::create(['franchise_number' => 'F-FILING']);
    $nbi = Requirement::create(['transaction_type' => 'renewal', 'name' => 'NBI Clearance']);
    Requirement::create(['transaction_type' => 'amendment', 'name' => 'Barangay Clearance']);
    $otherRequirement = Requirement::create(['transaction_type' => 'application', 'name' => 'Valid ID']);
    $this->actingAs($this->staff);

    $renewal = fn (): array => ['transaction_type' => 'renewal', 'attachments' => [
        ['requirement_id' => recordReference($nbi), 'file' => UploadedFile::fake()->create('nbi.pdf', 10, 'application/pdf')],
    ]];
    $payload = ['franchise_id' => recordReference($franchise), 'filings' => [$renewal(), ['transaction_type' => 'amendment', 'attachments' => [
        ['requirement_id' => recordReference($otherRequirement), 'file' => UploadedFile::fake()->create('id.pdf', 10, 'application/pdf')],
    ]]]];
    $this->post(route('transactions.file'), $payload, ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('filings.1.attachments.0.requirement_id');

    $this->assertDatabaseCount('franchise_transactions', 0);
    $this->assertDatabaseCount('attachments', 0);
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

test('deleting a requirement removes it from future filings and preserves uploaded files', function () {
    Storage::fake('local');
    $franchise = Franchise::create(['franchise_number' => 'F-DELETE-REQUIREMENT']);
    $requirement = Requirement::create(['transaction_type' => 'renewal', 'name' => 'Clearance']);
    $this->actingAs($this->staff)->post(route('transactions.file'), ['franchise_id' => recordReference($franchise), 'filings' => [
        ['transaction_type' => 'renewal', 'attachments' => [
            ['requirement_id' => recordReference($requirement), 'file' => UploadedFile::fake()->create('clearance.pdf', 10, 'application/pdf')],
        ]],
    ]], ['Accept' => 'application/json'])->assertCreated();
    $transaction = $franchise->transactions()->sole();
    $attachment = $transaction->attachments()->sole();
    $url = route('requirements.destroy', $requirement);

    $this->deleteJson($url)->assertForbidden();
    $this->assertModelExists($requirement);
    $this->staff->givePermissionTo(Permission::create(['name' => 'process transactions', 'guard_name' => 'web']));
    $this->deleteJson($url)->assertOk();
    $this->deleteJson($url)->assertNotFound();
    $this->assertModelMissing($requirement);
    $this->getJson(protectedRecordRoute('transactions.options', $franchise))->assertOk()->assertJsonCount(0, 'requirements');

    $attachment->refresh();
    expect($attachment->requirement_id)->toBeNull()
        ->and($attachment->document_name)->toBe('Clearance');
    $this->get(protectedRecordRoute('transactions.attachments.download', [$transaction, $attachment]))->assertDownload('clearance.pdf');
});

test('the PA purpose includes only the types from the selected filing', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-PA-PURPOSE']);
    $legacy = $franchise->transactions()->create(['transaction_type' => 'application', 'date_filed' => today()]);
    $sticker = TransactionType::factory()->create(['name' => 'Sticker']);
    $this->staff->givePermissionTo(Permission::create(['name' => 'view franchise', 'guard_name' => 'web']));

    $this->actingAs($this->staff)->postJson(route('transactions.file'), [
        'franchise_id' => recordReference($franchise),
        'filings' => [['transaction_type' => $sticker->code], ['transaction_type' => 'renewal']],
    ])->assertCreated();
    $this->postJson(route('transactions.file'), [
        'franchise_id' => recordReference($franchise),
        'filings' => [['transaction_type' => 'amendment']],
    ])->assertCreated();

    $filed = $franchise->transactions()->get()->keyBy('transaction_type');
    expect($filed[$sticker->code]->filing_group_id)->not->toBeNull()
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
    $requirement = Requirement::create(['transaction_type' => 'renewal', 'name' => 'Clearance']);
    $payload = ['franchise_id' => $franchise->id, 'filings' => [['transaction_type' => 'renewal']]];

    $this->actingAs($this->staff)->postJson(route('transactions.file'), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('franchise_id');

    $franchiseReference = recordReference($franchise);
    $payload['franchise_id'] = $franchiseReference;
    $payload['filings'][0]['attachments'] = [['requirement_id' => $franchiseReference]];
    expect($franchise->id)->toBe($requirement->id);
    $this->postJson(route('transactions.file'), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('filings.0.attachments.0.requirement_id');

    $this->assertDatabaseCount('franchise_transactions', 0);
});
