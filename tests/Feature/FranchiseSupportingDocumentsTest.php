<?php

use App\Models\Attachment;
use App\Models\Franchise;
use App\Models\FranchiseOwner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    $this->staff = transactionReviewer();
    $this->staff->givePermissionTo(Permission::findOrCreate('view franchise', 'web'));
    $this->franchise = Franchise::create(['franchise_number' => 'SC-DOCS']);
    $this->previous = $this->franchise->transactions()->create(['transaction_type' => 'renewal', 'status' => 'approved', 'date_filed' => today()]);
    $this->scan = [
        'document_type' => 'PDF', 'original_name' => 'file.pdf',
        'disk' => 'local', 'path' => 'old/lto.pdf', 'mime_type' => 'application/pdf', 'size' => 4,
    ];
    Storage::disk('local')->put('old/lto.pdf', '%PDF');
    $this->source = $this->previous->attachments()->create([...$this->scan, 'document_name' => 'LTO OR CR Authorization']);
});

test('a filing lists its own required documents and reuses saved scans without uploading another copy', function () {
    $this->previous->attachments()->create([...$this->scan, 'document_name' => 'Medical Certificate']);
    $url = protectedRecordRoute('transactions.documents.index', $this->franchise);
    $response = $this->actingAs($this->staff)->getJson($url.'?type=sticker')->assertOk()
        ->assertJsonPath('requirements.0.key', 'lto_or_cr')
        ->assertJsonMissingPath('saved.medical_certificate')
        ->assertJsonMissingPath('saved.lto_or_cr.path');
    $saved = $response->json('saved.lto_or_cr');
    $this->get($saved['preview_url'])->assertOk();
    $this->getJson($url)->assertOk()->assertJsonCount(13, 'requirements')
        ->assertJsonPath('saved.medical_certificate.document_name', 'Medical Certificate');
    $this->getJson($url.'?type=substitution')->assertOk()
        ->assertJsonFragment(['label' => 'Affidavit of Undertaking'])
        ->assertJsonMissingPath('saved.lto_or_cr');

    $this->postJson(route('transactions.file'), [
        'franchise_id' => recordReference($this->franchise),
        'filings' => [['transaction_type' => 'sticker', 'reused_attachments' => [$saved['id']]]],
    ])->assertCreated();

    $filing = $this->franchise->transactions()->where('transaction_type', 'sticker')->sole();
    $authority = $filing->attachments()->where('document_type', Attachment::GENERATED_PA)->sole();
    expect($filing->attachments()->where('reuses_saved_file', true)->sole()->path)->toBe($this->source->path)
        ->and(Storage::disk('local')->allFiles())->toEqualCanonicalizing(['old/lto.pdf', $authority->path]);
    $this->getJson(protectedRecordRoute('transactions.show', $filing))->assertOk()
        ->assertJsonPath('transaction.attachments.0.reuses_saved_file', true)
        ->assertJsonPath('transaction.attachments.0.document_key', 'lto_or_cr');
});

test('a new scan and an optional document can be filed while an older scan stays intact', function () {
    $this->actingAs($this->staff)->post(route('transactions.file'), [
        'franchise_id' => recordReference($this->franchise),
        'filings' => [[
            'transaction_type' => 'renewal',
            'attachments' => [
                ['document_name' => 'LTO OR/CR', 'file' => UploadedFile::fake()->create('new.pdf', 1, 'application/pdf')],
                ['document_name' => 'Affidavit of Undertaking', 'file' => UploadedFile::fake()->create('affidavit.pdf', 1, 'application/pdf')],
            ],
        ]],
    ], ['Accept' => 'application/json'])->assertCreated();
    $filing = $this->franchise->transactions()->where('status', 'pending')->sole();
    expect($filing->attachments()->pluck('document_name')->all())->toBe(['LTO OR/CR', 'Affidavit of Undertaking', 'Provisional Authority'])
        ->and($filing->attachments()->first()->path)->not->toBe('old/lto.pdf')
        ->and($this->source->fresh()->document_name)->toBe('LTO OR CR Authorization');
    Storage::disk('local')->assertExists('old/lto.pdf');
});

