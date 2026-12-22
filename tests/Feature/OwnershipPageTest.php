<?php

use App\Models\Attachment;
use App\Models\Franchise;
use App\Models\FranchiseOwner;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    $this->staff = User::create(['name' => 'Staff', 'username' => 'ownership-staff', 'password' => 'password']);
    $this->staff->givePermissionTo(Permission::create(['name' => 'view ownerships', 'guard_name' => 'web']));
    $this->franchise = Franchise::create(['franchise_number' => 'F-HISTORY']);
    $this->owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $this->ownership = $this->owner->ownerships()->create(['franchise_id' => $this->franchise->id, 'started_at' => today()->subYear()]);
});

test('ownership list is searchable paginated and includes historical records', function () {
    foreach (range(1, 12) as $index) {
        $this->owner->ownerships()->create(['franchise_id' => $this->franchise->id, 'started_at' => today()->subYears($index + 1), 'ended_at' => today()->subYears($index)]);
    }
    $this->actingAs($this->staff)->get(route('ownerships.index'))->assertInertia(fn (Assert $page) => $page->component('Admin/Ownership/Index')->has('ownerships.data', 10)->where('ownerships.total', 13));
    $this->getJson(route('ownerships.index', ['search' => 'Ana Cruz', 'period' => 'previous', 'page' => 2]))->assertOk()->assertJsonPath('ownerships.total', 12)->assertJsonCount(2, 'ownerships.data');
    $this->getJson(route('ownerships.index', ['search' => 'F-HISTORY', 'period' => 'current']))->assertOk()->assertJsonPath('ownerships.total', 1);
});

test('ownership owner suggestions match names and omit addresses for owner managers', function () {
    $this->staff->givePermissionTo(Permission::create(['name' => 'view owners', 'guard_name' => 'web']));
    $owner = FranchiseOwner::create(['first_name' => 'Ben', 'last_name' => 'Reyes', 'address' => 'Private street']);
    $owner->ownerships()->create(['franchise_id' => $this->franchise->id, 'started_at' => today()->subYears(2), 'ended_at' => today()->subYear()]);

    $this->actingAs($this->staff)->getJson(route('ownerships.owners', ['search' => 'Ben Reyes']))
        ->assertOk()->assertJsonCount(1, 'owners')
        ->assertJsonPath('owners.0.id', referenceMatches($owner))
        ->assertJsonPath('owners.0.latest_franchise_number', 'F-HISTORY')
        ->assertJsonMissingPath('owners.0.address');
    $this->getJson(route('ownerships.owners', ['search' => 'Private street']))
        ->assertOk()->assertJsonCount(0, 'owners');
});

