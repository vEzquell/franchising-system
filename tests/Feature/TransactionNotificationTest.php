<?php

use App\Models\Franchise;
use App\Notifications\TransactionActivity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('transaction alerts have an independent unread count and open the linked filing', function () {
    $filer = transactionReviewer();
    $reviewer = transactionReviewer();
    $superadmin = transactionReviewer();
    $superadmin->syncPermissions([]);
    $superadmin->assignRole(Role::create(['name' => 'superadmin', 'guard_name' => 'web']));
    $viewer = transactionReviewer();
    $viewer->revokePermissionTo('process transactions');
    $franchise = Franchise::create(['franchise_number' => 'SC-NOTICES']);
    $index = route('transactions.notifications.index');

    $this->getJson($index)->assertUnauthorized();
    $this->actingAs($filer)->postJson(route('transactions.file'), [
        'franchise_id' => recordReference($franchise),
        'filings' => [['transaction_type' => 'renewal']],
    ])->assertCreated();

    $transaction = $franchise->transactions()->sole();
    $this->getJson($index)->assertOk()->assertJsonPath('unread', 0);
    $this->actingAs($viewer)->getJson($index)->assertOk()->assertJsonPath('unread', 0);
    $alert = $this->actingAs($reviewer)->getJson($index)
        ->assertOk()->assertJsonPath('unread', 1)
        ->assertJsonPath('items.0.title', 'New transaction filed')
        ->assertJsonPath('items.0.actor', $filer->name)
        ->assertJsonPath('items.0.transaction_label', 'Renewal · SC-NOTICES')
        ->assertJsonPath('items.0.read', false)
        ->json('items.0.id');
    $open = route('transactions.notifications.open', $alert);

    $this->actingAs($superadmin)->post($open)->assertNotFound();
    $this->getJson($index)->assertOk()->assertJsonPath('unread', 1);
    $response = $this->actingAs($reviewer)->post($open)->assertStatus(303);
    $this->get($response->headers->get('Location'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Transactions/Index')
            ->where('openTransaction', referenceMatches($transaction)));

    $this->getJson($index)->assertOk()->assertJsonPath('unread', 0)->assertJsonPath('items.0.read', true);
    $this->post($open)->assertStatus(303);
    $this->actingAs($superadmin)->getJson($index)->assertOk()->assertJsonPath('unread', 1);
});

test('mark all as read updates every page of transaction alerts for the signed-in user', function () {
    $recipient = transactionReviewer();
    $recipient->revokePermissionTo('process transactions');
    $otherReviewer = transactionReviewer();
    $franchise = Franchise::create(['franchise_number' => 'SC-READ-ALL']);
    $transaction = $franchise->transactions()->create(['transaction_type' => 'renewal', 'date_filed' => today()]);
    $alert = fn (): TransactionActivity => new TransactionActivity($transaction->id, 'New transaction filed', 'Renewal · SC-READ-ALL', $otherReviewer->name);

    foreach (range(1, 16) as $index) {
        $recipient->notifyNow($alert());
    }
    $otherReviewer->notifyNow($alert());
    $readAt = now()->subDay()->toDateTimeString();
    $alreadyRead = $recipient->notifications()->create(['id' => fake()->uuid(), 'type' => TransactionActivity::TYPE, 'data' => $alert()->toDatabase($recipient), 'read_at' => $readAt]);
    $otherAlert = $recipient->notifications()->create(['id' => fake()->uuid(), 'type' => 'other-alert', 'data' => []]);

    $index = route('transactions.notifications.index');
    $readAll = route('transactions.notifications.read-all');
    $this->postJson($readAll)->assertUnauthorized();
    $this->actingAs($recipient)->getJson($index)->assertJsonPath('unread', 16)->assertJsonPath('has_more', true);

    $this->postJson($readAll)->assertNoContent();

    $this->getJson(route('transactions.notifications.index', ['page' => 2]))->assertOk()
        ->assertJsonPath('unread', 0)->assertJsonCount(2, 'items')
        ->assertJsonPath('items.0.read', true)->assertJsonPath('items.1.read', true);
    expect($recipient->unreadNotifications()->where('type', TransactionActivity::TYPE)->count())->toBe(0);
    expect($alreadyRead->fresh()->read_at->toDateTimeString())->toBe($readAt);
    expect($otherAlert->fresh()->read_at)->toBeNull();
    expect($otherReviewer->unreadNotifications()->count())->toBe(1);
});

test('the notifications migration brings forward open corrections', function () {
    $filer = transactionReviewer();
    $franchise = Franchise::create(['franchise_number' => 'SC-BACKFILL']);
    $transaction = $franchise->transactions()->create([
        'transaction_type' => 'renewal',
        'status' => 'rejected',
        'date_filed' => today(),
        'created_by' => $filer->id,
    ]);
    DB::table('transaction_corrections')->insert([
        [
            'franchise_transaction_id' => $transaction->id, 'reviewer_name' => 'Previous Reviewer',
            'reason' => 'Already fixed.', 'attachment_ids' => '[]', 'created_at' => now()->subDay(), 'resubmitted_at' => now(),
        ],
        [
            'franchise_transaction_id' => $transaction->id, 'reviewer_name' => 'Current Reviewer',
            'reason' => 'Needs a new scan.', 'attachment_ids' => '[]', 'created_at' => now(), 'resubmitted_at' => null,
        ],
    ]);

    $migration = require database_path('migrations/2026_12_07_070906_create_notifications_table.php');
    $migration->down();
    $migration->up();

    $this->actingAs($filer)->getJson(route('transactions.notifications.index'))
        ->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('unread', 1)
        ->assertJsonPath('items.0.title', 'Returned for correction')
        ->assertJsonPath('items.0.actor', 'Current Reviewer');
});

test('filers and independent reviewers receive alerts as a correction goes back through review', function () {
    $filer = transactionReviewer();
    $firstReviewer = transactionReviewer();
    $secondReviewer = transactionReviewer();
    $franchise = Franchise::create(['franchise_number' => 'SC-CORRECTION-ALERT']);
    $transaction = $franchise->transactions()->create([
        'transaction_type' => 'renewal',
        'requirements_only' => true,
        'date_filed' => today(),
        'created_by' => $filer->id,
    ]);
    $index = route('transactions.notifications.index');
    $status = protectedRecordRoute('transactions.status.update', $transaction);
    $details = protectedRecordRoute('transactions.show', $transaction);
    $resubmit = protectedRecordRoute('transactions.corrections.resubmit', $transaction);

    $this->actingAs($firstReviewer)->patchJson($status, ['status' => 'approved'])->assertOk();
    $this->getJson($index)->assertJsonPath('unread', 0);
    $this->actingAs($secondReviewer)->getJson($index)->assertJsonPath('items.0.title', 'Ready for second approval');
    $this->patchJson($status, ['status' => 'rejected'])->assertUnprocessable();
    $this->actingAs($filer)->getJson($index)
        ->assertJsonPath('unread', 1)->assertJsonPath('items.0.title', 'First approval recorded');

    $this->actingAs($secondReviewer)->patchJson($status, [
        'status' => 'rejected',
        'reason' => 'Please update the remarks.',
    ])->assertOk();
    $this->actingAs($filer)->getJson($index)->assertJsonPath('unread', 2)
        ->assertJsonFragment(['title' => 'Returned for correction', 'actor' => $secondReviewer->name]);
    $correctionId = $this->getJson($details)->assertOk()->json('correction.id');
    $this->postJson($resubmit, ['correction_id' => $correctionId, 'remarks' => 'Updated.'])->assertOk();

    $this->actingAs($firstReviewer)->getJson($index)
        ->assertJsonPath('unread', 1)->assertJsonPath('items.0.title', 'Transaction resubmitted');
    $this->patchJson($status, ['status' => 'approved'])->assertOk();
    $this->actingAs($secondReviewer)->patchJson($status, ['status' => 'approved'])->assertOk();
    $this->actingAs($filer)->getJson($index)->assertJsonPath('unread', 4)
        ->assertJsonFragment(['title' => 'Transaction endorsed', 'actor' => $secondReviewer->name]);
    $this->actingAs($secondReviewer);
    prepareTransactionCertificate($this, $transaction);
    $this->patchJson($status, ['status' => 'released'])->assertOk();
    $this->actingAs($filer)->getJson($index)->assertJsonPath('unread', 6)
        ->assertJsonFragment(['title' => 'Transaction released', 'actor' => $secondReviewer->name]);
});
