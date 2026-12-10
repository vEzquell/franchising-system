<?php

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
    $test->actingAs($finalReviewer)->patchJson($url, ['status' => 'approved'])->assertOk();
    if ($original instanceof User) {
        $test->actingAs($original);
    }

    return $finalReviewer;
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