test('adding an overlapping previous owner and certificate preserves the current ownership and franchise dates', function () {
    $this->franchise->update(['date_issued' => today()->subYear(), 'expiration_date' => today()->addYear()]);
    $previousOwner = FranchiseOwner::create(['first_name' => 'Ben', 'last_name' => 'Reyes', 'address' => 'Private address']);
    $franchise = $this->actingAs($this->staff)->getJson(route('ownerships.franchises', ['search' => 'F-HISTORY']))
        ->assertOk()->assertJsonCount(1, 'franchises')->json('franchises.0.id');
    $owner = $this->getJson(route('ownerships.owners', ['search' => 'Ben Reyes']))
        ->assertOk()->assertJsonCount(1, 'owners')->assertJsonMissingPath('owners.0.address')->json('owners.0.id');

    $this->post(route('ownerships.store'), [
        'franchise_id' => $franchise,
        'franchise_owner_id' => $owner,
        'started_at' => today()->subYears(3)->toDateString(),
        'ended_at' => today()->subMonths(3)->toDateString(),
        'attachments' => [[
            'document_name' => 'Franchise certificate',
            'document_type' => 'Franchise certificate',
            'file' => UploadedFile::fake()->create('old-certificate.pdf', 10, 'application/pdf'),
        ]],
    ], ['Accept' => 'application/json'])->assertCreated();

    $previous = $previousOwner->ownerships()->sole();
    $this->assertDatabaseCount('franchise_owners', 2);
    $attachment = $previous->attachments()->sole();
    Storage::disk('local')->assertExists($attachment->path);
    $this->getJson(route('ownerships.index', ['period' => 'previous']))->assertOk()
        ->assertJsonPath('ownerships.data.0.id', $previous->id)->assertJsonPath('ownerships.data.0.attachments_count', 1);
    $this->get(protectedRecordRoute('ownerships.attachments.download', [$previous, $attachment]))->assertDownload('old-certificate.pdf');
    expect($this->franchise->ownerships()->current()->sole()->id)->toBe($this->ownership->id);
    expect($this->ownership->fresh()->ended_at)->toBeNull();
    expect($this->ownership->attachments()->count())->toBe(0);
    expect($this->franchise->fresh()->date_issued->toDateString())->toBe(today()->subYear()->toDateString());
    expect($this->franchise->fresh()->expiration_date->toDateString())->toBe(today()->addYear()->toDateString());

    $this->staff->givePermissionTo(
        Permission::create(['name' => 'view transactions', 'guard_name' => 'web']),
        Permission::create(['name' => 'process transactions', 'guard_name' => 'web']),
    );
    $transaction = $this->franchise->transactions()->create([
        'transaction_type' => 'renewal', 'date_filed' => today()->subMonths(6), 'requirements_only' => true,
    ]);
    $transactionAttachment = $transaction->attachments()->create([
        'document_type' => 'Franchise certificate', 'original_name' => 'renewal.pdf',
        'disk' => 'local', 'path' => 'renewal.pdf', 'mime_type' => 'application/pdf', 'size' => 10,
    ]);
    approveTransaction($this, $transaction, $this->staff);
    expect($transactionAttachment->fresh()->franchise_ownership_id)->toBe($this->ownership->id);
    expect($previous->attachments()->count())->toBe(1);
});

test('overlapping links for the same owner and franchise return 422', function () {
    $this->freezeTime();
    $data = [
        'franchise_id' => recordReference($this->franchise),
        'franchise_owner_id' => recordReference($this->owner),
        'started_at' => today()->subYears(3)->toDateString(),
        'ended_at' => $this->ownership->started_at->toDateString(),
    ];

    $this->actingAs($this->staff)->postJson(route('ownerships.store'), $data)->assertCreated();
    $this->postJson(route('ownerships.store'), $data)->assertUnprocessable()
        ->assertJsonValidationErrors(['franchise_owner_id' => 'This owner is already linked to this franchise during the selected dates.']);
    $this->postJson(route('ownerships.store'), [
        ...$data,
        'started_at' => today()->subMonths(6)->toDateString(),
        'ended_at' => today()->toDateString(),
    ])->assertUnprocessable()->assertJsonValidationErrors('franchise_owner_id');
    $this->assertDatabaseCount('franchise_ownerships', 2);
});

