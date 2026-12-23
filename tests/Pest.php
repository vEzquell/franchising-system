<?php

use App\Enums\TransactionType;
use App\Models\FranchiseOwnership;
use App\Models\FranchiseTransaction;
use App\Models\User;
use App\Services\RecordReference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

function legacyTransactionTypeId(string $code): int
{
    return DB::table('transaction_types')->where('code', $code)->sole()->id;
}

function transactionReviewer(): User
{
    $reviewer = User::factory()->make(['username' => fake()->unique()->userName()]);
    $user = User::create($reviewer->only(['name', 'username', 'password']));
    $user->givePermissionTo(
        Permission::findOrCreate('view transactions', 'web'),
        Permission::findOrCreate('process transactions', 'web'),
    );

    return $user;
}

function approveTransaction(TestCase $test, FranchiseTransaction $transaction, ?User $finalReviewer = null): User
{
    $original = auth()->user();
    $finalReviewer ??= transactionReviewer();
    $url = protectedRecordRoute('transactions.status.update', $transaction);
    $test->actingAs(transactionReviewer())->patchJson($url, ['status' => 'approved'])->assertOk();
    if (! $transaction->releasesSticker()) {
        $test->actingAs(transactionReviewer())->patchJson($url, ['status' => 'approved'])->assertOk();
        if ($transaction->transaction_batch_id !== null) {
            endorseTransactionBatch($test, $transaction);
        }
    }
    $test->actingAs($finalReviewer);
    if (! $transaction->releasesSticker()) {
        prepareTransactionCertificate($test, $transaction);
    }
    $test->patchJson($url, ['status' => 'released'])->assertOk();
    if ($original instanceof User) {
        $test->actingAs($original);
    }

    return $finalReviewer;
}

function prepareTransactionCertificate(TestCase $test, FranchiseTransaction $transaction, ?array $details = null): void
{
    auth()->user()->givePermissionTo(
        Permission::findOrCreate('view franchise', 'web'),
        Permission::findOrCreate('view owners', 'web'),
    );
    if ($transaction->fresh()->status !== 'for_payment') {
        $test->patchJson(protectedRecordRoute('transactions.status.update', $transaction), ['status' => 'for_payment'])->assertOk();
    }
    $test->patchJson(protectedRecordRoute('transactions.certificate.update', $transaction), $details ?? transactionApprovalDetails($transaction))->assertOk();
}

function endorseTransactionBatch(TestCase $test, FranchiseTransaction $transaction): void
{
    $batch = DB::table('transaction_batches')->where('id', $transaction->transaction_batch_id)->sole();
    auth()->user()->givePermissionTo(Permission::findOrCreate('submit indorsement', 'web'));

    $test->patchJson(route('transactions.report.endorse'), [
        'type' => $batch->transaction_type,
        'batch' => $batch->number,
        'transaction_count' => FranchiseTransaction::query()->where('transaction_batch_id', $batch->id)->count(),
    ])->assertOk();
}

function transactionApprovalDetails(FranchiseTransaction $transaction): array
{
    $franchise = $transaction->franchise;
    $issueDate = $transaction->certificate_issue_date ?? $transaction->renewal?->renewal_date
        ?? $transaction->substitution?->substitution_date ?? $franchise->date_issued ?? today();
    $expiration = $transaction->renewal?->new_expiration_date ?? $franchise->expiration_date;
    if ($expiration && in_array($transaction->transaction_type, TransactionType::RENEWAL_FILING_TYPES, true) && $transaction->renewal === null) {
        $expiration = $expiration->copy()->addYear();
    }

    return [
        'ttfo_number' => $franchise->ttfo_number ?? '00-123',
        'date_issued' => $issueDate->toDateString(),
        'expiration_date' => ($expiration ?? $issueDate->copy()->addYear())->toDateString(),
        'sp_resolution_number' => '2026-001',
        'sp_resolution_approved_date' => today()->toDateString(),
        'entered_and_controlled_date' => today()->toDateString(),
    ];
}

function recordReference(Model $record): string
{
    return app(RecordReference::class)->encrypt($record->getTable(), $record->getKey());
}

function referenceMatches(Model $record): Closure
{
    return fn (mixed $reference): bool => app(RecordReference::class)->decrypt($record->getTable(), $reference) === $record->getKey();
}

function protectedRecordRoute(string $name, Model|array $parameters): string
{
    $parameters = $parameters instanceof Model ? [$parameters] : $parameters;

    return route($name, array_map(
        fn (mixed $parameter): mixed => $parameter instanceof Model && ! $parameter instanceof FranchiseOwnership
            ? recordReference($parameter)
            : $parameter,
        $parameters,
    ));
}
