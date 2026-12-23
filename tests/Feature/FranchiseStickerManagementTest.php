<?php

use App\Models\Attachment;
use App\Models\Franchise;
use App\Models\FranchiseOwner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->franchise = Franchise::create(['franchise_number' => 'sc-0001']);
    $staff = User::factory()->make(['username' => 'sticker-staff']);
    $this->staff = User::create($staff->only(['name', 'username', 'password']));
    $this->viewPermission = Permission::create(['name' => 'view stickers', 'guard_name' => 'web']);
    $this->processPermission = Permission::create(['name' => 'process transactions', 'guard_name' => 'web']);
    $this->transactionPermission = Permission::create(['name' => 'view transactions', 'guard_name' => 'web']);
    $this->year = now('Asia/Manila')->year;
});

test('one approval makes a sticker ready to release without payment or a franchise certificate', function () {
    Storage::fake('local');
    $franchisePermission = Permission::findOrCreate('view franchise', 'web');
    $this->staff->givePermissionTo($this->viewPermission, $this->processPermission, $this->transactionPermission, $franchisePermission);
    $this->actingAs($this->staff);
    $this->franchise->update(['ttfo_number' => 'TTFO-101', 'date_issued' => '2025-01-01', 'expiration_date' => '2029-01-01']);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $ownership = $this->franchise->ownerships()->create(['franchise_owner_id' => $owner->id, 'started_at' => today()]);

    $index = route('stickers.index', ['year' => $this->year]);
    $this->get($index)->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Stickers/Index')
        ->where('franchises.per_page', 10)
        ->where('franchises.data.0.sticker_number', '0001')
        ->where('franchises.data.0.sticker_status', 'pending_release')
        ->where('canFileStickers', true)
        ->where('franchises.data.0.filing_url', function (string $url): bool {
            parse_str(parse_url($url, PHP_URL_QUERY), $query);

            return parse_url($url, PHP_URL_PATH) === parse_url(route('transactions.stickers'), PHP_URL_PATH)
                && ($query['create'] ?? null) === '1'
                && referenceMatches($this->franchise)($query['franchise'] ?? '');
        }));

    $this->postJson(route('transactions.file'), [
        'franchise_id' => recordReference($this->franchise),
        'filings' => [[
            'transaction_type' => 'sticker',
            'attachments' => [[
                'document_name' => 'Inspection Form',
                'file' => UploadedFile::fake()->create('inspection.pdf', 11, 'application/pdf'),
            ]],
        ]],
    ])->assertCreated();
    $transaction = $this->franchise->transactions()->sole();
    $statusUrl = protectedRecordRoute('transactions.status.update', $transaction);

    expect($transaction->transaction_batch_id)->toBeNull();
    $this->assertDatabaseCount('transaction_batches', 0);
    $renewal = $this->franchise->transactions()->create(['transaction_type' => 'renewal', 'date_filed' => today()]);
    $this->getJson(route('transactions.index'))->assertOk()->assertJsonCount(1, 'transactions.data')
        ->assertJsonPath('transactions.data.0.id', referenceMatches($renewal));
    $this->get(route('transactions.stickers'))->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Transactions/Index')
        ->where('stickerOnly', true)
        ->has('transactions.data', 1)
        ->where('transactions.data.0.id', referenceMatches($transaction))
        ->has('batchNumbers', 0));
    $this->get(route('transactions.index', ['type' => 'sticker']))->assertRedirect(route('transactions.stickers'));
    $this->getJson(route('transactions.report.index', ['type' => 'sticker']))
        ->assertUnprocessable()->assertJsonValidationErrors('type');

    $this->patchJson($statusUrl, ['status' => 'approved'])->assertUnprocessable()->assertJsonValidationErrors('status');
    $reviewer = transactionReviewer();
    $reviewer->givePermissionTo($franchisePermission, Permission::findOrCreate('view owners', 'web'));
    $this->actingAs($reviewer)->patchJson($statusUrl, ['status' => 'released'])->assertUnprocessable();
    $this->patchJson($statusUrl, ['status' => 'approved'])->assertOk();
    $transaction->refresh();
    expect($transaction->status)->toBe('ready_to_release')
        ->and($transaction->first_approved_by)->toBe($reviewer->id)
        ->and($transaction->second_approved_at)->toBeNull()
        ->and($transaction->endorsed_at)->toBeNull();
    $this->patchJson($statusUrl, ['status' => 'approved'])->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->assertDatabaseCount('franchise_stickers', 0);
    $this->patchJson($statusUrl, ['status' => 'for_payment'])->assertUnprocessable();
    $this->getJson(protectedRecordRoute('transactions.certificate.details', $transaction))->assertNotFound();
    $this->patchJson($statusUrl, ['status' => 'released'])->assertOk();

    $inspection = $transaction->attachments()->where('document_name', 'Inspection Form')->sole();
    expect($inspection->franchise_ownership_id)->toBe($ownership->id)
        ->and($this->franchise->fresh()->ttfo_number)->toBe('TTFO-101')
        ->and($this->franchise->fresh()->expiration_date->toDateString())->toBe('2029-01-01');
    expect($transaction->attachments()->where('document_type', Attachment::GENERATED_CERTIFICATE)->exists())->toBeFalse();
    $this->getJson(protectedRecordRoute('transactions.documents.index', $this->franchise).'?type=sticker')
        ->assertOk()->assertJsonPath('saved.inspection_form.original_name', 'inspection.pdf');

    $alert = $this->staff->notifications()->where('data->title', 'Sticker approved. Ready to release')->sole();
    $location = $this->actingAs($this->staff)->post(route('transactions.notifications.open', $alert->id))
        ->assertStatus(303)->headers->get('Location');
    $this->get($location)->assertInertia(fn (Assert $page) => $page
        ->where('stickerOnly', true)
        ->where('openTransaction', referenceMatches($transaction)));

    $this->assertDatabaseHas('franchise_stickers', [
        'franchise_id' => $this->franchise->id,
        'year' => $this->year,
        'status' => 'released',
        'sticker_number' => '0001',
        'released_by' => $reviewer->id,
    ]);
    $this->patchJson($statusUrl, ['status' => 'approved'])->assertUnprocessable();

    $duplicate = $this->franchise->transactions()->create([
        'transaction_type' => 'sticker',
        'status' => 'pending',
        'date_filed' => today()->toDateString(),
    ]);
    approveTransaction($this, $duplicate, $this->staff);
    $this->assertDatabaseCount('franchise_stickers', 1);

    $this->get(route('stickers.index', ['year' => $this->year - 1]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('franchises.data.0.sticker_status', 'pending_release')
            ->where('canProcessStickers', false)
            ->where('canFileStickers', false)
            ->where('franchises.data.0.filing_url', null));
});