test('historical ownership requires a completed date range', function () {
    $data = [
        'franchise_id' => recordReference($this->franchise),
        'franchise_owner_id' => recordReference($this->owner),
        'started_at' => today()->subYears(4)->toDateString(),
    ];

    $this->actingAs($this->staff)->postJson(route('ownerships.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('ended_at');
    foreach ([today()->subYears(5), today()->addDay()] as $endDate) {
        $this->postJson(route('ownerships.store'), [...$data, 'ended_at' => $endDate->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('ended_at');
    }
    $this->assertDatabaseCount('franchise_ownerships', 1);
});

test('registering a new previous owner requires owner management permission', function () {
    $data = [
        'franchise_id' => recordReference($this->franchise),
        'owner' => ['first_name' => 'Ben', 'last_name' => 'Reyes'],
        'started_at' => today()->subYears(3)->toDateString(),
        'ended_at' => today()->subYears(2)->toDateString(),
    ];

    $this->postJson(route('ownerships.store'), $data)->assertUnauthorized();
    $this->actingAs($this->staff)->postJson(route('ownerships.store'), $data)->assertForbidden();
    $this->staff->givePermissionTo(Permission::create(['name' => 'view owners', 'guard_name' => 'web']));
    $this->postJson(route('ownerships.store'), $data)->assertCreated();

    $previousOwner = FranchiseOwner::where('last_name', 'Reyes')->sole();
    expect($previousOwner->ownerships()->sole()->franchise_id)->toBe($this->franchise->id);
});

test('matching owner names require confirmation only when creating a new owner profile', function () {
    $this->owner->update(['middle_name' => 'M.']);
    $this->staff->givePermissionTo(Permission::create(['name' => 'view owners', 'guard_name' => 'web']));
    $period = [
        'franchise_id' => recordReference($this->franchise),
        'started_at' => today()->subYears(3)->toDateString(),
        'ended_at' => today()->subYears(2)->toDateString(),
    ];
    $name = ['first_name' => 'ANA', 'middle_name' => 'M', 'last_name' => 'CRUZ'];

    $this->actingAs($this->staff)->postJson(route('ownerships.store'), [...$period, 'owner' => $name])
        ->assertUnprocessable()->assertJsonValidationErrors('confirm_distinct_owner');
    $this->assertDatabaseCount('franchise_owners', 1);
    $this->assertDatabaseCount('franchise_ownerships', 1);

    $this->postJson(route('ownerships.store'), [...$period, 'franchise_owner_id' => recordReference($this->owner)])->assertCreated();
    $this->assertDatabaseCount('franchise_owners', 1);
    expect($this->owner->ownerships()->count())->toBe(2);

    $this->postJson(route('ownerships.store'), [...$period, 'owner' => $name, 'confirm_distinct_owner' => true])->assertCreated();
    $this->assertDatabaseCount('franchise_owners', 2);
});

test('a failed certificate save rolls back the historical record and new owner', function () {
    $this->staff->givePermissionTo(Permission::create(['name' => 'view owners', 'guard_name' => 'web']));
    Attachment::creating(fn () => throw new RuntimeException('Simulated save failure'));
    try {
        $this->actingAs($this->staff)->post(route('ownerships.store'), [
            'franchise_id' => recordReference($this->franchise),
            'owner' => ['first_name' => 'Ben', 'last_name' => 'Reyes'],
            'started_at' => today()->subYears(3)->toDateString(),
            'ended_at' => today()->subYears(2)->toDateString(),
            'attachments' => [['document_name' => 'Certificate', 'file' => UploadedFile::fake()->create('certificate.pdf', 10, 'application/pdf')]],
        ], ['Accept' => 'application/json'])->assertInternalServerError();
        $this->assertDatabaseCount('franchise_owners', 1);
        $this->assertDatabaseCount('franchise_ownerships', 1);
        expect(Storage::disk('local')->allFiles())->toBe([]);
    } finally {
        Attachment::flushEventListeners();
    }
});

test('documents stay with their ownership after renewal or transfer and allow historical uploads', function () {
    $upload = fn () => ['attachments' => [['document_name' => 'Test document', 'document_type' => 'Franchise certificate', 'file' => UploadedFile::fake()->create('certificate.pdf', 20, 'application/pdf')]]];
    $this->actingAs($this->staff)->postJson(route('ownerships.attachments.store', $this->ownership), $upload())->assertCreated();
    $this->ownership->update(['ended_at' => today()]);
    $newOwner = FranchiseOwner::create(['first_name' => 'Ben', 'last_name' => 'Reyes']);
    $next = $newOwner->ownerships()->create(['franchise_id' => $this->franchise->id, 'started_at' => today()]);
    $this->franchise->update(['expiration_date' => today()->addYear()]);
    $this->postJson(route('ownerships.attachments.store', $this->ownership), $upload())->assertCreated();
    expect($this->ownership->attachments()->count())->toBe(2)->and($next->attachments()->count())->toBe(0);
    $attachment = $this->ownership->attachments()->firstOrFail();
    Storage::disk('local')->assertExists($attachment->path);
    $this->getJson(route('ownerships.show', $this->ownership))->assertOk()->assertJsonCount(2, 'ownership.attachments')
        ->assertJsonPath('ownership.attachments.0.id', referenceMatches($this->ownership->attachments()->latest('id')->firstOrFail()))
        ->assertJsonPath('ownership.attachments.1.id', referenceMatches($attachment))
        ->assertJsonMissingPath('ownership.attachments.0.path');
    $this->get(protectedRecordRoute('ownerships.attachments.download', [$this->ownership, $attachment]))->assertDownload('certificate.pdf');
    $this->get(protectedRecordRoute('ownerships.attachments.download', [$next, $attachment]))->assertNotFound();
});

test('ownership documents require page permission and valid uploads', function () {
    $this->get(route('ownerships.index'))->assertRedirect(route('login'));
    $other = User::create(['name' => 'Other', 'username' => 'no-ownership', 'password' => 'password']);
    $this->actingAs($other)->getJson(route('ownerships.index'))->assertForbidden();
    $this->postJson(route('ownerships.store'), [])->assertForbidden();
    $this->getJson(route('ownerships.show', $this->ownership))->assertForbidden();
    $this->postJson(route('ownerships.attachments.store', $this->ownership), [])->assertForbidden();
    $this->actingAs($this->staff)->postJson(route('ownerships.attachments.store', $this->ownership), ['attachments' => [['document_name' => 'Test document', 'document_type' => 'Invalid', 'file' => UploadedFile::fake()->create('bad.exe', 10, 'application/octet-stream')]]])->assertUnprocessable()->assertJsonValidationErrors('attachments.0.file');
    $this->assertDatabaseCount('attachments', 0);
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

test('failed ownership document save cleans up files', function () {
    Attachment::creating(fn () => throw new RuntimeException('Simulated save failure'));
    try {
        $this->actingAs($this->staff)->postJson(route('ownerships.attachments.store', $this->ownership), ['attachments' => [['document_name' => 'Test document', 'document_type' => 'Certificate', 'file' => UploadedFile::fake()->create('certificate.pdf', 10, 'application/pdf')]]])->assertStatus(500);
        $this->assertDatabaseCount('attachments', 0);
        expect(Storage::disk('local')->allFiles())->toBe([]);
    } finally {
        Attachment::flushEventListeners();
    }
});

test('ownership documents require a descriptive name and save it separately from the source filename', function () {
    $data = ['attachments' => [['file' => UploadedFile::fake()->create('scan-page.pdf', 20, 'application/pdf')]]];
    $this->actingAs($this->staff)->postJson(route('ownerships.attachments.store', $this->ownership), $data)->assertUnprocessable()->assertJsonValidationErrors('attachments.0.document_name');
    $data['attachments'][0]['document_name'] = '2026 franchise certificate';
    $this->postJson(route('ownerships.attachments.store', $this->ownership), $data)->assertCreated();
    $attachment = $this->ownership->attachments()->sole();
    expect($attachment->document_name)->toBe('2026 franchise certificate')
        ->and($attachment->document_type)->toBe('PDF')
        ->and($attachment->original_name)->toBe('scan-page.pdf');
});

test('staff can delete only an attachment belonging to the selected ownership', function () {
    $this->actingAs($this->staff)->postJson(route('ownerships.attachments.store', $this->ownership), [
        'attachments' => [
            ['document_name' => 'Replace this', 'file' => UploadedFile::fake()->create('replace.pdf', 20, 'application/pdf')],
            ['document_name' => 'Keep this', 'file' => UploadedFile::fake()->create('keep.pdf', 20, 'application/pdf')],
        ],
    ])->assertCreated();
    $attachment = $this->ownership->attachments()->where('document_name', 'Replace this')->sole();
    $remaining = $this->ownership->attachments()->where('document_name', 'Keep this')->sole();
    $previousOwnership = $this->owner->ownerships()->create(['franchise_id' => $this->franchise->id, 'started_at' => today()->subYears(2), 'ended_at' => today()->subYear()]);
    $deleteUrl = protectedRecordRoute('ownerships.attachments.destroy', [$this->ownership, $attachment]);

    $other = User::create(['name' => 'Other', 'username' => 'no-ownership', 'password' => 'password']);
    $this->actingAs($other)->deleteJson($deleteUrl)->assertForbidden();
    $this->actingAs($this->staff)->deleteJson(protectedRecordRoute('ownerships.attachments.destroy', [$previousOwnership, $attachment]))->assertNotFound();
    Storage::disk('local')->assertExists($attachment->path);

    $this->deleteJson($deleteUrl)->assertNoContent();
    $this->deleteJson($deleteUrl)->assertNotFound();
    Storage::disk('local')->assertMissing($attachment->path)->assertExists($remaining->path);
    $this->assertModelMissing($attachment);
    $this->getJson(route('ownerships.show', $this->ownership))->assertOk()->assertJsonCount(1, 'ownership.attachments')
        ->assertJsonPath('ownership.attachments.0.id', referenceMatches($remaining));
    $this->getJson(route('ownerships.index', ['period' => 'current']))->assertOk()->assertJsonPath('ownerships.data.0.attachments_count', 1);
});

test('deleting a transaction attachment from ownership requires transaction processing access', function () {
    $transaction = $this->franchise->transactions()->create(['transaction_type' => 'application', 'date_filed' => today()]);
    $attachment = $transaction->attachments()->create([
        'franchise_ownership_id' => $this->ownership->id,
        'document_type' => 'PDF', 'document_name' => 'Application', 'original_name' => 'application.pdf',
        'disk' => 'local', 'path' => 'transaction-attachments/application.pdf', 'mime_type' => 'application/pdf', 'size' => 7,
    ]);
    $disk = Storage::disk('local');
    $disk->put($attachment->path, 'Example');
    $deleteUrl = protectedRecordRoute('ownerships.attachments.destroy', [$this->ownership, $attachment]);

    $this->staff->givePermissionTo(Permission::create(['name' => 'view transactions', 'guard_name' => 'web']));
    $this->actingAs($this->staff)->getJson(route('ownerships.show', $this->ownership))->assertOk()
        ->assertJsonPath('ownership.attachments.0.id', referenceMatches($attachment))->assertJsonPath('can_delete_transaction_attachments', false);
    $this->deleteJson($deleteUrl)->assertForbidden();
    $disk->assertExists($attachment->path);

    $this->staff->givePermissionTo(Permission::create(['name' => 'process transactions', 'guard_name' => 'web']));
    $this->getJson(route('ownerships.show', $this->ownership))->assertOk()->assertJsonPath('can_delete_transaction_attachments', true);
    $this->deleteJson($deleteUrl)->assertNoContent();
    $this->get(protectedRecordRoute('transactions.attachments.download', [$transaction, $attachment]))->assertNotFound();
    $disk->assertMissing($attachment->path);
});

test('an attachment stays listed when its stored file cannot be deleted', function () {
    $this->actingAs($this->staff)->postJson(route('ownerships.attachments.store', $this->ownership), [
        'attachments' => [['document_name' => 'Certificate', 'file' => UploadedFile::fake()->create('certificate.pdf', 20, 'application/pdf')]],
    ])->assertCreated();
    $attachment = $this->ownership->attachments()->sole();
    $disk = Storage::disk('local');
    $failingDisk = Mockery::mock(FilesystemAdapter::class);
    $failingDisk->shouldReceive('delete')->once()->with($attachment->path)->andReturnFalse();
    Storage::shouldReceive('disk')->once()->with('local')->andReturn($failingDisk);

    $this->deleteJson(protectedRecordRoute('ownerships.attachments.destroy', [$this->ownership, $attachment]))->assertInternalServerError();
    $this->assertModelExists($attachment);
    $disk->assertExists($attachment->path);
});
