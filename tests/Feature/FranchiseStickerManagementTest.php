<?php

use App\Models\Franchise;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

test('approving a sticker transaction releases the franchise number suffix for the approval year', function () {
    $this->staff->givePermissionTo($this->viewPermission, $this->processPermission, $this->transactionPermission);
    $this->actingAs($this->staff);

    $index = route('stickers.index', ['year' => $this->year]);
    $this->get($index)->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Stickers/Index')
        ->where('franchises.per_page', 10)
        ->where('franchises.data.0.sticker_number', '0001')
        ->where('franchises.data.0.sticker_status', 'pending_release'));

    $this->postJson(route('transactions.file'), [
        'franchise_id' => recordReference($this->franchise),
        'filings' => [['transaction_type' => 'sticker']],
    ])->assertCreated();
    $transaction = $this->franchise->transactions()->sole();
    $statusUrl = protectedRecordRoute('transactions.status.update', $transaction);

    $this->patchJson($statusUrl, ['status' => 'under_review'])->assertOk();
    $this->assertDatabaseCount('franchise_stickers', 0);
    $lastReviewer = approveTransaction($this, $transaction);
    $this->assertDatabaseHas('franchise_stickers', [
        'franchise_id' => $this->franchise->id,
        'year' => $this->year,
        'status' => 'released',
        'sticker_number' => '0001',
        'released_by' => $lastReviewer->id,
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
            ->where('canProcessStickers', false));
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