test('a replacement stays pending until a new sticker transaction is approved', function () {
    $this->staff->givePermissionTo($this->viewPermission, $this->processPermission, $this->transactionPermission);
    $this->actingAs($this->staff);
    $original = DB::table('franchise_stickers')->insertGetId([
        'franchise_id' => $this->franchise->id,
        'year' => $this->year,
        'sticker_number' => '0001',
        'status' => 'released',
        'released_at' => now(),
        'released_by' => $this->staff->id,
    ]);

    $index = route('stickers.index', ['year' => $this->year]);
    $replace = route('stickers.replace', $this->franchise);
    $replacement = ['year' => $this->year, 'sticker_id' => $original, 'replacement_reason' => 'Lost'];
    $this->postJson($replace, [...$replacement, 'replacement_reason' => ''])->assertUnprocessable()
        ->assertJsonValidationErrors('replacement_reason');
    $this->from($index)->post($replace, $replacement)->assertRedirect($index)->assertSessionHasNoErrors();
    $this->postJson($replace, $replacement)->assertUnprocessable()->assertJsonValidationErrors('sticker_id');
    $this->assertDatabaseHas('franchise_stickers', ['id' => $original, 'status' => 'voided']);
    $pending = DB::table('franchise_stickers')->where('replaces_sticker_id', $original)->sole();
    expect($pending->replacement_reason)->toBe('Lost');

    $this->get(route('stickers.index', ['year' => $this->year, 'status' => 'needs_replacement']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('franchises.data', 1)
            ->where('franchises.data.0.sticker_status', 'needs_replacement')
            ->missing('franchises.data.0.history'));

    $transaction = $this->franchise->transactions()->create([
        'transaction_type' => 'sticker',
        'status' => 'pending',
        'date_filed' => today()->toDateString(),
    ]);
    approveTransaction($this, $transaction, $this->staff);
    $this->assertDatabaseCount('franchise_stickers', 2);
    $this->assertDatabaseHas('franchise_stickers', [
        'id' => $pending->id,
        'status' => 'released',
        'sticker_number' => '0001',
        'released_by' => $this->staff->id,
    ]);
});

test('previously approved stickers can release directly from their old workflow statuses', function (string $status) {
    $batchId = DB::table('transaction_batches')->insertGetId(['transaction_type' => 'sticker', 'number' => 1]);
    $transaction = $this->franchise->transactions()->create([
        'transaction_type' => 'sticker',
        'transaction_batch_id' => $batchId,
        'status' => $status,
        'date_filed' => today(),
    ]);
    $transaction->forceFill(['first_approved_at' => now(), 'second_approved_at' => $status === 'ready_to_endorse' ? now() : null])->save();
    $reviewer = transactionReviewer();
    $reviewer->givePermissionTo(Permission::findOrCreate('submit indorsement', 'web'));
    $this->actingAs($reviewer)->patchJson(route('transactions.report.endorse'), [
        'type' => 'sticker',
        'batch' => 1,
        'transaction_count' => 1,
    ])->assertUnprocessable()->assertJsonValidationErrors('type');

    $this->getJson(route('transactions.stickers', ['status' => 'ready_to_release']))->assertOk()
        ->assertJsonPath('transactions.data.0.status', 'ready_to_release');
    $this->patchJson(protectedRecordRoute('transactions.status.update', $transaction), ['status' => 'released'])->assertOk();
    $transaction->refresh();
    expect($transaction->status)->toBe('released')
        ->and($transaction->transaction_batch_id)->toBeNull()
        ->and($transaction->endorsed_at)->toBeNull();
})->with(['first_approved', 'ready_to_endorse', 'endorsed', 'for_payment']);

test('historical sticker approvals are backfilled once using the local approval year', function () {
    $approvedAt = '2025-12-31 17:00:00';
    $this->franchise->transactions()->create([
        'transaction_type' => 'sticker',
        'status' => 'approved',
        'date_filed' => '2025-12-31',
        'approved_at' => $approvedAt,
        'approved_by' => $this->staff->id,
    ]);
    $migration = require database_path('migrations/2026_11_27_030216_backfill_releases_from_approved_sticker_transactions.php');

    $migration->up();
    $migration->up();

    $this->assertDatabaseCount('franchise_stickers', 1);
    $this->assertDatabaseHas('franchise_stickers', [
        'franchise_id' => $this->franchise->id,
        'year' => 2026,
        'status' => 'released',
        'sticker_number' => '0001',
        'released_at' => $approvedAt,
        'released_by' => $this->staff->id,
    ]);
});

test('sticker access is independent of franchise access and replacements also require processing permission', function () {
    $index = route('stickers.index');
    $replace = route('stickers.replace', $this->franchise);
    $franchisePermission = Permission::create(['name' => 'view franchise', 'guard_name' => 'web']);

    $this->get($index)->assertRedirect(route('login'));
    $this->actingAs($this->staff)->get($index)->assertForbidden();
    $this->staff->givePermissionTo($franchisePermission, $this->processPermission);
    $this->getJson(route('franchise.index'))->assertOk();
    $this->get($index)->assertForbidden();
    $this->postJson($replace)->assertForbidden();

    $this->staff->revokePermissionTo($franchisePermission);
    $this->staff->revokePermissionTo($this->processPermission);
    $this->staff->givePermissionTo($this->viewPermission);
    $this->get($index)->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Stickers/Index')
        ->where('canProcessStickers', false));
    $this->getJson(route('franchise.index'))->assertForbidden();
    $this->postJson($replace)->assertForbidden();
});