test('franchise scan reuse respects the franchise boundary and retains files used by another filing', function () {
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Reyes']);
    $ownership = $this->franchise->ownerships()->create(['franchise_owner_id' => $owner->id, 'started_at' => today()]);
    $ownershipSource = $ownership->attachments()->create([...$this->scan, 'document_name' => 'Barangay Certificate', 'path' => 'old/barangay.pdf']);
    Storage::disk('local')->put('old/barangay.pdf', '%PDF');
    $other = Franchise::create(['franchise_number' => 'SC-OTHER-DOCS']);
    $library = protectedRecordRoute('transactions.documents.index', $this->franchise);

    $this->actingAs($this->staff)->getJson($library)->assertOk()->assertJsonMissingPath('saved.brgy_certificate');
    $this->staff->givePermissionTo(Permission::findOrCreate('view ownerships', 'web'));
    $saved = $this->getJson($library.'?type=renewal')->assertOk()->json('saved.brgy_certificate');
    $this->get(protectedRecordRoute('transactions.documents.download', [$other, $ownershipSource]))->assertNotFound();
    $payload = ['filings' => [['transaction_type' => 'renewal', 'reused_attachments' => [$saved['id']]]]];
    $this->postJson(route('transactions.file'), $payload + ['franchise_id' => recordReference($other)])
        ->assertUnprocessable()->assertJsonValidationErrors('filings.0.reused_attachments');
    $this->postJson(route('transactions.file'), $payload + ['franchise_id' => recordReference($this->franchise)])->assertCreated();

    $filing = $this->franchise->transactions()->where('status', 'pending')->sole();
    $this->deleteJson(protectedRecordRoute('ownerships.attachments.destroy', [$ownership, $ownershipSource]))->assertNoContent();
    $this->assertModelMissing($ownershipSource);
    Storage::disk('local')->assertExists('old/barangay.pdf');
    $this->get(protectedRecordRoute('transactions.attachments.download', [$filing, $filing->attachments()->where('reuses_saved_file', true)->sole()]))->assertOk();
});

test('required scans save before filing and rescan replaces the current copy while keeping files already used by a filing', function () {
    $url = protectedRecordRoute('transactions.documents.store', $this->franchise);
    $library = protectedRecordRoute('transactions.documents.index', $this->franchise).'?type=renewal';
    $document = ['type' => 'renewal', 'document_key' => 'provisional_authority'];
    $this->actingAs($this->staff)->postJson($url, [
        ...$document, 'file' => UploadedFile::fake()->create('first.pdf', 1, 'application/pdf'),
    ])->assertOk()->assertJsonPath('document.document_name', 'Provisional Authority');
    $this->assertDatabaseCount('franchise_transactions', 1);
    $current = Attachment::where('library_franchise_id', $this->franchise->id)->sole();
    $firstPath = $current->path;
    $this->getJson($library)->assertOk()->assertJsonPath('saved.provisional_authority.original_name', 'first.pdf');

    $this->postJson($url, [
        ...$document, 'file' => UploadedFile::fake()->create('replacement.pdf', 1, 'application/pdf'),
    ])->assertOk();
    $this->assertDatabaseCount('franchise_transactions', 1);
    $this->assertDatabaseCount('attachments', 2);
    $saved = $this->getJson($library)->assertOk()->assertJsonPath('saved.provisional_authority.original_name', 'replacement.pdf')->json('saved.provisional_authority');
    $replacementPath = $current->fresh()->path;
    Storage::disk('local')->assertMissing($firstPath)->assertExists($replacementPath);
    $this->get($saved['preview_url'])->assertOk();

    $this->postJson(route('transactions.file'), [
        'franchise_id' => recordReference($this->franchise),
        'filings' => [['transaction_type' => 'renewal', 'reused_attachments' => [$saved['id']]]],
    ])->assertCreated();
    $filing = $this->franchise->transactions()->where('status', 'pending')->sole();
    $filedAttachment = $filing->attachments()->where('reuses_saved_file', true)->sole();
    expect($filedAttachment->path)->toBe($replacementPath);

    $this->postJson($url, [
        ...$document, 'file' => UploadedFile::fake()->create('latest.pdf', 1, 'application/pdf'),
    ])->assertOk();
    $this->assertDatabaseCount('franchise_transactions', 2);
    $this->assertDatabaseCount('attachments', 4);
    $this->getJson($library)->assertOk()->assertJsonPath('saved.provisional_authority.original_name', 'latest.pdf');
    $this->get(protectedRecordRoute('transactions.attachments.download', [$filing, $filedAttachment]))->assertOk();
    Storage::disk('local')->assertExists([$replacementPath, $current->fresh()->path]);
});

test('saving a franchise scan checks permissions, document type and file before changing the library', function () {
    $url = protectedRecordRoute('transactions.documents.store', $this->franchise);
    $data = ['type' => 'sticker', 'document_key' => 'lto_or_cr', 'file' => UploadedFile::fake()->create('scan.pdf', 1, 'application/pdf')];
    $this->staff->revokePermissionTo('view franchise');
    $this->actingAs($this->staff)->postJson($url, $data)->assertForbidden();
    $this->staff->givePermissionTo('view franchise');
    $this->postJson($url, [...$data, 'document_key' => 'provisional_authority'])->assertUnprocessable()->assertJsonValidationErrors('document_key');
    $this->postJson($url, [...$data, 'file' => UploadedFile::fake()->create('scan.txt', 1, 'text/plain')])->assertUnprocessable()->assertJsonValidationErrors('file');

    $this->assertDatabaseCount('attachments', 1);
    expect(Storage::disk('local')->allFiles())->toBe(['old/lto.pdf']);
});
