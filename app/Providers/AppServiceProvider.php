<?php

namespace App\Providers;

use App\Models\Attachment;
use App\Models\Franchise;
use App\Models\FranchiseTransaction;
use App\Services\RecordReference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route as MatchedRoute;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Route::bind('transaction', fn (string $reference) => $this->resolveRecord(new FranchiseTransaction, $reference));
        Route::bind('attachment', fn (string $reference) => $this->resolveRecord(new Attachment, $reference));
        Route::bind('franchise', fn (string $reference, MatchedRoute $route) => $route->named('transactions.options', 'transactions.renewal-details', 'transactions.documents.*', 'franchise.transactions', 'franchise.transactions.*', 'franchise.details', 'franchise.details.*')
            ? $this->resolveRecord(new Franchise, $reference)
            : $reference);

        Gate::before(function ($user, string $ability) {
            return $user->hasRole('superadmin') ? true : null;
        });
        Schema::defaultStringLength(191);
    }

    private function resolveRecord(Model $model, string $reference): Model
    {
        $id = $this->app->make(RecordReference::class)->decrypt($model->getTable(), $reference) ?? abort(404);

        return $model->resolveRouteBinding($id) ?? abort(404);
    }
}
